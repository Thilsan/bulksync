<?php

namespace Tests\Feature;

use App\Models\PhotoUpload;
use App\Models\PhotoUploadFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The photographer sends a shoot folder straight to the Cloudways bucket,
 * tagged with the shoot date and its categories.
 */
class PhotoUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'filesystems.disks.photoshoots.key'    => 'test-key',
            'filesystems.disks.photoshoots.bucket' => 'test-bucket',
        ]);

        $disk = Storage::fake(PhotoUpload::DISK);
        $disk->buildTemporaryUploadUrlsUsing(fn ($path) => [
            'url'     => "https://bucket.test/{$path}?signed",
            'headers' => ['Host' => ['bucket.test'], 'Content-Type' => ['image/jpeg']],
        ]);
        $disk->buildTemporaryUrlsUsing(fn ($path) => "https://bucket.test/{$path}?get");
    }

    private function user(string $name = 'Photographer', array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => $name, 'email' => str($name)->slug() . '@example.test',
            'password' => 'password', 'is_active' => true, 'perm_photo_upload' => true,
        ], $attributes));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'shoot_date'  => now()->toDateString(),
            'categories'  => ["Men's Fashion"],
            'quantity'    => 12,
            'brand'       => 'cole haan',
            'folder_name' => 'Cole Haan Nov',
            'files'       => [
                ['path' => 'IMG_0001.CR3', 'size' => 1000],
                ['path' => 'Looks/Look 2/IMG_0002.jpg', 'size' => 2000],
            ],
        ], $overrides);
    }

    public function test_the_brand_is_required(): void
    {
        $this->actingAs($this->user())
            ->postJson(route('photo-uploads.store'), $this->payload(['brand' => '']))
            ->assertJsonValidationErrors(['brand' => 'Enter the brand that was shot.']);
    }

    public function test_it_needs_the_permission(): void
    {
        $this->actingAs($this->user('Someone', ['perm_photo_upload' => false]))
            ->get(route('photo-uploads.index'))
            ->assertForbidden();
    }

    public function test_the_page_shows_the_form_and_the_sidebar_link(): void
    {
        $this->actingAs($this->user())
            ->get(route('photo-uploads.index'))
            ->assertOk()
            ->assertSee('Photoshoot date')
            ->assertSee('products shot')
            ->assertSee('Leather Goods')
            ->assertSee('pick one or more')
            ->assertDontSee('Start typing a brand')
            ->assertSee(route('photo-uploads.index'), false);
    }

    public function test_it_records_the_shoot_and_files_under_a_readable_bucket_path(): void
    {
        $response = $this->actingAs($user = $this->user())
            ->postJson(route('photo-uploads.store'), $this->payload())
            ->assertCreated();

        $upload = PhotoUpload::sole();
        $date = now()->toDateString();

        // Stored in capitals, and kept out of the bucket path.
        $this->assertSame('COLE HAAN', $upload->brand);
        $this->assertSame(["Men's Fashion"], $upload->categories);
        $this->assertSame("Men's Fashion", $upload->category);
        $this->assertSame(12, (int) $upload->quantity);
        $this->assertSame("photoshoots/{$date}/mens-fashion/cole-haan-nov", $upload->prefix);
        $this->assertSame($user->id, $upload->user_id);
        $this->assertSame(2, $upload->file_count);
        $this->assertSame(3000, (int) $upload->total_bytes);
        $this->assertSame(PhotoUpload::UPLOADING, $upload->status);

        // Ids come back in the order the files were sent.
        $files = $upload->files()->orderBy('id')->get();
        $this->assertSame($files->pluck('id')->all(), $response->json('file_ids'));
        $this->assertSame("{$upload->prefix}/IMG_0001.CR3", $files[0]->object_key);
        $this->assertSame("{$upload->prefix}/Looks/Look-2/IMG_0002.jpg", $files[1]->object_key);
        $this->assertSame('image/jpeg', $files[1]->content_type);
    }

    public function test_the_same_folder_twice_in_a_day_does_not_overwrite_the_first(): void
    {
        $this->actingAs($this->user());
        $this->postJson(route('photo-uploads.store'), $this->payload())->assertCreated();
        $this->postJson(route('photo-uploads.store'), $this->payload())->assertCreated();

        $prefixes = PhotoUpload::orderBy('id')->pluck('prefix');
        $this->assertSame($prefixes[0] . '-2', $prefixes[1]);
    }

    public function test_paths_cannot_climb_out_of_the_shoot_folder(): void
    {
        $this->actingAs($this->user())
            ->postJson(route('photo-uploads.store'), $this->payload([
                'files' => [['path' => '../../etc/IMG 1 (copy).jpg', 'size' => 10]],
            ]))
            ->assertCreated();

        $file = PhotoUploadFile::sole();
        $this->assertStringStartsWith(PhotoUpload::sole()->prefix . '/etc/', $file->object_key);
        $this->assertStringNotContainsString('..', $file->object_key);
        $this->assertStringEndsWith('IMG-1-copy-.jpg', $file->object_key);
    }

    public function test_a_shoot_can_have_several_categories_kept_in_the_list_order(): void
    {
        $this->actingAs($this->user())
            ->postJson(route('photo-uploads.store'), $this->payload(['categories' => ['Lingerie', 'Beauty']]))
            ->assertCreated();

        $upload = PhotoUpload::sole();
        $this->assertSame(['Beauty', 'Lingerie'], $upload->categories);
        $this->assertSame('Beauty, Lingerie', $upload->category);
        $this->assertStringContainsString('/beauty-lingerie/', $upload->prefix);
    }

    public function test_it_refuses_a_future_date_missing_or_unknown_categories_and_non_images(): void
    {
        $this->actingAs($this->user());

        $this->postJson(route('photo-uploads.store'), $this->payload(['shoot_date' => now()->addDay()->toDateString()]))
            ->assertJsonValidationErrors('shoot_date');
        $this->postJson(route('photo-uploads.store'), $this->payload(['categories' => []]))
            ->assertJsonValidationErrors(['categories' => 'at least one category']);
        $this->postJson(route('photo-uploads.store'), $this->payload(['categories' => ['Beauty', 'Cars']]))
            ->assertJsonValidationErrors('categories.1');
        $this->postJson(route('photo-uploads.store'), $this->payload(['categories' => ['Beauty', 'Beauty']]))
            ->assertJsonValidationErrors('categories.0');
        $this->postJson(route('photo-uploads.store'), $this->payload(['quantity' => null]))
            ->assertJsonValidationErrors(['quantity' => 'how many products']);
        $this->postJson(route('photo-uploads.store'), $this->payload(['quantity' => 0]))
            ->assertJsonValidationErrors('quantity');
        $this->postJson(route('photo-uploads.store'), $this->payload(['quantity' => 2.5]))
            ->assertJsonValidationErrors('quantity');
        $this->postJson(route('photo-uploads.store'), $this->payload(['files' => [['path' => 'notes.txt', 'size' => 5]]]))
            ->assertJsonValidationErrors('files.0.path');

        $this->assertSame(0, PhotoUpload::count());
    }

    public function test_it_refuses_uploads_until_the_bucket_is_configured(): void
    {
        config(['filesystems.disks.photoshoots.bucket' => null]);

        $this->actingAs($this->user())
            ->postJson(route('photo-uploads.store'), $this->payload())
            ->assertStatus(503);
    }

    public function test_signed_links_are_for_pending_files_only_and_leave_out_the_host_header(): void
    {
        $this->actingAs($this->user());
        $this->postJson(route('photo-uploads.store'), $this->payload())->assertCreated();
        $upload = PhotoUpload::sole();
        [$first, $second] = $upload->files()->orderBy('id')->get();
        $second->update(['status' => PhotoUploadFile::UPLOADED]);

        $links = $this->postJson(route('photo-uploads.sign', $upload), ['file_ids' => [$first->id, $second->id]])
            ->assertOk()
            ->json('links');

        $this->assertCount(1, $links);
        $this->assertSame($first->id, $links[0]['id']);
        $this->assertSame("https://bucket.test/{$first->object_key}?signed", $links[0]['url']);
        $this->assertSame(['Content-Type' => 'image/x-canon-cr3'], $links[0]['headers']);
    }

    public function test_only_the_uploader_can_get_signed_links(): void
    {
        $this->actingAs($this->user());
        $this->postJson(route('photo-uploads.store'), $this->payload())->assertCreated();
        $upload = PhotoUpload::sole();

        $this->actingAs($this->user('Colleague'))
            ->postJson(route('photo-uploads.sign', $upload), ['file_ids' => $upload->files()->pluck('id')->all()])
            ->assertForbidden();
    }

    public function test_verify_trusts_the_bucket_not_the_browser(): void
    {
        $this->actingAs($this->user());
        $this->postJson(route('photo-uploads.store'), $this->payload())->assertCreated();
        $upload = PhotoUpload::sole();
        [$first, $second] = $upload->files()->orderBy('id')->get();

        $disk = Storage::disk(PhotoUpload::DISK);
        $disk->put($first->object_key, str_repeat('x', 1000));
        $disk->put($second->object_key, str_repeat('x', 5));      // cut short

        $this->postJson(route('photo-uploads.verify', $upload))
            ->assertOk()
            ->assertJson(['status' => PhotoUpload::INCOMPLETE, 'uploaded_count' => 1, 'file_count' => 2]);
        $this->assertSame(PhotoUploadFile::PENDING, $second->fresh()->status);

        $disk->put($second->object_key, str_repeat('x', 2000));

        $this->postJson(route('photo-uploads.verify', $upload))
            ->assertJson(['status' => PhotoUpload::COMPLETED, 'uploaded_count' => 2]);
        $this->assertSame(3000, (int) $upload->fresh()->uploaded_bytes);
    }

    public function test_the_detail_page_lists_files_with_links_to_the_ones_in_the_bucket(): void
    {
        $this->actingAs($this->user());
        $this->postJson(route('photo-uploads.store'), $this->payload())->assertCreated();
        $upload = PhotoUpload::sole();
        $first = $upload->files()->orderBy('id')->first();
        Storage::disk(PhotoUpload::DISK)->put($first->object_key, str_repeat('x', 1000));
        $upload->verify();

        // The RAW file at the top cannot be edited, so only "Looks" counts as a folder.
        $this->assertSame(['Looks'], $upload->folders);

        $this->get(route('photo-uploads.show', $upload))
            ->assertOk()
            ->assertSee('Cole Haan Nov')
            ->assertSeeInOrder(['Category', "Men&#039;s Fashion"], false)
            ->assertSeeInOrder(['Qty', '12'])
            // Laid out by folder: "Looks", then "Look 2" inside it, then the photo.
            ->assertSeeInOrder(['Looks', '📁 Look 2', 'IMG_0002.jpg'])
            ->assertSee("https://bucket.test/{$first->object_key}?get", false)
            ->assertSee('Incomplete');
    }

    public function test_abandoned_uploads_are_pruned_but_finished_ones_kept(): void
    {
        $user = $this->user();
        $make = fn (string $prefix, string $status, int $uploaded, int $daysAgo) => tap(PhotoUpload::create([
            'user_id' => $user->id, 'shoot_date' => now()->toDateString(), 'category' => 'Beauty',
            'brand' => 'X', 'folder_name' => 'f', 'prefix' => $prefix, 'status' => $status,
            'file_count' => 1, 'uploaded_count' => $uploaded,
        ]), function ($u) use ($daysAgo) {
            $u->files()->create(['relative_path' => 'a.jpg', 'object_key' => "{$u->prefix}/a.jpg", 'size' => 1, 'content_type' => 'image/jpeg']);
            $u->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        });

        $make('p/abandoned', PhotoUpload::UPLOADING, 0, 10);
        $make('p/recent', PhotoUpload::UPLOADING, 0, 2);
        $make('p/partial', PhotoUpload::INCOMPLETE, 1, 10);
        $make('p/done', PhotoUpload::COMPLETED, 1, 30);

        $this->assertSame(1, PhotoUpload::pruneAbandoned());
        $this->assertEqualsCanonicalizing(['p/recent', 'p/partial', 'p/done'], PhotoUpload::pluck('prefix')->all());
        $this->assertSame(3, PhotoUploadFile::count());
    }
}
