<?php

namespace Tests\Feature;

use App\Jobs\MakePhotoUploadThumbsJob;
use App\Models\PhotoUpload;
use App\Models\PhotoUploadFile;
use App\Models\User;
use App\Support\Queues;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The shoot page shows a small preview of each photo, made in the background
 * and kept in the bucket, and opens the full photo when one is clicked.
 */
class PhotoUploadThumbsTest extends TestCase
{
    use RefreshDatabase;

    private User $photographer;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'filesystems.disks.photoshoots.key'    => 'test-key',
            'filesystems.disks.photoshoots.bucket' => 'test-bucket',
        ]);
        Storage::fake(PhotoUpload::DISK)->buildTemporaryUrlsUsing(fn ($path) => "https://bucket.test/{$path}?get");

        $this->photographer = User::create([
            'name' => 'Photographer', 'email' => 'photographer@example.test', 'password' => 'password',
            'is_active' => true, 'perm_photo_upload' => true,
        ]);
    }

    private function jpeg(int $w = 1200, int $h = 800): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 60, 60));
        ob_start();
        imagejpeg($img);
        return ob_get_clean();
    }

    /** @param array<string, string> $files relative path => contents in the bucket */
    private function shoot(array $files): PhotoUpload
    {
        $upload = PhotoUpload::create([
            'user_id' => $this->photographer->id, 'shoot_date' => '2026-12-01', 'categories' => ['Beauty'],
            'folder_name' => 'Dec shoot', 'prefix' => 'photoshoots/2026-12-01/beauty/dec-shoot',
            'status' => PhotoUpload::COMPLETED, 'file_count' => count($files), 'uploaded_count' => count($files),
        ]);

        foreach ($files as $path => $contents) {
            $key = "{$upload->prefix}/{$path}";
            Storage::disk(PhotoUpload::DISK)->put($key, $contents);
            $upload->files()->create([
                'relative_path' => $path, 'object_key' => $key, 'size' => strlen($contents),
                'content_type' => PhotoUpload::contentTypeFor($path), 'status' => PhotoUploadFile::UPLOADED,
            ]);
        }

        return $upload;
    }

    private function file(PhotoUpload $upload, string $path): PhotoUploadFile
    {
        return $upload->files()->where('relative_path', $path)->sole();
    }

    public function test_the_job_makes_small_previews_in_the_bucket_and_skips_what_it_cannot_read(): void
    {
        $upload = $this->shoot([
            'Look 1/0_0.jpg' => $this->jpeg(),
            'Look 1/broken.jpg' => 'not an image',
            'RAW/IMG_1.CR3'  => 'raw bytes',
        ]);

        (new MakePhotoUploadThumbsJob($upload->id))->handle(app(\App\Services\ImageProcessingService::class));

        $good = $this->file($upload, 'Look 1/0_0.jpg');
        $this->assertSame('photoshoot-thumbs/' . $good->object_key . '.jpg', $good->thumb_key);
        [$w, $h] = getimagesizefromstring(Storage::disk(PhotoUpload::DISK)->get($good->thumb_key));
        $this->assertSame([400, 267], [$w, $h]);

        $this->assertNotNull($this->file($upload, 'Look 1/broken.jpg')->thumb_failed_at);

        $raw = $this->file($upload, 'RAW/IMG_1.CR3');
        $this->assertNull($raw->thumb_key);
        $this->assertNull($raw->thumb_failed_at);
        $this->assertSame(0, $upload->files()->needingThumb()->count());
    }

    public function test_the_shoot_page_shows_previews_and_queues_the_missing_ones(): void
    {
        Queue::fake();
        $upload = $this->shoot(['a.jpg' => $this->jpeg(), 'b.jpg' => $this->jpeg(), 'c.CR3' => 'raw']);
        $this->file($upload, 'a.jpg')->update(['thumb_key' => 'photoshoot-thumbs/a.jpg.jpg']);
        $b = $this->file($upload, 'b.jpg');

        $this->actingAs($this->photographer)->get(route('photo-uploads.show', $upload))
            ->assertOk()
            ->assertSee('src="https://bucket.test/photoshoot-thumbs/a.jpg.jpg?get"', false)
            ->assertSee('data-pending="' . $b->id . '"', false)                     // still being made
            ->assertSee('data-full="https://bucket.test/' . $b->object_key . '?get"', false)
            ->assertSee('CR3');                                                        // RAW: its type instead

        Queue::assertPushedOn(Queues::PHOTOS, MakePhotoUploadThumbsJob::class, fn ($job) => $job->uploadId === $upload->id);
    }

    public function test_nothing_is_queued_once_every_preview_is_made(): void
    {
        Queue::fake();
        $upload = $this->shoot(['a.jpg' => $this->jpeg(), 'c.CR3' => 'raw']);
        $this->file($upload, 'a.jpg')->update(['thumb_key' => 'photoshoot-thumbs/a.jpg.jpg']);

        $this->actingAs($this->photographer)->get(route('photo-uploads.show', $upload))->assertOk();

        Queue::assertNotPushed(MakePhotoUploadThumbsJob::class);
    }

    public function test_the_page_can_ask_which_previews_are_ready(): void
    {
        Queue::fake();
        $upload = $this->shoot(['a.jpg' => 'x', 'b.jpg' => 'x', 'c.jpg' => 'x']);
        [$a, $b, $c] = [$this->file($upload, 'a.jpg'), $this->file($upload, 'b.jpg'), $this->file($upload, 'c.jpg')];
        $a->update(['thumb_key' => 'photoshoot-thumbs/a.jpg.jpg']);
        $b->update(['thumb_failed_at' => now()]);

        $this->actingAs($this->photographer)
            ->getJson(route('photo-uploads.thumbs', [$upload, 'ids' => "{$a->id},{$b->id},{$c->id}"]))
            ->assertOk()
            ->assertExactJson([
                'thumbs'  => [$a->id => 'https://bucket.test/photoshoot-thumbs/a.jpg.jpg?get', $b->id => null],
                'waiting' => 1,
            ]);

        $this->actingAs(User::create(['name' => 'Nobody', 'email' => 'n@example.test', 'password' => 'x', 'is_active' => true]))
            ->getJson(route('photo-uploads.thumbs', [$upload, 'ids' => $a->id]))
            ->assertForbidden();
    }
}
