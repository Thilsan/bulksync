<?php

namespace Tests\Feature;

use App\Models\PhotoEditSession;
use App\Models\PhotoUpload;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** All Uploads: every shoot, filtered and paged; and the latest few under the upload form. */
class PhotoUploadListTest extends TestCase
{
    use RefreshDatabase;

    private User $photographer;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->photographer = $this->user('Photographer', ['perm_photo_upload' => true]);
    }

    private function user(string $name, array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => $name, 'email' => str($name)->slug() . '@example.test',
            'password' => 'password', 'is_active' => true,
        ], $attributes));
    }

    private function shoot(array $attributes = []): PhotoUpload
    {
        $this->n++;

        return PhotoUpload::create(array_merge([
            'user_id' => $this->photographer->id, 'shoot_date' => '2026-11-20', 'category' => 'Beauty',
            'brand' => 'BRAND', 'folder_name' => "Folder {$this->n}", 'prefix' => "photoshoots/p{$this->n}",
            'status' => PhotoUpload::COMPLETED, 'file_count' => 3, 'uploaded_count' => 3,
        ], $attributes));
    }

    private function editRun(PhotoUpload $upload, array $attributes = []): PhotoEditSession
    {
        return PhotoEditSession::create(array_merge([
            'user_id' => $this->photographer->id, 'name' => 'Run', 'onedrive_link' => '', 'source' => 'photoshoot',
            'photo_upload_id' => $upload->id, 'matching_mode' => 'sku_barcode', 'edits' => [],
            'status' => 'processing', 'scan_status' => 'scanned', 'total_files' => 3,
        ], $attributes));
    }

    /** @return list<string> folder names on the page, in order */
    private function folders(array $query = []): array
    {
        $html = $this->actingAs($this->photographer)->get(route('photo-uploads.history', $query))->assertOk()->getContent();
        preg_match_all('/>(Folder \d+)</', $html, $m);

        return $m[1];
    }

    public function test_it_pages_through_every_shoot_newest_first(): void
    {
        foreach (range(1, 30) as $i) {
            $this->shoot()->forceFill(['created_at' => now()->subMinutes(30 - $i)])->save();
        }

        $first = $this->folders();
        $this->assertCount(25, $first);
        $this->assertSame('Folder 30', $first[0]);

        $this->assertSame(['Folder 5', 'Folder 4', 'Folder 3', 'Folder 2', 'Folder 1'], $this->folders(['page' => 2]));
    }

    public function test_the_filters_narrow_the_list(): void
    {
        $other = $this->user('Second Shooter', ['perm_photo_upload' => true]);

        $this->shoot(['brand' => 'COLE HAAN', 'category' => "Men's Fashion", 'shoot_date' => '2026-11-01']);    // Folder 1
        $this->shoot(['brand' => 'RAGO', 'category' => 'Lingerie', 'shoot_date' => '2026-11-15',
            'status' => PhotoUpload::INCOMPLETE, 'uploaded_count' => 1]);                                      // Folder 2
        $this->shoot(['brand' => 'COLE HAAN', 'category' => 'Leather Goods', 'shoot_date' => '2026-11-28',
            'user_id' => $other->id, 'folder_name' => 'Wallets Nov']);                                          // Wallets Nov

        $this->assertSame(['Folder 1'], $this->folders(['brand' => 'cole haan', 'category' => "Men's Fashion"]));
        $this->assertSame(['Folder 2'], $this->folders(['category' => 'Lingerie']));
        $this->assertSame(['Folder 2'], $this->folders(['status' => PhotoUpload::INCOMPLETE]));
        $this->assertSame(['Folder 2'], $this->folders(['from' => '2026-11-10', 'to' => '2026-11-20']));
        $this->assertSame(['Folder 1', 'Folder 2'], $this->folders(['user' => $this->photographer->id]));

        $this->actingAs($this->photographer)->get(route('photo-uploads.history', ['q' => 'wallets']))
            ->assertSee('Wallets Nov')->assertDontSee('Folder 1');
        $this->actingAs($this->photographer)->get(route('photo-uploads.history', ['q' => 'rago']))
            ->assertSee('Folder 2')->assertDontSee('Folder 1');
    }

    public function test_the_edit_status_filter_agrees_with_the_badge_for_every_status(): void
    {
        $none     = $this->shoot();
        $editing  = $this->shoot();  $this->editRun($editing, ['status' => 'configuring']);
        $done     = $this->shoot();  $this->editRun($done, ['status' => 'completed', 'edited_files' => 3]);
        $pushing  = $this->shoot();  $this->editRun($pushing, ['status' => 'completed', 'pushed_files' => 1])
            ->items()->create(['filename' => 'a.jpg', 'sku_detected' => 'S', 'status' => 'pushing']);
        $shopify  = $this->shoot();  $this->editRun($shopify, ['status' => 'completed', 'pushed_files' => 3]);
        $failed   = $this->shoot();  $this->editRun($failed, ['status' => 'failed']);
        $empty    = $this->shoot();  $this->editRun($empty, ['status' => 'completed', 'total_files' => 0]);
        // An old failed run replaced by a newer finished one: the newer one counts.
        $redone   = $this->shoot();
        $this->editRun($redone, ['status' => 'failed']);
        $this->editRun($redone, ['status' => 'completed', 'pushed_files' => 2]);

        $all = PhotoUpload::withEditStatus()->get();

        foreach (array_keys(PhotoUpload::EDIT_STATUSES) as $status) {
            $byBadge  = $all->filter(fn ($u) => $u->editStatus() === $status)->pluck('id')->sort()->values()->all();
            $byFilter = PhotoUpload::whereEditStatus($status)->pluck('id')->sort()->values()->all();

            $this->assertSame($byBadge, $byFilter, "Filter and badge disagree on '{$status}'");
        }

        $this->assertSame([$none->id], PhotoUpload::whereEditStatus(PhotoUpload::EDIT_NOT_STARTED)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$shopify->id, $redone->id], PhotoUpload::whereEditStatus(PhotoUpload::EDIT_SHOPIFY)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$failed->id, $empty->id], PhotoUpload::whereEditStatus(PhotoUpload::EDIT_FAILED)->pluck('id')->all());
        $this->assertSame([$pushing->id], PhotoUpload::whereEditStatus(PhotoUpload::EDIT_PUSHING)->pluck('id')->all());
        $this->assertSame([$editing->id], PhotoUpload::whereEditStatus(PhotoUpload::EDIT_EDITING)->pluck('id')->all());
        $this->assertSame([$done->id], PhotoUpload::whereEditStatus(PhotoUpload::EDIT_COMPLETED)->pluck('id')->all());

        $page = $this->actingAs($this->photographer)
            ->get(route('photo-uploads.history', ['edit_status' => PhotoUpload::EDIT_SHOPIFY]))->assertOk();
        $page->assertSee($shopify->folder_name)->assertSee($redone->folder_name)->assertDontSee($done->folder_name . '<', false);
    }

    public function test_the_upload_page_shows_the_latest_ten_and_links_to_all(): void
    {
        foreach (range(1, 12) as $i) {
            $this->shoot()->forceFill(['created_at' => now()->subMinutes(12 - $i)])->save();
        }

        $html = $this->actingAs($this->photographer)->get(route('photo-uploads.index'))
            ->assertOk()
            ->assertSee('id="recent-uploads"', false)
            ->assertSee('View all 12')
            ->assertSee(route('photo-uploads.history'), false)
            ->getContent();

        preg_match_all('/>(Folder \d+)</', $html, $m);
        $this->assertCount(10, $m[1]);
        $this->assertSame('Folder 12', $m[1][0]);
        $this->assertNotContains('Folder 1', $m[1]);
    }

    public function test_a_shoot_without_a_brand_shows_its_categories_and_hides_the_brand_filter(): void
    {
        $shoot = $this->shoot(['brand' => null, 'category' => null, 'categories' => ['Beauty', 'Home']]);

        $this->assertSame('Beauty, Home', $shoot->fresh()->category);

        $this->actingAs($this->photographer)->get(route('photo-uploads.history'))
            ->assertOk()
            ->assertSee('Folder 1')
            ->assertSee('Beauty')
            ->assertSee('+1')
            ->assertDontSee('Any brand');

        $this->assertSame(['Folder 1'], $this->folders(['category' => 'Home']));
        $this->assertSame([], $this->folders(['category' => 'Lingerie']));

        $this->actingAs($this->photographer)->get(route('photo-uploads.show', $shoot))
            ->assertOk()
            ->assertSee('Categories')
            ->assertSee('Home')
            ->assertDontSee('>Brand<', false);
    }

    public function test_editors_can_browse_all_uploads_and_the_sidebar_offers_it(): void
    {
        $this->shoot();
        $editor = $this->user('Editor', ['perm_photo_editor' => true]);

        $this->actingAs($editor)->get(route('photo-uploads.history'))
            ->assertOk()
            ->assertSee('Folder 1')
            ->assertSee('All Uploads')
            ->assertDontSee('New upload');        // editors do not upload

        $this->actingAs($this->user('Nobody'))->get(route('photo-uploads.history'))->assertForbidden();
    }

    public function test_the_sidebar_offers_new_upload_to_the_photographer_only(): void
    {
        $this->actingAs($this->photographer)->get(route('photo-uploads.history'))
            ->assertSee('All Uploads')
            ->assertSee(route('photo-uploads.index'), false)
            ->assertSee('New Upload');

        $this->actingAs($this->user('Editor', ['perm_photo_editor' => true]))->get(route('photo-uploads.history'))
            ->assertSee('All Uploads')
            ->assertDontSee('New Upload');
    }

    public function test_the_list_shows_qty_and_a_dash_for_older_shoots_without_one(): void
    {
        $this->shoot(['quantity' => 1250]);
        $this->shoot(['quantity' => null]);

        $this->actingAs($this->photographer)->get(route('photo-uploads.history'))
            ->assertOk()
            ->assertSee('Qty')
            ->assertSee('1,250')
            ->assertSee('—');
    }

    public function test_bad_filter_values_are_refused_rather_than_ignored(): void
    {
        $this->actingAs($this->photographer)
            ->get(route('photo-uploads.history', ['edit_status' => 'nonsense']))
            ->assertSessionHasErrors('edit_status');
    }
    // ── Live status ──────────────────────────────────────────────────────────

    public function test_an_editor_sets_the_live_status_once_the_edit_is_completed(): void
    {
        $editor = $this->user('Editor', ['perm_photo_editor' => true]);
        $done   = $this->shoot();
        $this->editRun($done, ['status' => 'completed', 'edited_files' => 3]);

        $this->actingAs($editor)->get(route('photo-uploads.history'))
            ->assertSee('Live status')
            ->assertSee('Set live status…')
            ->assertSee(route('photo-uploads.live-status', $done), false);

        $this->actingAs($editor)->from(route('photo-uploads.history'))
            ->patch(route('photo-uploads.live-status', $done), ['live_status' => PhotoUpload::LIVE_PARTIAL])
            ->assertRedirect(route('photo-uploads.history'));

        $done->refresh();
        $this->assertSame(PhotoUpload::LIVE_PARTIAL, $done->live_status);
        $this->assertSame($editor->id, $done->live_status_by);
        $this->assertNotNull($done->live_status_at);

        $this->actingAs($editor)->get(route('photo-uploads.show', $done))
            ->assertSee('name="live_status" x-ref="input" value="partially_live"', false)
            ->assertSeeInOrder(['by', 'Editor', $done->live_status_at->format('d M, H:i')]);

        $this->actingAs($editor)->get(route('photo-uploads.history'))
            ->assertSeeInOrder(['Partially live', 'by', 'Editor']);

        // Cleared again.
        $this->actingAs($editor)->patch(route('photo-uploads.live-status', $done), ['live_status' => '']);
        $this->assertNull($done->fresh()->live_status);
        $this->assertNull($done->fresh()->live_status_by);
    }

    public function test_the_live_status_waits_for_the_edit_and_for_the_editor_team(): void
    {
        $editor = $this->user('Editor', ['perm_photo_editor' => true]);
        $fresh  = $this->shoot();

        $this->actingAs($editor)->patch(route('photo-uploads.live-status', $fresh), ['live_status' => PhotoUpload::LIVE_LIVE])
            ->assertSessionHas('error');
        $this->assertNull($fresh->fresh()->live_status);

        $this->editRun($fresh, ['status' => 'completed', 'pushed_files' => 3]);

        // The photographer sees it but does not set it.
        $this->actingAs($this->photographer)->patch(route('photo-uploads.live-status', $fresh), ['live_status' => PhotoUpload::LIVE_LIVE])
            ->assertForbidden();
        $this->actingAs($editor)->patch(route('photo-uploads.live-status', $fresh), ['live_status' => 'nonsense'])
            ->assertSessionHasErrors('live_status');

        $this->actingAs($editor)->patch(route('photo-uploads.live-status', $fresh), ['live_status' => PhotoUpload::LIVE_LIVE]);
        $this->actingAs($this->photographer)->get(route('photo-uploads.history'))
            ->assertSee('Live')
            ->assertDontSee('Set live status…');
    }

    public function test_all_uploads_filters_by_live_status(): void
    {
        $this->shoot(['live_status' => PhotoUpload::LIVE_WRONG]);     // Folder 1
        $this->shoot(['live_status' => PhotoUpload::LIVE_LIVE]);      // Folder 2
        $this->shoot();                                               // Folder 3

        $this->assertSame(['Folder 1'], $this->folders(['live_status' => PhotoUpload::LIVE_WRONG]));
        $this->assertSame(['Folder 3'], $this->folders(['live_status' => 'none']));
    }
}
