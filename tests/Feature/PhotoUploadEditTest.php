<?php

namespace Tests\Feature;

use App\Jobs\ScanPhotoUploadJob;
use App\Models\PhotoEditGroup;
use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\PhotoUpload;
use App\Models\PhotoUploadFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A photographer's upload goes to the Photo Editor, and the upload shows how
 * far its edit has got: Not edited → Editing → Completed → Shopify Ready.
 */
class PhotoUploadEditTest extends TestCase
{
    use RefreshDatabase;

    private User $photographer;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.photoroom.api_key'           => 'live_sk_test',
            'filesystems.disks.photoshoots.key'    => 'test-key',
            'filesystems.disks.photoshoots.bucket' => 'test-bucket',
        ]);
        Http::fake(['*/v2/account' => Http::response('', 503)]);

        $disk = Storage::fake(PhotoUpload::DISK);
        $disk->buildTemporaryUrlsUsing(fn ($path) => "https://bucket.test/{$path}?get");

        $this->photographer = $this->user('Photographer', ['perm_photo_upload' => true]);
    }

    private function user(string $name, array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => $name, 'email' => str($name)->slug() . '@example.test',
            'password' => 'password', 'is_active' => true,
        ], $attributes));
    }

    private function editor(string $name = 'Editor'): User
    {
        return $this->user($name, ['perm_photo_editor' => true]);
    }

    /** @param array<string, string> $files relative path => status */
    private function upload(array $files = []): PhotoUpload
    {
        $files = $files ?: [
            'SKU123/IMG_0001.jpg'  => PhotoUploadFile::UPLOADED,
            'SKU123/IMG_0002-back.JPG' => PhotoUploadFile::UPLOADED,
            'ABC_99-front.png'     => PhotoUploadFile::UPLOADED,
            'SKU123/IMG_0003.CR3'  => PhotoUploadFile::UPLOADED,   // RAW: stays in the bucket
            'SKU777/IMG_0004.jpg'  => PhotoUploadFile::PENDING,    // never arrived
        ];

        $upload = PhotoUpload::create([
            'user_id' => $this->photographer->id, 'shoot_date' => '2026-11-28', 'category' => "Men's Fashion",
            'brand' => 'COLE HAAN', 'folder_name' => 'Nov shoot', 'prefix' => 'photoshoots/2026-11-28/cole-haan/mens-fashion/nov-shoot',
            'status' => PhotoUpload::INCOMPLETE, 'file_count' => count($files),
            'uploaded_count' => collect($files)->filter(fn ($s) => $s === PhotoUploadFile::UPLOADED)->count(),
        ]);

        foreach ($files as $path => $status) {
            $upload->files()->create([
                'relative_path' => $path, 'object_key' => "{$upload->prefix}/{$path}", 'size' => 2048,
                'content_type' => PhotoUpload::contentTypeFor($path), 'status' => $status,
            ]);
        }

        return $upload;
    }

    private function editRun(PhotoUpload $upload, User $owner, array $attributes = []): PhotoEditSession
    {
        return PhotoEditSession::create(array_merge([
            'user_id' => $owner->id, 'name' => 'Run', 'onedrive_link' => '', 'source' => 'photoshoot',
            'photo_upload_id' => $upload->id, 'matching_mode' => 'sku_barcode', 'edits' => [], 'status' => 'processing',
            'scan_status' => 'scanned', 'total_files' => 3,
        ], $attributes));
    }

    // ── Status ───────────────────────────────────────────────────────────────

    public function test_the_edit_status_follows_the_run_through_to_shopify(): void
    {
        $upload = $this->upload();
        $this->assertSame(PhotoUpload::EDIT_NOT_STARTED, $upload->editStatus());

        $run = $this->editRun($upload, $this->editor());
        $this->assertSame(PhotoUpload::EDIT_EDITING, $upload->fresh()->editStatus());

        $run->update(['status' => 'configuring']);
        $this->assertSame(PhotoUpload::EDIT_EDITING, $upload->fresh()->editStatus());

        $run->update(['status' => 'completed', 'edited_files' => 3]);
        $this->assertSame(PhotoUpload::EDIT_COMPLETED, $upload->fresh()->editStatus());

        $item = $run->items()->create(['filename' => 'a.jpg', 'sku_detected' => 'SKU123', 'status' => 'pushing']);
        $this->assertSame(PhotoUpload::EDIT_PUSHING, $upload->fresh()->editStatus());

        $item->update(['status' => 'pushed']);
        $run->update(['pushed_files' => 1]);
        $this->assertSame(PhotoUpload::EDIT_SHOPIFY, $upload->fresh()->editStatus());
        $this->assertSame('Shopify Ready', PhotoUpload::EDIT_STATUSES[PhotoUpload::EDIT_SHOPIFY][0]);
    }

    public function test_a_failed_or_empty_run_reads_as_failed_and_the_newest_run_wins(): void
    {
        $upload = $this->upload();
        $editor = $this->editor();

        $old = $this->editRun($upload, $editor, ['status' => 'failed']);
        $this->assertSame(PhotoUpload::EDIT_FAILED, $upload->fresh()->editStatus());

        $old->update(['status' => 'completed', 'total_files' => 0]);
        $this->assertSame(PhotoUpload::EDIT_FAILED, $upload->fresh()->editStatus());

        $this->editRun($upload, $editor, ['status' => 'completed', 'edited_files' => 3]);
        $this->assertSame(PhotoUpload::EDIT_COMPLETED, $upload->fresh()->editStatus());
    }

    // ── Pages ────────────────────────────────────────────────────────────────

    public function test_the_list_shows_the_edit_status_and_offers_editors_the_button(): void
    {
        $upload = $this->upload();
        $editLink = route('photo-editor.index', ['photo_upload' => $upload->id]);

        $this->actingAs($this->editor())
            ->get(route('photo-uploads.index'))
            ->assertOk()
            ->assertSee('Not edited')
            ->assertSee($editLink, false)
            ->assertDontSee('Send a shoot folder');   // editors do not upload

        // The photographer sees the status but has no Photo Editor to send it to.
        $this->actingAs($this->photographer)
            ->get(route('photo-uploads.index'))
            ->assertOk()
            ->assertSee('Not edited')
            ->assertSee('Send a shoot folder')
            ->assertDontSee($editLink, false);
    }

    public function test_an_edit_in_progress_links_its_owner_back_and_names_them_to_everyone_else(): void
    {
        $upload = $this->upload();
        $owner = $this->editor('Owner Editor');
        $run = $this->editRun($upload, $owner, ['status' => 'configuring']);

        $this->actingAs($owner)->get(route('photo-uploads.show', $upload))
            ->assertOk()
            ->assertSee('Editing')
            ->assertSee(route('photo-editor.configure', $run), false);

        $this->actingAs($this->editor('Other Editor'))->get(route('photo-uploads.show', $upload))
            ->assertOk()
            ->assertSee('by Owner Editor')
            ->assertDontSee(route('photo-editor.configure', $run), false);
    }

    public function test_the_list_shows_shopify_ready_once_pushed(): void
    {
        $upload = $this->upload();
        $this->editRun($upload, $this->editor(), ['status' => 'completed', 'edited_files' => 3, 'pushed_files' => 3]);

        $this->actingAs($this->photographer)
            ->get(route('photo-uploads.index'))
            ->assertSee('Shopify Ready');
    }

    public function test_editors_can_look_but_not_upload(): void
    {
        $this->actingAs($this->editor())
            ->postJson(route('photo-uploads.store'), [])
            ->assertForbidden();

        $this->actingAs($this->user('Nobody'))
            ->get(route('photo-uploads.index'))
            ->assertForbidden();
    }

    // ── Into the editor ──────────────────────────────────────────────────────

    public function test_the_edit_button_opens_the_editor_with_the_shoot_as_its_source(): void
    {
        $upload = $this->upload();

        $this->actingAs($this->editor())
            ->get(route('photo-editor.index', ['photo_upload' => $upload->id]))
            ->assertOk()
            ->assertSee('Photoshoot upload')
            ->assertSee('COLE HAAN')
            ->assertSee('name="photo_upload_id" value="' . $upload->id . '"', false)
            ->assertSee('3 photos to edit')                // 3 editable, the CR3 and the missing one are not
            ->assertDontSee('name="onedrive_link"', false);
    }

    public function test_starting_the_edit_creates_a_run_linked_to_the_shoot(): void
    {
        Queue::fake();
        $upload = $this->upload();

        $this->actingAs($editor = $this->editor())
            ->post(route('photo-editor.store'), ['photo_upload_id' => $upload->id, 'matching_mode' => 'sku_barcode'])
            ->assertRedirect();

        $run = PhotoEditSession::sole();
        $this->assertSame('photoshoot', $run->source);
        $this->assertSame($upload->id, $run->photo_upload_id);
        $this->assertSame($editor->id, $run->user_id);
        $this->assertSame("COLE HAAN · Men's Fashion · 28 Nov 2026", $run->name);
        Queue::assertPushed(ScanPhotoUploadJob::class, fn ($job) => $job->sessionId === $run->id);
        $this->assertSame(PhotoUpload::EDIT_EDITING, $upload->fresh()->editStatus());
    }

    public function test_a_shoot_with_nothing_editable_is_refused(): void
    {
        Queue::fake();
        $upload = $this->upload(['IMG_1.CR3' => PhotoUploadFile::UPLOADED]);

        $this->actingAs($this->editor())
            ->from(route('photo-editor.index', ['photo_upload' => $upload->id]))
            ->post(route('photo-editor.store'), ['photo_upload_id' => $upload->id, 'matching_mode' => 'sku_barcode'])
            ->assertSessionHasErrors('photo_upload_id');

        $this->assertSame(0, PhotoEditSession::count());
    }

    public function test_a_onedrive_link_is_still_required_without_a_shoot(): void
    {
        $this->actingAs($this->editor())
            ->post(route('photo-editor.store'), ['matching_mode' => 'sku_barcode'])
            ->assertSessionHasErrors('onedrive_link');
    }

    public function test_the_scan_turns_bucket_files_into_photos_to_edit(): void
    {
        $upload = $this->upload();
        $run = $this->editRun($upload, $this->editor(), ['status' => 'processing', 'scan_status' => 'pending', 'total_files' => 0]);

        (new ScanPhotoUploadJob($run->id))->handle();

        $run->refresh();
        $this->assertSame('configuring', $run->status);
        $this->assertSame('scanned', $run->scan_status);
        $this->assertSame(3, $run->total_files);

        $items = PhotoEditItem::where('photo_edit_session_id', $run->id)->orderBy('filename')->get()->keyBy('filename');
        $this->assertEqualsCanonicalizing(['IMG_0001.jpg', 'IMG_0002-back.JPG', 'ABC_99-front.png'], $items->keys()->all());

        // First sub-folder is the SKU, as the OneDrive scan reads it; loose files use the name.
        $this->assertSame('SKU123', $items['IMG_0001.jpg']->sku_detected);
        $this->assertSame('ABC', $items['ABC_99-front.png']->sku_detected);
        $this->assertSame("{$upload->prefix}/SKU123/IMG_0001.jpg", $items['IMG_0001.jpg']->bucket_key);
        $this->assertTrue((bool) $items['IMG_0002-back.JPG']->back_view);
        $this->assertFalse((bool) $items['IMG_0001.jpg']->back_view);

        $this->assertEqualsCanonicalizing(['SKU123', 'ABC'], PhotoEditGroup::where('photo_edit_session_id', $run->id)->pluck('sku')->all());
    }

    public function test_edits_read_the_original_from_the_bucket(): void
    {
        $upload = $this->upload();
        $run = $this->editRun($upload, $editor = $this->editor());
        $key = "{$upload->prefix}/SKU123/IMG_0001.jpg";
        Storage::disk(PhotoUpload::DISK)->put($key, 'jpeg-bytes');

        $item = $run->items()->create(['filename' => 'IMG_0001.jpg', 'sku_detected' => 'SKU123', 'bucket_key' => $key]);
        $this->assertSame('jpeg-bytes', $item->bucketOriginal());

        $plain = $run->items()->create(['filename' => 'x.jpg', 'sku_detected' => 'X', 'onedrive_item_id' => 'od']);
        $this->assertNull($plain->bucketOriginal());

        // The configure screen's thumbnail points at the bucket too.
        $this->actingAs($editor)
            ->get(route('photo-editor.onedrive-thumb', [$run, $item]))
            ->assertRedirect("https://bucket.test/{$key}?get");
    }
}
