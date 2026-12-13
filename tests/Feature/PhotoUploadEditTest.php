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

    public function test_a_completed_shoot_offers_re_edit_but_a_shopify_ready_one_does_not(): void
    {
        $editor = $this->editor();
        $done = $this->upload();
        $this->editRun($done, $editor, ['status' => 'completed', 'total_files' => 3, 'edited_files' => 3, 'pushed_files' => 0]);
        $done->update(['prefix' => 'photoshoots/done']);
        $live = $this->upload();
        $this->editRun($live, $editor, ['status' => 'completed', 'total_files' => 3, 'edited_files' => 3, 'pushed_files' => 3]);

        $this->actingAs($editor)->get(route('photo-uploads.show', $done))
            ->assertOk()->assertSee('Completed')->assertSee('Re-edit')
            ->assertSee(route('photo-editor.index', ['photo_upload' => $done->id]), false);

        $this->actingAs($editor)->get(route('photo-uploads.show', $live))
            ->assertOk()->assertSee('Shopify Ready')->assertDontSee('Re-edit');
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
        $this->assertSame("COLE HAAN · Nov shoot · 28 Nov 2026", $run->name);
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
    // ── Folder by folder ─────────────────────────────────────────────────────

    /** A shoot split the way the photographer splits it: two looks, an SKU folder in each. */
    private function foldered(): PhotoUpload
    {
        $upload = $this->upload([
            'Mannequin/BRD202SHO00633/0_0.jpg'     => PhotoUploadFile::UPLOADED,
            'Mannequin/BRD202SHO00633/1_0.jpg'     => PhotoUploadFile::UPLOADED,
            'Mannequin/BRD202SHO00670/0_0.jpg'     => PhotoUploadFile::UPLOADED,
            'No mannequin/BRD202SHO00720/0_0.jpg'  => PhotoUploadFile::UPLOADED,
            'No mannequin/BRD202SHO00720/0_0.CR3'  => PhotoUploadFile::UPLOADED,
            'RAW only/IMG_1.CR3'                   => PhotoUploadFile::UPLOADED,
        ]);
        $upload->update(['folders' => PhotoUpload::foldersFor($upload->files()->pluck('relative_path'))]);

        return $upload->fresh();
    }

    public function test_folders_are_the_first_level_sub_folders_that_hold_editable_photos(): void
    {
        $this->assertSame(['Mannequin', 'No mannequin'], $this->foldered()->folders);
        $this->assertSame(['Look 2', 'Look 10', ''], PhotoUpload::foldersFor(['Look 10/a.jpg', 'b.jpg', 'Look 2/c.png', 'Look 3/d.nef']));
        $this->assertSame(['2024'], PhotoUpload::foldersFor(['2024/a.jpg']));
    }

    public function test_the_shoot_page_lays_the_photos_out_by_folder_with_an_edit_for_each(): void
    {
        $upload = $this->foldered();

        $this->actingAs($this->editor())->get(route('photo-uploads.show', $upload))
            ->assertOk()
            ->assertSee('3 folders')
            ->assertSeeInOrder(['Mannequin', '📁 BRD202SHO00633', '0_0.jpg', '1_0.jpg', '📁 BRD202SHO00670', 'No mannequin', '📁 BRD202SHO00720', 'RAW only'])
            ->assertSee('Edit all folders together')
            ->assertSee(e(route('photo-editor.index', ['photo_upload' => $upload->id, 'folder' => 'Mannequin'])), false)
            ->assertSee(e(route('photo-editor.index', ['photo_upload' => $upload->id, 'folder' => 'No mannequin'])), false)
            // Nothing in it the editor can open, so no button.
            ->assertDontSee(e(route('photo-editor.index', ['photo_upload' => $upload->id, 'folder' => 'RAW only'])), false);
    }

    public function test_one_folder_opens_in_the_editor_on_its_own(): void
    {
        $upload = $this->foldered();

        $this->actingAs($this->editor())
            ->get(route('photo-editor.index', ['photo_upload' => $upload->id, 'folder' => 'Mannequin']))
            ->assertOk()
            ->assertSee('Folder: <span class="font-semibold">Mannequin</span> only', false)
            ->assertSee('name="photo_upload_folder" value="Mannequin"', false)
            ->assertSee('3 photos to edit');
    }

    public function test_starting_a_folder_edit_records_the_folder_and_refuses_one_that_is_not_there(): void
    {
        Queue::fake();
        $upload = $this->foldered();
        $editor = $this->editor();

        $this->actingAs($editor)
            ->post(route('photo-editor.store'), ['photo_upload_id' => $upload->id, 'photo_upload_folder' => 'No mannequin', 'matching_mode' => 'sku_barcode'])
            ->assertRedirect();

        $run = PhotoEditSession::sole();
        $this->assertSame('No mannequin', $run->photo_upload_folder);
        $this->assertSame("COLE HAAN · Nov shoot · 28 Nov 2026 · No mannequin", $run->name);

        foreach (['Elsewhere', 'RAW only'] as $folder) {
            $this->actingAs($editor)
                ->from(route('photo-editor.index', ['photo_upload' => $upload->id]))
                ->post(route('photo-editor.store'), ['photo_upload_id' => $upload->id, 'photo_upload_folder' => $folder, 'matching_mode' => 'sku_barcode'])
                ->assertSessionHasErrors('photo_upload_id');
        }
        $this->assertSame(1, PhotoEditSession::count());
    }

    public function test_a_folder_scan_takes_only_that_folder_and_reads_the_sku_from_below_it(): void
    {
        $upload = $this->foldered();
        $run = $this->editRun($upload, $this->editor(), [
            'photo_upload_folder' => 'Mannequin', 'status' => 'processing', 'scan_status' => 'pending', 'total_files' => 0,
        ]);

        (new ScanPhotoUploadJob($run->id))->handle();

        $this->assertSame(3, $run->fresh()->total_files);
        $this->assertEqualsCanonicalizing(
            ['BRD202SHO00633', 'BRD202SHO00670'],
            PhotoEditGroup::where('photo_edit_session_id', $run->id)->pluck('sku')->all(),
        );
        $this->assertSame(0, PhotoEditItem::where('photo_edit_session_id', $run->id)->where('bucket_key', 'like', '%No-mannequin%')->count());

        // The whole shoot at once still finds the SKU folder under "Mannequin", not "Mannequin" itself.
        $whole = $this->editRun($upload, $this->editor('Second'), ['status' => 'processing', 'scan_status' => 'pending', 'total_files' => 0]);
        (new ScanPhotoUploadJob($whole->id))->handle();
        $this->assertEqualsCanonicalizing(
            ['BRD202SHO00633', 'BRD202SHO00670', 'BRD202SHO00720'],
            PhotoEditGroup::where('photo_edit_session_id', $whole->id)->pluck('sku')->all(),
        );
    }

    public function test_the_shoot_status_is_its_least_finished_folder(): void
    {
        $upload = $this->foldered();
        $editor = $this->editor();

        $this->editRun($upload, $editor, ['photo_upload_folder' => 'Mannequin', 'status' => 'completed', 'pushed_files' => 3]);
        $upload = $upload->fresh();

        // One folder on Shopify, the other not started: the shoot is being edited, not ready.
        $this->assertSame(PhotoUpload::EDIT_EDITING, $upload->editStatus());
        $this->assertNull($upload->sharedEditSession());
        $this->assertSame([PhotoUpload::EDIT_EDITING], [PhotoUpload::whereEditStatus(PhotoUpload::EDIT_EDITING)->sole()->editStatus()]);
        $this->assertSame(0, PhotoUpload::whereEditStatus(PhotoUpload::EDIT_SHOPIFY)->count());

        $this->actingAs($editor)->get(route('photo-uploads.index'))
            ->assertSee('1 of 2 folders Shopify Ready')
            ->assertSee('See folders');

        $this->editRun($upload, $editor, ['photo_upload_folder' => 'No mannequin', 'status' => 'completed', 'edited_files' => 1]);
        $this->assertSame(PhotoUpload::EDIT_COMPLETED, $upload->fresh()->editStatus());

        $this->editRun($upload, $editor, ['photo_upload_folder' => 'No mannequin', 'status' => 'failed']);
        $this->assertSame(PhotoUpload::EDIT_FAILED, $upload->fresh()->editStatus());

        $this->editRun($upload, $editor, ['photo_upload_folder' => 'No mannequin', 'status' => 'completed', 'pushed_files' => 1]);
        $this->assertSame(PhotoUpload::EDIT_SHOPIFY, $upload->fresh()->editStatus());
        $this->assertSame(1, PhotoUpload::whereEditStatus(PhotoUpload::EDIT_SHOPIFY)->count());

        // A whole-shoot run afterwards speaks for every folder again.
        $whole = $this->editRun($upload, $editor, ['status' => 'configuring']);
        $this->assertSame(PhotoUpload::EDIT_EDITING, $upload->fresh()->editStatus());
        $this->assertSame($whole->id, $upload->fresh()->sharedEditSession()?->id);
    }
    // ── Download and delete ──────────────────────────────────────────────────

    public function test_download_links_cover_the_photos_in_the_bucket_keeping_the_folders(): void
    {
        $upload = $this->foldered();

        $all = $this->actingAs($this->editor())->getJson(route('photo-uploads.download', $upload))->assertOk();
        $this->assertSame('COLE HAAN 2026-11-28 Nov shoot.zip', $all['name']);
        $this->assertContains('Nov shoot/Mannequin/BRD202SHO00633/0_0.jpg', array_column($all['files'], 'path'));
        $this->assertCount(6, $all['files']);                      // RAW files too: it is the photographer's shoot
        $this->assertStringStartsWith("https://bucket.test/{$upload->prefix}/", $all['files'][0]['url']);

        $one = $this->actingAs($this->editor('Second'))
            ->getJson(route('photo-uploads.download', [$upload, 'folder' => 'No mannequin']))->assertOk();
        $this->assertSame('COLE HAAN 2026-11-28 Nov shoot No mannequin.zip', $one['name']);
        $this->assertEqualsCanonicalizing(
            ['Nov shoot/No mannequin/BRD202SHO00720/0_0.jpg', 'Nov shoot/No mannequin/BRD202SHO00720/0_0.CR3'],
            array_column($one['files'], 'path'),
        );

        // Missing files are not offered; nothing climbs out of the folder.
        $upload->update(['prefix' => 'photoshoots/elsewhere']);      // the helper reuses one bucket folder
        $odd = $this->upload(['../../etc/IMG_1.jpg' => PhotoUploadFile::UPLOADED, 'x/IMG_2.jpg' => PhotoUploadFile::PENDING]);
        $paths = array_column($this->getJson(route('photo-uploads.download', $odd))->json('files'), 'path');
        $this->assertSame(['Nov shoot/etc/IMG_1.jpg'], $paths);

        $this->actingAs($this->user('Nobody'))->getJson(route('photo-uploads.download', $upload))->assertForbidden();
    }

    public function test_only_a_super_admin_deletes_a_shoot_and_its_files_leave_the_bucket(): void
    {
        Queue::fake();
        $upload = $this->foldered();
        $upload->files()->first()->update(['thumb_key' => 'photoshoot-thumbs/preview.jpg']);
        $keys   = $upload->files()->pluck('object_key')->push('photoshoot-thumbs/preview.jpg')->sort()->values()->all();
        $editor = $this->editor();

        $this->actingAs($editor)->get(route('photo-uploads.show', $upload))
            ->assertSee('Download all')
            ->assertDontSee(route('photo-uploads.destroy', $upload) . '"', false);
        $this->actingAs($editor)->delete(route('photo-uploads.destroy', $upload))->assertForbidden();
        $this->actingAs($this->photographer)->delete(route('photo-uploads.destroy', $upload))->assertForbidden();

        $admin = $this->user('Admin', ['is_super_admin' => true]);
        $this->actingAs($admin)->get(route('photo-uploads.history'))
            ->assertSee(route('photo-uploads.destroy', $upload), false);

        $run = $this->editRun($upload, $editor, ['status' => 'completed']);

        $this->actingAs($admin)->from(route('photo-uploads.show', $upload))
            ->delete(route('photo-uploads.destroy', $upload))
            ->assertRedirect(route('photo-uploads.history'))
            ->assertSessionHas('success');

        $this->assertNull(PhotoUpload::find($upload->id));
        $this->assertSame(0, PhotoUploadFile::where('photo_upload_id', $upload->id)->count());
        $this->assertNull($run->fresh()->photo_upload_id);          // the edit run is kept

        // The exact keys, not the folder — a new upload may get the same folder —
        // and the previews with them, on a queue Horizon actually works.
        Queue::assertPushedOn(\App\Support\Queues::MAINTENANCE, \App\Jobs\DeletePhotoUploadObjectsJob::class,
            fn ($job) => collect($job->keys)->sort()->values()->all() === $keys);
    }

    public function test_editing_a_folder_named_after_its_sku_reads_the_sku_from_the_folder(): void
    {
        $upload = $this->upload([
            'CMI103DKW00114/0_0.jpg' => PhotoUploadFile::UPLOADED,
            'CMI103DKW00114/1_0.jpg' => PhotoUploadFile::UPLOADED,
            'CMI103DKW00212/0_0.jpg' => PhotoUploadFile::UPLOADED,
        ]);
        $run = $this->editRun($upload, $this->editor(), [
            'status' => 'processing', 'scan_status' => 'pending', 'total_files' => 0, 'photo_upload_folder' => 'CMI103DKW00114',
        ]);

        (new ScanPhotoUploadJob($run->id))->handle();

        $this->assertSame(['CMI103DKW00114', 'CMI103DKW00114'],
            PhotoEditItem::where('photo_edit_session_id', $run->id)->pluck('sku_detected')->all());
    }

    public function test_a_folder_can_be_renamed_and_its_edit_follows_it(): void
    {
        $upload = $this->foldered();
        $editor = $this->editor();
        $run    = $this->editRun($upload, $editor, ['photo_upload_folder' => 'Mannequin', 'name' => 'COLE HAAN · Nov shoot · 28 Nov 2026 · Mannequin']);

        $this->actingAs($editor)->get(route('photo-uploads.show', $upload))
            ->assertSee('Rename this folder')
            ->assertSee(route('photo-uploads.rename-folder', $upload), false);

        $this->actingAs($editor)->from(route('photo-uploads.show', $upload))
            ->patch(route('photo-uploads.rename-folder', $upload), ['from' => 'Mannequin', 'to' => '  With  mannequin '])
            ->assertRedirect(route('photo-uploads.show', $upload))
            ->assertSessionHas('success', 'Renamed “Mannequin” to “With mannequin”.');

        $upload->refresh();
        $this->assertSame(['No mannequin', 'With mannequin'], $upload->folders);
        $this->assertEqualsCanonicalizing([
            'With mannequin/BRD202SHO00633/0_0.jpg', 'With mannequin/BRD202SHO00633/1_0.jpg', 'With mannequin/BRD202SHO00670/0_0.jpg',
            'No mannequin/BRD202SHO00720/0_0.jpg', 'No mannequin/BRD202SHO00720/0_0.CR3', 'RAW only/IMG_1.CR3',
        ], $upload->files()->pluck('relative_path')->all());

        // The photos stay put in the bucket.
        $this->assertSame("{$upload->prefix}/Mannequin/BRD202SHO00633/0_0.jpg",
            $upload->files()->where('relative_path', 'With mannequin/BRD202SHO00633/0_0.jpg')->value('object_key'));

        $run->refresh();
        $this->assertSame('With mannequin', $run->photo_upload_folder);
        $this->assertSame('COLE HAAN · Nov shoot · 28 Nov 2026 · With mannequin', $run->name);
    }

    public function test_a_rename_cannot_clash_with_another_folder_or_hold_a_slash(): void
    {
        $upload = $this->foldered();
        $this->actingAs($this->editor())->from(route('photo-uploads.show', $upload));

        $this->patch(route('photo-uploads.rename-folder', $upload), ['from' => 'Mannequin', 'to' => 'no MANNEQUIN'])
            ->assertSessionHas('error', 'There is already a folder called “no MANNEQUIN” in this shoot.');
        $this->patch(route('photo-uploads.rename-folder', $upload), ['from' => 'Mannequin', 'to' => 'a/b'])
            ->assertSessionHas('error');
        $this->patch(route('photo-uploads.rename-folder', $upload), ['from' => 'Nope', 'to' => 'x'])
            ->assertSessionHas('error');
        $this->patch(route('photo-uploads.rename-folder', $upload), ['from' => '', 'to' => 'x'])
            ->assertSessionHasErrors('from');

        $this->assertSame(['Mannequin', 'No mannequin'], $upload->fresh()->folders);

        $this->actingAs($this->user('Nobody'))
            ->patch(route('photo-uploads.rename-folder', $upload), ['from' => 'Mannequin', 'to' => 'x'])
            ->assertForbidden();
    }

    public function test_the_delete_job_removes_only_the_given_keys(): void
    {
        $disk = Storage::disk(PhotoUpload::DISK);
        $disk->put('photoshoots/a/old/1.jpg', 'x');
        $disk->put('photoshoots/a/old/2.jpg', 'x');
        $disk->put('photoshoots/a/old/new.jpg', 'x');                // a later upload in the same folder

        (new \App\Jobs\DeletePhotoUploadObjectsJob(['photoshoots/a/old/1.jpg', 'photoshoots/a/old/2.jpg', 'photoshoots/a/old/gone.jpg']))->handle();

        $this->assertFalse($disk->exists('photoshoots/a/old/1.jpg'));
        $this->assertFalse($disk->exists('photoshoots/a/old/2.jpg'));
        $this->assertTrue($disk->exists('photoshoots/a/old/new.jpg'));
    }
}
