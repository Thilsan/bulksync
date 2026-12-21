<?php

namespace App\Http\Controllers;

use App\Jobs\EditPhotoItemJob;
use App\Jobs\PushEditedPhotoJob;
use App\Jobs\ScanPhotoEditFolderJob;
use App\Jobs\ScanPhotoUploadJob;
use App\Jobs\ScanShopifySkusJob;
use App\Models\PhotoEditGroup;
use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\PhotoUpload;
use App\Models\Store;
use App\Models\User;
use App\Services\OneDriveService;
use App\Services\ImageProcessingService;
use App\Services\PhotoroomService;
use App\Services\SetLayoutService;
use App\Services\ShopifyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use App\Support\PhotoLane;
use App\Support\Queues;

/**
 * Fetch product photos from OneDrive, edit them through Photoroom, review the
 * results, then push the keepers to Shopify.
 *
 * Separate from BulkUploadController on purpose: a bulk upload is one
 * unattended run from folder to Shopify, while this stops in the middle and
 * waits for a person to decide what was worth keeping.
 */
class PhotoEditorController extends Controller implements HasMiddleware
{
    public function __construct(
        private PhotoroomService $photoroom,
    ) {}

    /**
     * Gated on the feature permission, not just hidden from the sidebar. Every
     * run here spends Photoroom credit, so reaching the URL directly must not
     * be enough.
     */
    public static function middleware(): array
    {
        return [
            new Middleware(function (Request $request, \Closure $next) {
                abort_unless($request->user()?->hasFeature('photo_editor'), 403, 'You do not have access to the Photo Editor.');
                return $next($request);
            }),
        ];
    }

    // ── Views ──────────────────────────────────────────────────────────────

    public function index(Request $request): View
    {
        $user = auth()->user();

        // Arrived from a photoshoot upload's "Edit" button: that shoot is the
        // source, in place of a OneDrive link.
        $photoUpload = $request->filled('photo_upload')
            ? PhotoUpload::find($request->integer('photo_upload'))
            : null;

        // …or from one folder of it, edited on its own.
        $photoUploadFolder = $photoUpload && $request->filled('folder')
            && in_array((string) $request->query('folder'), $photoUpload->folderKeys(), true)
            ? (string) $request->query('folder')
            : null;

        return view('photo-editor.index', [
            'photoUpload'          => $photoUpload,
            'photoUploadFolder'    => $photoUploadFolder,
            'photoUploadEditable'  => $photoUpload?->editableCount($photoUploadFolder) ?? 0,

            'onedriveConfigured'   => !empty($user->onedrive_access_token),
            'photoroomConfigured'  => $this->photoroom->isConfigured(),
            'isSandbox'            => $this->photoroom->isSandbox(),

            // Photoroom's own figure, or null. See accountUsage(): a run gets
            // planned against this, so a number we reconstructed ourselves is
            // worse than none.
            'usage'                => $this->photoroom->accountUsage(),


            // What the settings block on the form starts filled in with. Same
            // array the session is created with, so the two cannot drift.
            'defaultEdits'         => PhotoroomService::defaultEdits(),

            // The option lists live on the service, so the form, the validation
            // rules and the API mapping can never disagree about what exists.
            'sizePresets'   => PhotoroomService::SIZE_PRESETS,
            'vmModels'      => PhotoroomService::VIRTUAL_MODEL_PRESETS,
            'vmScenes'      => PhotoroomService::VIRTUAL_MODEL_SCENES,
            'vmPoses'       => PhotoroomService::VIRTUAL_MODEL_POSES,
            'shadowModes'   => PhotoroomService::SHADOW_MODES,
            'shadowSpreads' => PhotoroomService::SHADOW_SPREADS,
            'shadowDirs'    => PhotoroomService::SHADOW_DIRECTIONS,
            'shadowPoses'   => PhotoroomService::SHADOW_POSES,
            // Food and Vehicles are trained for subjects this catalogue does
            // not sell; offering them only invites a silent no-op. The
            // service still accepts them for anything set before now.
            'beautifyModes' => array_intersect_key(
                PhotoroomService::BEAUTIFY_MODES,
                array_flip(['', 'ai.auto']),
            ),
            'textModes'     => PhotoroomService::TEXT_REMOVAL_MODES,

            // Straightening happens on our side, before the upload, so its
            // options belong to the local image service rather than Photoroom.
            'rotations'     => ImageProcessingService::INPUT_ROTATIONS,
        ]);
    }

    public function history(): View
    {
        // Summed over every run this person can see, not just the page of
        // twenty below it — a total that changed when you turned the page
        // would not be a total.
        $totals = $this->scope()
            ->selectRaw('COUNT(*) AS sessions')
            ->selectRaw('COALESCE(SUM(total_files), 0)  AS found')
            ->selectRaw('COALESCE(SUM(edited_files), 0) AS edited')
            ->selectRaw('COALESCE(SUM(pushed_files), 0) AS pushed')
            ->selectRaw('COALESCE(SUM(failed_files), 0) AS failed')
            ->first();

        /*
         * Who ran it, eagerly, and only where it can be shown. A super admin's
         * history is everybody's runs in one list with nothing saying whose,
         * which is fine until two people are editing the same brand and a run
         * has to be asked about. Everyone else sees only their own, so the
         * column would be their own name sixty times.
         */
        $isSuperAdmin = (bool) auth()->user()->is_super_admin;

        return view('photo-editor.history', [
            'usage'        => $this->photoroom->accountUsage(),
            'periods'      => $this->billingPeriods(),
            'sessions'     => $this->scope()
                ->with($isSuperAdmin ? ['store', 'user'] : ['store'])
                ->latest()
                ->paginate(20),
            'totals'       => $totals,
            'showOwner'    => $isSuperAdmin,
        ]);
    }

    public function show(PhotoEditSession $session): View
    {
        $this->authorizeSession($session);

        return view('photo-editor.show', [
            'session'       => $session,
            'isSandbox'     => $this->photoroom->isSandbox(),
            'retentionDays' => (int) config('services.photoroom.retention_days', 7),

            // So the run's destination can be corrected without fetching the
            // whole folder again. See changeStore().
            'stores'        => Store::accessibleBy(auth()->user())->orderBy('name')->get(),
        ]);
    }

    // ── Actions ────────────────────────────────────────────────────────────

    /**
     * Start a run: where the photos are, and what should be done to them.
     *
     * The settings are chosen here for the folder as a whole. A run of thirty
     * SKUs that all want the same treatment is one decision, not thirty
     * identical ones — and the operator usually knows what they shot before
     * they paste the link. The configure screen still opens afterwards
     * carrying these forward, so a SKU that genuinely wants something else can
     * still be set to differ against the actual photos, and nothing reaches
     * Photoroom until it is started from there.
     */
    /**
     * Start a run from SKUs that are already on Shopify.
     *
     * The other way in. store() above takes a OneDrive folder of shoot files;
     * this takes a pasted list of SKUs and fetches each product's first image
     * from the storefront, so a picture that is already live can be redone and
     * put back in the slot it came from.
     *
     * Deliberately a second action rather than a mode of the first. They share
     * a session, a configure screen and a push, but almost nothing about
     * getting the photographs in: no folder link, no SKU matching to do — the
     * operator has already said which products they mean — and no orientation
     * to correct, because a picture on a product page has been through all of
     * that once already.
     */
    public function storeFromShopify(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            // A whole collection: a few thousand SKUs of ~20 characters each.
            'skus'  => ['required', 'string', 'max:500000'],
            'name'  => ['nullable', 'string', 'max:120'],
            'edits' => ['nullable', 'array'],
            'skip_on_baseline' => ['nullable', 'boolean'],
            'images_per_sku'   => ['nullable', 'integer', 'in:1,2'],
        ], [
            'skus.required' => 'Paste the SKUs, one per line.',
        ]);

        /*
         * Split on anything a paste might carry: a column out of a spreadsheet
         * arrives newline-separated, a copied cell range can be tab- or
         * comma-separated, and a list typed by hand is whatever the typist
         * felt like. Duplicates are dropped — the same SKU twice would fetch
         * one picture, edit it twice and push both into one slot.
         */
        $skus = collect(preg_split('/[\r\n,;\t]+/', $validated['skus']))
            ->map(fn ($s) => trim((string) $s))
            ->filter()
            ->unique()
            ->values();

        if ($skus->isEmpty()) {
            return back()->withErrors(['skus' => 'No SKUs could be read from that.'])->withInput();
        }

        /*
         * No ceiling on the count. A whole collection is a normal request, and
         * ScanShopifySkusJob reads it in chunks, so a long list no longer holds
         * one worker past its timeout. The money guard is in start(), where
         * PHOTOROOM_MAX_IMAGES is checked against what will actually be billed.
         */

        $edits = PhotoroomService::defaultEdits();

        if (!empty($validated['edits'])) {
            $edits = $this->editsFromRequest($validated['edits'], $edits);
        }

        $session = PhotoEditSession::create([
            'user_id'       => auth()->id(),
            'store_id'      => Store::getActive()?->id,
            'name'          => ($validated['name'] ?? null) ?: 'Shopify ' . now()->format('Y-m-d H:i'),
            'source'        => 'shopify',
            'onedrive_link' => '',
            'matching_mode' => 'sku_barcode',
            'edits'         => $edits,
            'status'        => 'processing',
            'scan_status'   => 'pending',
        ]);

        ScanShopifySkusJob::dispatch(
            $session->id,
            $skus->all(),
            0,
            $request->boolean('skip_on_baseline'),
            (int) $request->input('images_per_sku', 2),
        )
            ->onQueue(config('services.photo_editor.scan_queue', Queues::PHOTOS));

        return redirect()->route('photo-editor.configure', $session)->with(
            'info',
            'Fetching ' . $skus->count() . ' ' . Str::plural('product', $skus->count())
            . ' from Shopify. Nothing is sent to Photoroom until you start the run.',
        );
    }

    /** The store's collections, for the picker on the Shopify tab. */
    /**
     * Product types for grouping the collection picker, matched on the title.
     *
     * First match wins, so the order matters: "Men's Watches" is a watch
     * collection before it is a men's one, and "Aigner Kids" is kids before it
     * is clothing. Brand-only names match nothing and land in Other.
     */
    private const COLLECTION_GROUPS = [
        'Fragrances'     => '/fragrance|perfume|parfum|\beau de|cologne|\boud\b|musk|attar|bakhoor|bukhoor/i',
        'Watches'        => '/watch/i',
        'Jewellery'      => '/jewel|bracelet|necklace|\brings?\b|earring|pendant|bangle|anklet/i',
        'Bags & Luggage' => '/\bbags?\b|handbag|luggage|suitcase|trolley|wallet|backpack|\btote|clutch|purse/i',
        'Footwear'       => '/shoe|sneaker|footwear|sandal|\bboots?\b|heels|slipper|loafer|trainer/i',
        'Beauty'         => '/beauty|make ?up|skin ?care|lipstick|cosmetic|\bnails?\b|\bhair\b|mascara|serum/i',
        'Kids & Baby'    => '/\bkids?\b|\bbaby\b|\bgirls?\b|\bboys?\b|junior|infant|toddler|children/i',
        'Clothing'       => '/shirt|hoodie|sweatshirt|\bpolo|dress|gown|abaya|kaftan|jeans?\b|trouser|jacket|activewear|clothing|\btops?\b|skirt|swim|blazer|shorts|legging|bra\b|lingerie|shapewear|socks/i',
        'Accessories'    => '/sunglass|eyewear|\bbelts?\b|\bties?\b|\bcaps?\b|\bhats?\b|scarf|scarves|\bpens?\b|accessor|figurine|merchandise|keychain/i',
        'Home & Linen'   => '/\bhome\b|linen|towel|\bbed|candle|decor|cushion|kitchen/i',
    ];

    public static function collectionGroup(string $title): string
    {
        foreach (self::COLLECTION_GROUPS as $group => $pattern) {
            if (preg_match($pattern, $title)) {
                return $group;
            }
        }

        return 'Other';
    }

    public function shopifyCollections(Request $request): JsonResponse
    {
        // With ?q= the picker is asking Shopify directly, for a title its
        // loaded list did not have.
        $q = trim((string) $request->query('q', ''));

        try {
            $shopify     = $this->shopifyForActiveStore();
            $collections = array_map(
                fn (array $c) => $c + ['group' => self::collectionGroup($c['title'])],
                $q !== '' ? $shopify->searchCollections(mb_substr($q, 0, 100)) : $shopify->listCollections(),
            );

            return response()->json([
                'collections' => $collections,
                'groups'      => array_merge(array_keys(self::COLLECTION_GROUPS), ['Other']),
            ]);
        } catch (\Throwable $e) {
            Log::warning('PhotoEditor: could not list collections: ' . $e->getMessage());

            return response()->json(['error' => 'Could not read the collections from Shopify.'], 502);
        }
    }

    /**
     * Every SKU in one collection, ready to paste into the form.
     *
     * Products this system has already edited and pushed are left out unless
     * asked for, so running the same collection again picks up only what is
     * still to do. "Edited" means a pushed
     * photo for that SKU on this store; one still waiting for review has not
     * reached the shelf and does not count.
     */
    public function shopifyCollectionSkus(Request $request): JsonResponse
    {
        // By hand rather than validate(): this is fetched by script, and a
        // failed validate() here answered with a redirect, not a 422.
        $collection = (string) $request->query('collection', '');

        if (!preg_match('/^\d+$/', $collection)) {
            return response()->json(['error' => 'Choose a collection first.'], 422);
        }

        $validated = ['collection' => $collection];

        try {
            $shopify = $this->shopifyForActiveStore();
            $all     = $shopify->skusInCollection($validated['collection']);
            $stats   = $shopify->lastCollectionStats;
        } catch (\Throwable $e) {
            Log::warning('PhotoEditor: could not read a collection: ' . $e->getMessage());

            return response()->json(['error' => 'Could not read that collection from Shopify.'], 502);
        }

        $done = [];

        if (!$request->boolean('include_done') && $all !== []) {
            $storeId = Store::getActive()?->id;

            foreach (array_chunk($all, 500) as $chunk) {
                $rows = PhotoEditItem::query()
                    ->where('status', 'pushed')
                    ->whereHas('session', fn ($q) => $storeId === null ? $q->whereNull('store_id') : $q->where('store_id', $storeId))
                    ->where(fn ($q) => $q->whereIn('sku_detected', $chunk)->orWhereIn('variant_sku', $chunk))
                    ->get(['sku_detected', 'variant_sku']);

                foreach ($rows as $r) {
                    $done[$r->sku_detected] = true;
                    $done[$r->variant_sku]  = true;
                }
            }
        }

        $todo = array_values(array_filter($all, fn ($sku) => !isset($done[$sku])));

        return response()->json([
            'skus'       => $todo,
            'total'      => count($all),
            'already'    => count($all) - count($todo),
            'remaining'  => 0,
            'products'   => $stats['products'] ?? count($all),
            'no_sku'     => $stats['no_sku'] ?? 0,
            'duplicates' => $stats['duplicates'] ?? 0,
        ]);
    }

    private function shopifyForActiveStore(): ShopifyService
    {
        return app()->makeWith(ShopifyService::class, ['store' => Store::getActive()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            // A photographer's upload stands in for the folder link.
            'photo_upload_id'  => ['nullable', 'integer', 'exists:photo_uploads,id'],
            'photo_upload_folder' => ['nullable', 'string', 'max:500'],
            'onedrive_link'    => ['required_without:photo_upload_id', 'nullable', 'string', 'max:2048'],
            'name'             => ['nullable', 'string', 'max:120'],
            'matching_mode'    => ['required', 'in:sku_barcode,style_code'],

            'input_rotation'   => ['nullable', Rule::in(array_keys(ImageProcessingService::INPUT_ROTATIONS))],
            'rotate_wide_only' => ['nullable', 'boolean'],

            // Shape-checked here and field-checked in editsFromRequest, which
            // is the same path the configure screen's settings take.
            'edits'            => ['nullable', 'array'],
        ], [
            'onedrive_link.required' => 'Paste the OneDrive or SharePoint folder link.',
        ]);

        $rotation = (string) ($validated['input_rotation'] ?? '');

        /*
         * Absent rather than empty is the case that matters: a request that
         * posts no settings at all keeps every default, where merging an empty
         * array over them would read each unticked box as a deliberate "no"
         * and switch the cutout itself off.
         */
        $edits = PhotoroomService::defaultEdits();

        if (!empty($validated['edits'])) {
            $edits = $this->editsFromRequest($validated['edits'], $edits);
        }

        // Orientation is the one edit that belongs to the shoot rather than
        // the product: a camera that wrote every frame sideways wrote them all
        // sideways, whatever was in front of it. Applied after the merge, since
        // it is asked for outside that block of settings.
        $edits['input_rotation'] = $rotation ?: null;

        // "Only the ones that came out wide" is a quarter-turn idea. A 180°
        // flip leaves a photo the same shape it started, so the limit would
        // silently match everything or nothing.
        $edits['rotate_wide_only'] = in_array($rotation, ['right', 'left'], true)
            && !empty($validated['rotate_wide_only']);

        $upload = filled($validated['photo_upload_id'] ?? null)
            ? PhotoUpload::find($validated['photo_upload_id'])
            : null;

        $folder = $upload && filled($validated['photo_upload_folder'] ?? null)
            ? (string) $validated['photo_upload_folder']
            : null;

        if ($folder !== null && !in_array($folder, $upload->folderKeys(), true)) {
            return back()->withInput()->withErrors([
                'photo_upload_id' => "That shoot has no folder called “{$folder}”.",
            ]);
        }

        if ($upload && $upload->editableCount($folder) === 0) {
            return back()->withInput()->withErrors([
                'photo_upload_id' => ($folder !== null ? 'That folder has' : 'That shoot has')
                    . ' no photos the editor can open yet (JPG, PNG, WebP or TIFF in the bucket).',
            ]);
        }

        $session = PhotoEditSession::create([
            'user_id'       => auth()->id(),
            'store_id'      => Store::getActive()?->id,
            'name'          => ($validated['name'] ?? null)
                ?: ($upload
                    ? implode(' · ', array_filter([$upload->brand, $upload->folder_name, $upload->shoot_date->format('d M Y')]))
                        . ($folder !== null ? " · {$folder}" : '')
                    : 'Edit ' . now()->format('Y-m-d H:i')),
            'onedrive_link'   => $upload ? '' : $validated['onedrive_link'],
            'source'          => $upload ? 'photoshoot' : 'onedrive',
            'photo_upload_id' => $upload?->id,
            'photo_upload_folder' => $folder,
            'matching_mode' => $validated['matching_mode'],

            // Followed by every SKU group unless one is set to differ.
            'edits'         => $edits,

            'status'      => 'processing',
            'scan_status' => 'pending',
        ]);

        /*
         * On its own queue, ahead of the editing.
         *
         * Reading a folder is seconds of work: list the files, write the rows.
         * Editing one photo is a Photoroom round-trip, and a run is hundreds of
         * them. Sharing one FIFO queue meant the cheap job waited behind the
         * expensive ones — so while one person's run was going, a second person
         * clicking Fetch photos got a page that stayed empty until the first
         * run finished. Nothing had failed; their scan was simply hundreds of
         * places down the line.
         *
         * The photo editor has its own queue and worker now (see Queues), so a
         * scan no longer waits on anyone's uploads or AI content, and edits are
         * released at Photoroom's pace, so it isn't far behind other runs either.
         */
        ($upload ? ScanPhotoUploadJob::dispatch($session->id) : ScanPhotoEditFolderJob::dispatch($session->id))
            ->onQueue(config('services.photo_editor.scan_queue', Queues::PHOTOS));

        return redirect()->route('photo-editor.configure', $session)
            ->with('info', 'Reading the folder. Your settings are carried over — nothing is sent to Photoroom until you start the run.');
    }

    /**
     * Progress + results, polled by the review page while editing runs.
     */
    /**
     * The screen between finding the photos and spending anything on them.
     *
     * The run's settings arrive here already answered on the first screen and
     * are shown back for a last look. What this screen adds is what could not
     * be asked before the folder was read: the SKUs that want something other
     * than the run's answer — a watch face wants no padding where a dress
     * wants plenty — the on-model images, and the credit total.
     */
    public function configure(PhotoEditSession $session)
    {
        $this->authorizeSession($session);

        $groups = PhotoEditGroup::where('photo_edit_session_id', $session->id)
            ->orderBy('sku')
            ->get();

        $photos = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->where('kind', 'cutout')
            ->inDisplayOrder()
            ->get(['id', 'sku_detected', 'filename', 'original_size_kb', 'position'])
            ->groupBy('sku_detected');

        // Shopify pictures already framed to the category, left out of the run.
        $onBaseline = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->where('status', 'skipped')
            ->where('error_message', 'like', 'Already on the %')
            ->count();

        return view('photo-editor.configure', [
            'session'       => $session,
            'groups'        => $groups,
            'photos'        => $photos,
            'onBaseline'    => $onBaseline,
            'beautifyModes' => array_intersect_key(
                PhotoroomService::BEAUTIFY_MODES,
                array_flip(['', 'ai.auto']),
            ),
            'maxLifestyle'  => PhotoEditGroup::MAX_LIFESTYLE,
        ]);
    }

    /**
     * One SKU's "settings differ" panel, fetched when it is opened.
     *
     * Rendered inline for every SKU it came to ~190 KB each, so a whole
     * collection (hundreds of SKUs) built a page of ~90 MB and ran PHP out of
     * memory. Almost nobody opens more than a few, so they are loaded on demand.
     */
    public function groupSettings(PhotoEditSession $session, PhotoEditGroup $group)
    {
        $this->authorizeSession($session);

        abort_unless($group->photo_edit_session_id === $session->id, 404);

        return view('photo-editor.partials.group-settings', [
            'prefix'        => "groups[{$group->id}][edits]",
            'uid'           => $group->id,
            'edits'         => $group->edits ?: ($session->edits ?? []),
            'beautifyModes' => array_intersect_key(
                PhotoroomService::BEAUTIFY_MODES,
                array_flip(['', 'ai.auto']),
            ),
        ]);
    }

    /**
     * Save what each SKU should get, then start the run.
     *
     * Saving and starting are one action on purpose. A half-configured run that
     * sits waiting is a run somebody comes back to a week later having
     * forgotten what they decided, and the photos it points at may not be in
     * OneDrive any more.
     */
    public function start(Request $request, PhotoEditSession $session)
    {
        $this->authorizeSession($session);

        if ($session->status !== 'configuring') {
            return back()->with('error', 'This run has already been started.');
        }

        $validated = $request->validate([
            'edits'                    => ['nullable', 'array'],
            'groups'                   => ['required', 'array'],
            'groups.*.lifestyle_count' => ['nullable', 'integer', 'min:0', 'max:' . PhotoEditGroup::MAX_LIFESTYLE],
            'groups.*.lifestyle_source_item_id' => ['nullable', 'integer'],
            'groups.*.angles'          => ['nullable', 'array'],
            'groups.*.angles.*'        => [Rule::in(array_keys(PhotoEditGroup::ANGLES))],
            'groups.*.angle_source_item_id' => ['nullable', 'integer'],
            'groups.*.differs'         => ['nullable', 'boolean'],
            'groups.*.edits'           => ['nullable', 'array'],
            'groups.*.order'           => ['nullable', 'array'],
            'groups.*.order.*'         => ['integer'],
            'groups.*.as_is'           => ['nullable', 'array'],
            'groups.*.as_is.*'         => ['integer'],
            'groups.*.back_view'       => ['nullable', 'array'],
            'groups.*.back_view.*'     => ['integer'],
            'groups.*.pendant_closeup' => ['nullable', 'boolean'],
            'groups.*.case_height_cm'  => ['nullable', 'integer', 'min:10', 'max:120'],

            /*
             * Checked against the real list rather than accepted as a string.
             * An unknown key is silently dropped by applyFramingPreset, which
             * would leave the SKU framed to the run's category while the
             * screen showed another — the one failure here that nothing
             * downstream looks wrong for.
             */
            'groups.*.framing_preset'  => ['nullable', 'string', Rule::in(array_keys(PhotoroomService::framingPresetsFlat()))],
            'groups.*.keep_bg'         => ['nullable', 'array'],
            'groups.*.keep_bg.*'       => ['integer'],
            'groups.*.no_handle'       => ['nullable', 'array'],
            'groups.*.no_handle.*'     => ['integer'],

            /*
             * Posted as item id => direction, because a turn is not a flag:
             * the other per-photo settings are lists of the ids that have
             * them, and there is no list that can say which way round.
             *
             * The direction is checked against the four that exist rather
             * than stored as typed. rotate() answers anything it does not
             * recognise with no turn at all, so an unknown value here would
             * be a photo that looks turned on the screen and arrives at
             * Photoroom lying on its side.
             */
            'groups.*.rotation'        => ['nullable', 'array'],
            'groups.*.rotation.*'      => ['nullable', 'string', Rule::in(array_keys(ImageProcessingService::INPUT_ROTATIONS))],
        ]);

        // The run's own settings, which every group follows unless it opted out.
        if (!empty($validated['edits'])) {
            $session->edits = $this->editsFromRequest($validated['edits'], $session->edits ?? []);
            $session->save();
        }

        $groups = PhotoEditGroup::where('photo_edit_session_id', $session->id)->get()->keyBy('id');

        /*
         * Driven by the groups that exist, not by what the form posted.
         * validated() drops an entry whose every sub-key is absent, so a SKU
         * left entirely alone — the common case, now that following the run is
         * the default — never appeared here and kept whatever it had before.
         */
        foreach ($groups as $groupId => $group) {
            $input = (array) $request->input("groups.{$groupId}", []);

            $group->fill([
                'lifestyle_count' => (int) ($input['lifestyle_count'] ?? 0),
                'lifestyle_source_item_id' => $input['lifestyle_source_item_id'] ?? null,
                'angles'                   => array_values((array) ($input['angles'] ?? [])) ?: null,
                'angle_source_item_id'     => $input['angle_source_item_id'] ?? null,
            ]);

            /*
             * Null means "follows the run". Storing a copy instead would pin
             * the group to today's settings, so changing the run later would
             * quietly leave every SKU behind on the old ones.
             */
            $group->edits = !empty($input['differs'])
                ? $this->editsFromRequest($input['edits'] ?? [], $group->edits ?: ($session->edits ?? []))
                : null;

            $this->saveOrder($session, (array) ($input['order'] ?? []));
            $this->saveUntouched($session, $group->sku, (array) ($input['as_is'] ?? []));
            $this->saveBackViews($session, $group->sku, (array) ($input['back_view'] ?? []));
            $this->saveKeptBackgrounds($session, $group->sku, (array) ($input['keep_bg'] ?? []), (array) ($input['as_is'] ?? []));
            $this->saveRemovedHandles($session, $group->sku, (array) ($input['no_handle'] ?? []));
            $this->saveRotations($session, $group->sku, (array) ($input['rotation'] ?? []));
            $group->update([
                'pendant_closeup' => (bool) ($input['pendant_closeup'] ?? false),

                // Saved whether or not this SKU's settings differ from the
                // run's: a luggage run is one set of settings over three
                // sizes, so tying the size to the settings would lose it on
                // every SKU that follows the run — which is most of them.
                'case_height_cm'  => filled($input['case_height_cm'] ?? null)
                    ? max(10, min(120, (int) $input['case_height_cm']))
                    : null,

                // Saved outside the differs gate for the same reason, and a
                // more common one: a folder holds several categories at once,
                // so the category is picked SKU by SKU while everything else
                // still follows the run. Null means "the run's category".
                'framing_preset'  => filled($input['framing_preset'] ?? null)
                    ? (string) $input['framing_preset']
                    : null,
            ]);

            // A count without a photo to build from would queue work that can
            // only fail, so it is refused here rather than at the API.
            if (!$group->lifestyleSourceIsValid()) {
                return back()
                    ->withInput()
                    ->with('error', "Pick which photo the model should wear for {$group->sku}, or set its lifestyle count back to 0.");
            }

            $group->save();
        }


        /*
         * The one place a run can cost money, and so the one place to stop a
         * folder pasted a level too high.
         *
         * This used to live in the scan, which refused to read a large folder
         * at all — a guard that fired before anybody had asked to spend
         * anything, and left them unable to see what was in there. Reading is
         * free; starting is not. Here the photographs are already on the
         * screen with a credit count beside them, so the number below is a
         * backstop against a slip rather than a limit on ordinary work, and is
         * set high enough that a real batch never meets it.
         *
         * Counted on what will actually be billed, and counted after the
         * group settings have been written — a photo marked "as is" is filed
         * without reaching Photoroom and costs nothing, and those ticks are
         * saved in the loop above.
         */
        $cap = max(1, (int) config('services.photoroom.max_images', 1000));

        $billable = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->where('kind', 'cutout')
            ->where('status', 'pending')
            ->where('skip_edit', false)
            ->count();

        if ($billable > $cap) {
            return back()->with(
                'error',
                "This run would edit {$billable} photographs, and the limit is {$cap}. "
                . 'Photoroom charges for every one, so nothing has been sent. Deselect some, '
                . 'or raise PHOTOROOM_MAX_IMAGES if this is genuinely the batch you want.',
            );
        }

        $this->queueRun($session, $groups->keys()->all());

        return redirect()->route('photo-editor.show', $session)
            ->with('info', 'Editing has started. Nothing reaches Shopify until you pick the results.');
    }

    /**
     * A preview of an original, straight from OneDrive.
     *
     * The configure screen shows every photo before a credit is spent, and the
     * originals are ~9 MB each — Graph renders previews for free, so those are
     * served instead of pulling the full files.
     */
    public function onedriveThumb(PhotoEditSession $session, PhotoEditItem $item, OneDriveService $oneDrive)
    {
        $this->authorizeSession($session);

        abort_unless($item->photo_edit_session_id === $session->id, 404);

        /*
         * A picture already on Shopify is served from where it is.
         *
         * Its URL is public and unsigned, so the browser could fetch it
         * directly — but then the configure screen would have two ways of
         * naming a thumbnail and every template would have to know which kind
         * of row it was looking at. Redirecting keeps one route for both and
         * costs nothing: Shopify's CDN serves the bytes either way.
         */
        if (filled($item->source_url)) {
            return redirect()->away($item->source_url);
        }

        // A photographer's upload: a short-lived link to the original in the
        // photoshoot bucket, for the same reason Shopify rows redirect.
        if (filled($item->bucket_key)) {
            return redirect()->away(
                \Illuminate\Support\Facades\Storage::disk(\App\Models\PhotoUpload::DISK)
                    ->temporaryUrl($item->bucket_key, now()->addHour())
            );
        }

        /*
         * A Shopify row with no URL has no thumbnail to show.
         *
         * Without this it fell through to OneDrive, which has no ids on such a
         * row, and the browser drew a broken-image icon with the filename
         * beside it — which reads as "this picture failed to load" when the
         * truth is that Shopify never gave us one. A 404 lets the card say so.
         */
        if (blank($item->onedrive_drive_id) || blank($item->onedrive_item_id)) {
            abort(404);
        }

        if ($session->user_id && ($user = User::find($session->user_id))) {
            $oneDrive->setUser($user);
        }

        $bytes = $oneDrive->thumbnailBytes($item->onedrive_drive_id, $item->onedrive_item_id);

        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type'  => 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    // ──────────────────────────────────────────────────────────────────────

    /**
     * Queue the cutouts, then the on-model images each group asked for.
     *
     * Lifestyle rows are created here rather than at scan time because until
     * now nobody had said how many there should be.
     */
    private function queueRun(PhotoEditSession $session, array $groupIds): void
    {
        $session->update(['status' => 'processing']);

        /*
         * Nothing is sent to the queue directly. Every photo goes into its
         * owner's lane (PhotoLane), which keeps only a few of each person's
         * photos in the shared queue at once — so a colleague who starts a run
         * mid-way through this one takes turns with it instead of waiting for
         * all of it. The lane also picks the job: a photo marked "as is" is
         * copied without reaching Photoroom, and ends in the same state as an
         * edited one.
         *
         * Collected and handed over at the end, cutouts first, so a run's
         * main images are made before its extras.
         */
        $lane = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->where('kind', 'cutout')
            ->where('status', 'pending')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        /*
         * A second photograph of the pendant, for the SKUs that asked for one.
         *
         * Built from the same source shot as the main image rather than from
         * the finished edit, so the pendant reaches Photoroom's upscaler as a
         * small crop it can reconstruct — a close-up cut out of a finished
         * 2000px frame is a seven-fold enlargement of a fiftieth of the
         * picture, and looks it.
         */
        foreach (PhotoEditGroup::whereIn('id', $groupIds)->where('pendant_closeup', true)->get() as $group) {
            $source = PhotoEditItem::where('photo_edit_session_id', $session->id)
                ->where('sku_detected', $group->sku)
                ->where('kind', 'cutout')
                ->inDisplayOrder()
                ->first();

            if (!$source) {
                continue;
            }

            $item = PhotoEditItem::create([
                'photo_edit_session_id' => $session->id,
                'kind'                  => 'closeup',
                'source_item_id'        => $source->id,
                'filename'              => pathinfo($source->filename, PATHINFO_FILENAME) . '-pendant.jpg',
                'sku_detected'          => $group->sku,
                'status'                => 'pending',
                'selected'              => false,

                // The same original the main image came from.
                'onedrive_drive_id'     => $source->onedrive_drive_id,
                'onedrive_item_id'      => $source->onedrive_item_id,
                'onedrive_download_url' => $source->onedrive_download_url,
                'bucket_key'            => $source->bucket_key,
            ]);

            $lane[] = $item->id;
        }

        foreach (PhotoEditGroup::whereIn('id', $groupIds)->where('lifestyle_count', '>', 0)->get() as $group) {
            $source = PhotoEditItem::find($group->lifestyle_source_item_id);

            if (!$source) {
                continue;
            }

            for ($i = 0; $i < $group->lifestyle_count; $i++) {
                $item = PhotoEditItem::create([
                    'photo_edit_session_id' => $session->id,
                    'kind'                  => 'lifestyle',
                    'source_item_id'        => $source->id,
                    'filename'              => pathinfo($source->filename, PATHINFO_FILENAME) . '-lifestyle-' . ($i + 1) . '.jpg',
                    'sku_detected'          => $group->sku,
                    'status'                => 'pending',
                    'selected'              => false, // generated, so opted into rather than out of
                    'lane_variant'          => (string) $i,
                ]);

                $lane[] = $item->id;
            }
        }

        /*
         * Views of the product nobody photographed.
         *
         * Photoroom's Edit With AI takes a prompt naming a view, and their own
         * documentation says it "generates new images rather than rotating
         * existing ones" — so what comes back is the model's idea of that
         * side. A sole pattern, a heel counter, a logo on a back panel: none
         * of those are derivable from the view that was shot.
         *
         * Two credits each, because the generated picture then needs cutting
         * out like any other. Unselected on arrival, the same as an on-model
         * shot: a drawing of a product is opted into, never out of.
         */
        foreach (PhotoEditGroup::whereIn('id', $groupIds)->whereNotNull('angles')->get() as $group) {
            if (!$group->angles) {
                continue;
            }

            /*
             * The SKU's first photo when nobody picked one.
             *
             * The source is chosen by clicking a thumbnail, which is obvious
             * with four photos and invisible with one — there is nothing to
             * choose between, so nobody clicks, and the first version of this
             * skipped the whole SKU without a word. Ticking an angle is the
             * instruction; which photo it is drawn from is a refinement, and a
             * refinement nobody made should not silently cancel the
             * instruction.
             */
            $source = PhotoEditItem::find($group->angle_source_item_id)
                ?? PhotoEditItem::where('photo_edit_session_id', $session->id)
                    ->where('sku_detected', $group->sku)
                    ->where('kind', 'cutout')
                    ->inDisplayOrder()
                    ->first();

            if (!$source) {
                continue;
            }

            foreach ($group->angles as $angle) {
                if (!isset(PhotoEditGroup::ANGLES[$angle])) {
                    continue;
                }

                $item = PhotoEditItem::create([
                    'photo_edit_session_id' => $session->id,
                    'kind'                  => 'angle',
                    'source_item_id'        => $source->id,
                    'filename'              => pathinfo($source->filename, PATHINFO_FILENAME) . "-{$angle}.jpg",
                    'sku_detected'          => $group->sku,
                    'status'                => 'pending',
                    'selected'              => false,
                    'lane_variant'          => $angle,
                ]);

                $lane[] = $item->id;
            }
        }

        PhotoLane::enqueue($lane);

        $session->update([
            'total_files' => PhotoEditItem::where('photo_edit_session_id', $session->id)->count(),
        ]);
    }

    /**
     * Merge a group's submitted settings over the ones it already had.
     *
     * Both forms that post these — the first screen and the configure screen —
     * send only the fields they show. Anything they do not show, such as an
     * option trimmed from the UI but still stored on older runs, is kept
     * rather than silently reset to a default nobody chose.
     */
    private function editsFromRequest(array $input, array $existing): array
    {
        $booleans = ['remove_background', 'upscale', 'expand', 'ironing', 'remove_price_tag', 'rotate_wide_only',
            'snap_cropped_sides', 'accept_recut_redraw'];

        foreach ($booleans as $key) {
            $input[$key] = !empty($input[$key]);
        }

        /*
         * Which ironing, and nothing else accepted.
         *
         * A free-text value here would reach the job and be compared against
         * 'guided', so anything unrecognised silently means Photoroom's own
         * ironing. Narrowing it to the two that exist makes that explicit
         * rather than accidental.
         */
        if (array_key_exists('ironing_mode', $input)) {
            $input['ironing_mode'] = $input['ironing_mode'] === 'guided' ? 'guided' : '';
        }

        // Which service edits the photos. Only the two that exist; anything
        // else would reach the job and silently mean Photoroom.
        if (array_key_exists('engine', $input)) {
            $input['engine'] = \App\Services\OpenAiImageService::engineFor($input);
        }

        foreach (['width', 'height', 'max_width', 'max_height', 'lifestyle_count'] as $key) {
            if (array_key_exists($key, $input)) {
                $input[$key] = filled($input[$key]) ? (int) $input[$key] : null;
            }
        }

        /*
         * The case's real height in centimetres, typed per SKU because nothing
         * in a photograph says how big a suitcase is — a cabin case and a large
         * one are both shot to fill their own frame, so the pixels are the same
         * and the product is not.
         *
         * Measured off a reference set of four: a case fills a percentage of
         * the canvas equal to its height in centimetres. 43 cm fills 43.0%,
         * 55 fills 55.0%, 65 fills 65.0%, 80 fills 80.0%. So the number typed
         * here is the whole rule, and body_fill below is arithmetic on it.
         *
         * Capped at 120 because that is past any case sold, and a typo of 550
         * for 55 would otherwise ask for a product five times the canvas.
         */
        if (array_key_exists('case_height_cm', $input)) {
            $input['case_height_cm'] = filled($input['case_height_cm'])
                ? max(10, min(120, (int) round((float) $input['case_height_cm'])))
                : null;
        }

        foreach (['padding', 'trim_top', 'trim_bottom'] as $key) {
            if (array_key_exists($key, $input)) {
                $input[$key] = filled($input[$key]) ? (float) $input[$key] : null;
            }
        }

        /*
         * Per-edge spacing is typed in pixels and stored with its unit, so
         * nothing downstream has to infer what a bare number meant. The overall
         * slider stays a fraction — it is a proportion of whatever canvas the
         * group ends up with, which is a different question from "40 pixels".
         */
        foreach (['padding_top', 'padding_bottom', 'padding_left', 'padding_right'] as $key) {
            if (array_key_exists($key, $input)) {
                $input[$key] = filled($input[$key])
                    ? ((int) round(max(0, min(2000, (float) $input[$key])))) . 'px'
                    : null;
            }
        }

        $merged = array_merge($existing, $input);

        /*
         * The category framing is expanded here rather than taken from the
         * form. The screen fills those boxes in as a preview and then locks
         * them, so what a browser posts back for them is incomplete by design
         * — and a request that never ran the JS at all would otherwise store a
         * category name beside framing that does not match it.
         */
        return PhotoroomService::applyFramingPreset(
            $merged,
            array_key_exists('framing_preset', $input)
                ? $input['framing_preset']
                : ($existing['framing_preset'] ?? null),
        );
    }

    /**
     * Store the order the thumbnails were dragged into.
     *
     * Positions start at 1 so that 0 keeps meaning "never ordered", which is
     * what lets an older run fall back to filename order untouched.
     *
     * Scoped to the session on purpose: the ids arrive from a form and a
     * doctored one would otherwise renumber photos in somebody else's run.
     */
    private function saveOrder(PhotoEditSession $session, array $itemIds): void
    {
        if (!$itemIds) {
            return;
        }

        foreach (array_values($itemIds) as $index => $itemId) {
            PhotoEditItem::where('photo_edit_session_id', $session->id)
                ->whereKey($itemId)
                ->update(['position' => $index + 1]);
        }
    }

    /**
     * Mark which of a SKU's photos go to Shopify untouched.
     *
     * Written for the whole SKU rather than only the ticked ones, so unticking
     * a photo puts it back in the edit queue — a list of additions alone could
     * never take one out again.
     *
     * Scoped to the session and the SKU for the same reason saveOrder is: the
     * ids come from a form, and a doctored one must not be able to reach into
     * another run and quietly stop its photos being edited.
     */
    /**
     * Which of a SKU's photos show the back of the garment.
     *
     * Ghost Mannequin turns back views into fronts, and the prompt can hold it
     * only if something says which way round the photo is. The scan sets this
     * from the filename where the shoot names it; this is the other half, for
     * the shoots that don't.
     *
     * Written for the whole SKU rather than only the ticked ones, so unticking
     * a photo takes the flag off again — the same reason saveUntouched is
     * written that way. A list of additions alone can only ever add.
     *
     * It deliberately overwrites what the filename found. The filename is a
     * good guess and the person looking at the photograph is better, so the
     * box starts ticked where the name said "back" and whatever they leave it
     * at is what runs.
     */
    private function saveBackViews(PhotoEditSession $session, string $sku, array $itemIds): void
    {
        $scope = fn () => PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->where('sku_detected', $sku)
            ->where('kind', 'cutout');

        $scope()->update(['back_view' => false]);

        if ($itemIds) {
            $scope()->whereIn('id', $itemIds)->update(['back_view' => true]);
        }
    }

    /**
     * Record which way round each of a SKU's photos should be turned.
     *
     * Cleared for the whole SKU first, like the flags above, so turning a
     * photo back to "as it came" takes effect — a map of the turned ones
     * alone could add a turn but never remove one.
     *
     * Null is what clearing writes, and it means "nobody touched this photo":
     * those keep following the run's own rotation setting. A photo with a
     * direction here has been looked at, and overrides the run.
     */
    private function saveRotations(PhotoEditSession $session, string $sku, array $rotations): void
    {
        $scope = fn () => PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->where('sku_detected', $sku)
            ->where('kind', 'cutout');

        $scope()->update(['rotation' => null]);

        foreach ($rotations as $itemId => $direction) {
            /*
             * blank(), not a comparison against ''. The empty option arrives
             * here as null, because ConvertEmptyStringsToNull has already
             * been over the request — and a cast of that to a string is ''
             * written into the column, which reads as a direction rotate()
             * does not know rather than as "follows the run".
             */
            if (blank($direction) || !array_key_exists((string) $direction, ImageProcessingService::INPUT_ROTATIONS)) {
                continue;
            }

            $scope()->where('id', (int) $itemId)->update(['rotation' => (string) $direction]);
        }
    }

    private function saveUntouched(PhotoEditSession $session, string $sku, array $itemIds): void
    {
        $scope = fn () => PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->where('sku_detected', $sku)
            ->where('kind', 'cutout');

        $scope()->update(['skip_edit' => false]);

        if ($itemIds) {
            $scope()->whereIn('id', $itemIds)->update(['skip_edit' => true]);
        }
    }

    /**
     * Mark which of a SKU's photos should lose their raised handle.
     *
     * Written for the whole SKU rather than only the ticked ones, so unticking
     * a photo puts the handle back — a list of additions alone could never take
     * one out again. Scoped to the session and the SKU for the reason
     * saveOrder is.
     */
    private function saveRemovedHandles(PhotoEditSession $session, string $sku, array $itemIds): void
    {
        $scope = fn () => PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->where('sku_detected', $sku)
            ->where('kind', 'cutout');

        $scope()->update(['remove_handle' => false]);

        if ($itemIds) {
            $scope()->whereIn('id', $itemIds)->update(['remove_handle' => true]);
        }
    }

    /**
     * Mark which of a SKU's photos keep the background they came with.
     *
     * These still go through Photoroom and still cost a credit — they are
     * asking for the canvas, padding and alignment their group is set to, with
     * only the erase switched off. That is the difference from an untouched
     * photo, which never reaches the API.
     *
     * A photo cannot be both. "Untouched" is the stronger statement — it means
     * the file is already right — so anything ticked as untouched is dropped
     * from this list rather than being sent to Photoroom by a contradiction
     * between two checkboxes.
     *
     * Written for the whole SKU, and scoped to the session, for the reasons
     * saveUntouched is.
     */
    private function saveKeptBackgrounds(PhotoEditSession $session, string $sku, array $itemIds, array $untouchedIds): void
    {
        $scope = fn () => PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->where('sku_detected', $sku)
            ->where('kind', 'cutout');

        $scope()->update(['keep_background' => false]);

        $itemIds = array_diff($itemIds, $untouchedIds);

        if ($itemIds) {
            $scope()->whereIn('id', $itemIds)->update(['keep_background' => true]);
        }
    }

    public function status(Request $request, PhotoEditSession $session): JsonResponse
    {
        $this->authorizeSession($session);

        $counts = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->selectRaw("
                COUNT(*) as total,
                SUM(CASE WHEN status = 'edited'  THEN 1 ELSE 0 END) as edited,
                SUM(CASE WHEN status = 'pushed'  THEN 1 ELSE 0 END) as pushed,
                SUM(CASE WHEN status = 'failed'  THEN 1 ELSE 0 END) as failed,
                SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) as skipped,
                SUM(CASE WHEN status = 'skipped' AND error_message LIKE 'Already on the%' THEN 1 ELSE 0 END) as baseline,
                SUM(CASE WHEN status IN ('editing', 'pushing') THEN 1 ELSE 0 END) as working,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending
            ")
            ->first();

        $total = max($session->total_files, (int) ($counts->total ?? 0));
        $done  = (int) ($counts->edited ?? 0) + (int) ($counts->pushed ?? 0)
               + (int) ($counts->failed ?? 0) + (int) ($counts->skipped ?? 0);

        /*
         * Every photograph in the run, on one page.
         *
         * This used to come back sixty at a time. Reviewing is the one part of
         * this job that cannot be hurried — somebody is looking at each
         * picture and deciding — and paging broke it in two ways: a selection
         * made on page one was invisible from page two, and "which of these
         * went wrong" is a question about the whole batch rather than about
         * sixty of it.
         *
         * The cost is a long page. Thumbnails are a few tens of kilobytes and
         * load lazily, so a three-hundred-image run is a long scroll rather
         * than a slow one.
         */
        $all = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->orderBy('sku_detected')
            ->inDisplayOrder()
            ->get();

        $items = $all->map(fn (PhotoEditItem $i) => [
            'id'                    => $i->id,
            'filename'              => $i->filename,
            'sku'                   => $i->sku_detected,
            'status'                => $i->status,
            'status_label'          => $i->statusLabel(),
            'status_color'          => $i->statusColor(),
            'apparel_mode_applied'  => $i->apparel_mode_applied,
            'edit_engine'           => $i->edit_engine,

            // Photoroom's own confidence in the cutout, so the reviewer's
            // attention lands on the ones it was unsure about rather than
            // being spread evenly across a batch that is mostly fine.
            'uncertainty_score'     => $i->uncertainty_score,
            'looks_uncertain'       => $i->looksUncertain(),
            'selected'              => (bool) $i->selected,
            'pushable'              => $i->isPushable(),
            'edited_kb'             => $i->edited_size_kb,
            'original_kb'           => $i->original_size_kb,
            'credits'               => (int) ($i->photoroom_requests ?? 0),
            'product_title'         => $i->product_title,
            'error'                 => $i->error_message,
            // Already on the category baseline: show the live Shopify picture
            // it was judged on, since there is no edit to show.
            'on_baseline'           => $i->isOnBaseline(),
            'shopify_url'           => $i->isOnBaseline() && $i->source_url
                ? $i->source_url . (str_contains($i->source_url, '?') ? '&' : '?') . 'width=600'
                : null,
            'before_url'            => $i->original_thumb_path ? route('photo-editor.preview', [$session, $i, 'before']) : null,
            'after_url'             => $i->edited_thumb_path   ? route('photo-editor.preview', [$session, $i, 'after'])  : null,
            'full_url'              => $i->edited_path         ? route('photo-editor.preview', [$session, $i, 'full'])   : null,
        ]);

        return response()->json([
            'session' => [
                'id'          => $session->id,
                'status'      => $session->status,
                'scan_status' => $session->scan_status,
                'is_finished' => $session->isFinished(),
                'progress'    => $total > 0 ? (int) min(100, round($done / $total * 100)) : 0,
                'total'       => $total,
                'edited'      => (int) ($counts->edited ?? 0),
                'pushed'      => (int) ($counts->pushed ?? 0),
                'failed'      => (int) ($counts->failed ?? 0),
                'skipped'     => (int) ($counts->skipped ?? 0) - (int) ($counts->baseline ?? 0),
                'baseline'    => (int) ($counts->baseline ?? 0),
                'working'     => (int) ($counts->working ?? 0),
                'pending'     => (int) ($counts->pending ?? 0),
                'error'       => $session->error_message,
            ],
            'items'      => $items,
            'pagination' => [
                /*
                 * Kept, and always one page. The grid reads these to decide
                 * whether to show its pager, and reporting a single page is
                 * what tells it there is nothing to show — simpler than
                 * teaching every caller that the shape changed.
                 */
                'current_page' => 1,
                'last_page'    => 1,
                'total'        => $all->count(),
            ],
        ]);
    }

    /**
     * Serve one stored image. These never become public URLs — the files sit
     * outside the web root and every read passes the same ownership check as
     * the session itself.
     */
    public function preview(PhotoEditSession $session, PhotoEditItem $item, string $variant): BinaryFileResponse
    {
        $this->authorizeSession($session);

        abort_unless($item->photo_edit_session_id === $session->id, 404);

        $relative = match ($variant) {
            'before' => $item->original_thumb_path,
            'after'  => $item->edited_thumb_path,
            'full'   => $item->edited_path,
            default  => null,
        };

        abort_unless($relative, 404);

        $path = storage_path('app/' . $relative);

        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * View a one-off diagnostic file dropped next to a session's own storage,
     * in the browser, for whoever cannot reach the server's filesystem any
     * other way.
     *
     * This exists because looking at what Ghost Mannequin actually drew — as
     * opposed to what the app decided to do with it — sometimes has to happen
     * outside the normal edit/push flow: a tinker script fetches a redraw,
     * drops it here, and this is how it gets looked at. Gated the same as
     * every other file this controller serves — a session's own storage
     * directory, a session the caller is authorised for, nothing else.
     */
    public function debugFile(PhotoEditSession $session, string $filename): BinaryFileResponse
    {
        $this->authorizeSession($session);

        abort_if(str_contains($filename, '/') || str_contains($filename, '..'), 404);

        $path = storage_path('app/' . $session->storageDir() . '/debug/' . $filename);

        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Cache-Control' => 'private, max-age=60',
        ]);
    }

    /**
     * Send the chosen edits to Shopify.
     *
     * The selection is stored as it is acted on, so reopening the page shows
     * what was actually chosen rather than resetting to "everything".
     */
    /**
     * The edited file, to keep.
     *
     * The same bytes the push sends — PushEditedPhotoJob reads this very path
     * and uploads it — so a photo saved here and uploaded to Shopify by hand is
     * the photo the pipeline would have put there. That matters for the items
     * this app cannot push itself: a SKU with no product behind it yet is not a
     * failed edit, it is a finished picture with nowhere to go, and it should
     * not have to be re-run once the product exists.
     *
     * Named for the SKU rather than the source filename, because the file is
     * about to be uploaded by somebody reading a product page, not by somebody
     * looking at a OneDrive folder.
     */
    public function download(PhotoEditSession $session, PhotoEditItem $item): BinaryFileResponse
    {
        $this->authorizeSession($session);

        abort_unless($item->photo_edit_session_id === $session->id, 404);
        abort_unless($item->edited_path, 404);

        $path = storage_path('app/' . $item->edited_path);

        abort_unless(is_file($path), 404);

        $extension = pathinfo($item->edited_path, PATHINFO_EXTENSION) ?: 'jpg';
        $name      = ($item->sku_detected ?: pathinfo($item->filename, PATHINFO_FILENAME) ?: 'edited') . '.' . $extension;

        return response()->download($path, $name);
    }

    /**
     * Every selected edit in one zip.
     *
     * Same files the single download serves, and the same ones the push sends.
     * A run where nothing matched is the case this is for: ninety finished
     * pictures, already paid for, that Shopify will not take yet because the
     * products do not exist — saving them one at a time is ninety clicks to
     * avoid re-running the whole session later.
     *
     * Written to a temp file rather than held in memory: ninety edits at half a
     * megabyte is a zip nobody wants to assemble in RAM on a shared host, and
     * the file is handed to the response to delete once it has been sent.
     *
     * Names inside the zip are SKU-based, and a repeated SKU is numbered rather
     * than overwritten — a product with three photos would otherwise arrive as
     * one.
     */
    /**
     * Two picked pieces, laid out as one two-piece set image.
     *
     * The order the ids arrive in is the order they were ticked on the review
     * screen, and it is the only thing that says which garment goes on top —
     * nothing in the files themselves does. So they are used as sent rather
     * than sorted into display order, which is the one place in this
     * controller where the request's own order carries meaning.
     *
     * Answered as a download rather than kept as a new item. A set is a
     * composed asset with no SKU of its own and no OneDrive source, and giving
     * it a row in the session would hand the push path an item that looks
     * editable and is not.
     */
    public function combo(
        Request $request,
        PhotoEditSession $session,
        SetLayoutService $layout,
    ): RedirectResponse {
        $this->authorizeSession($session);

        $data = $request->validate([
            'item_ids'   => ['required', 'array', 'size:2'],
            'item_ids.*' => ['integer'],
        ]);

        $items = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->whereIn('id', $data['item_ids'])
            ->whereNotNull('edited_path')
            ->get()
            ->keyBy('id');

        // Looked up by the ids in the order they were sent, so the first tick
        // is the top piece.
        $ordered = array_map(fn ($id) => $items->get($id), $data['item_ids']);

        abort_if(in_array(null, $ordered, true), 404, 'Both pieces need an edited file before they can be set together.');

        $bytes = [];

        foreach ($ordered as $item) {
            $absolute = storage_path('app/' . $item->edited_path);

            abort_unless(is_file($absolute), 404, "The edited file for {$item->filename} is no longer on disk.");

            $bytes[] = (string) file_get_contents($absolute);
        }

        try {
            $result = $layout->compose($bytes[0], $bytes[1]);
        } catch (\Throwable $e) {
            return back()->with('info', 'Could not make the set: ' . $e->getMessage());
        }

        /*
         * ── Kept as an item, not handed back as a download ─────────────────
         *
         * A download was the first design and it was the wrong half of the job:
         * the set is a product image, and a product image that cannot reach
         * Shopify is not finished. So it is created the way every other derived
         * image here is created — kind 'set', pointing at the piece it was
         * built from — and then the existing push and download both work on it
         * with no special case.
         *
         * Its SKU is inherited from the pieces, which is possible because the
         * pieces of a set are already filed under the set's own SKU: a folder
         * named MSN124COM00282 holds the photographs of a two-piece jogging
         * suit. When the two disagree there is nothing to inherit and no way to
         * guess which product the set belongs to, so it says so.
         */
        $skus = collect($ordered)->pluck('sku_detected')->filter()->unique();

        if ($skus->count() !== 1) {
            return back()->with('info', $skus->isEmpty()
                ? 'Neither piece has a SKU, so there is no product to file the set under.'
                : 'Those two pieces are filed under different SKUs (' . $skus->implode(', ')
                    . '), so it is not clear which product the set belongs to. Pick two pieces from '
                    . 'the same SKU folder.');
        }

        $sku = $skus->first();

        $item = PhotoEditItem::create([
            'photo_edit_session_id' => $session->id,
            'kind'                  => 'set',
            'source_item_id'        => $ordered[0]->id,
            'filename'              => $sku . '-set.png',
            'sku_detected'          => $sku,
            'status'                => 'edited',

            // Composed rather than shot, so it is opted into rather than out
            // of — the same call GenerateLifestyleImageJob's output makes.
            'selected'              => false,
        ]);

        $relative = $session->storageDir() . "/{$item->id}-after.png";
        $absolute = storage_path('app/' . $relative);

        if (!is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0775, true);
        }

        file_put_contents($absolute, $result['image']);

        $thumbRelative = $session->storageDir() . "/{$item->id}-after-thumb.png";
        file_put_contents(
            storage_path('app/' . $thumbRelative),
            app(ImageProcessingService::class)->thumbnail($result['image'], 420, true),
        );

        $item->update([
            'edited_path'       => $relative,
            'edited_thumb_path' => $thumbRelative,
            'edited_size_kb'    => (int) round(strlen($result['image']) / 1024),
        ]);

        $session->update([
            'total_files' => PhotoEditItem::where('photo_edit_session_id', $session->id)->count(),
        ]);

        return back()->with(
            'info',
            "Set image made for {$sku} — it is in the grid below, ready to push or download like any other.",
        );
    }

    public function downloadSelected(Request $request, PhotoEditSession $session): BinaryFileResponse
    {
        $this->authorizeSession($session);

        $data = $request->validate([
            'item_ids'   => ['required', 'array', 'min:1'],
            'item_ids.*' => ['integer'],
        ]);

        $items = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->whereIn('id', $data['item_ids'])
            ->whereNotNull('edited_path')
            ->inDisplayOrder()
            ->get();

        abort_if($items->isEmpty(), 404, 'None of those items have an edited file.');

        $zipPath = tempnam(sys_get_temp_dir(), 'photo-edit-') . '.zip';
        $zip     = new \ZipArchive();

        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Could not create the download.');
        }

        $used = [];

        foreach ($items as $item) {
            $absolute = storage_path('app/' . $item->edited_path);

            if (!is_file($absolute)) {
                continue; // Swept up by retention, or never written.
            }

            $extension = pathinfo($item->edited_path, PATHINFO_EXTENSION) ?: 'jpg';
            $base      = $item->sku_detected ?: pathinfo($item->filename, PATHINFO_FILENAME) ?: 'edited';

            $used[$base] = ($used[$base] ?? 0) + 1;
            $name        = $used[$base] > 1 ? "{$base}-{$used[$base]}.{$extension}" : "{$base}.{$extension}";

            $zip->addFile($absolute, $name);
        }

        $count = $zip->numFiles;
        $zip->close();

        if ($count === 0) {
            @unlink($zipPath);
            abort(404, 'Those edits are no longer on disk — re-run them before downloading.');
        }

        $stem = Str::slug($session->name ?: 'photo-edits') ?: 'photo-edits';

        return response()->download($zipPath, "{$stem}.zip")->deleteFileAfterSend(true);
    }

    public function push(Request $request, PhotoEditSession $session): JsonResponse
    {
        $this->authorizeSession($session);

        $validated = $request->validate([
            'item_ids'   => ['required', 'array', 'min:1'],
            'item_ids.*' => ['integer'],
        ]);

        $ids = $validated['item_ids'];

        PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->update(['selected' => false]);

        PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->whereIn('id', $ids)
            ->update(['selected' => true]);

        // Only items that actually edited cleanly and still have their file can
        // go — anything else in the list is silently dropped rather than
        // queuing a job that is certain to fail.
        $pushable = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->whereIn('id', $ids)
            ->whereIn('status', ['edited', 'pushed', 'skipped', 'failed'])
            ->whereNotNull('edited_path')
            ->pluck('id');

        /*
         * Marked in flight here rather than when each job starts, so that the
         * set of outstanding pushes is known from the moment they are queued.
         * The last job to finish is the one that puts the gallery in order, and
         * it can only recognise itself as last if the ones still waiting in the
         * queue are already distinguishable from the ones nobody asked for.
         */
        PhotoEditItem::whereIn('id', $pushable)->update(['status' => 'pushing']);

        foreach ($pushable as $id) {
            PushEditedPhotoJob::dispatch($id)->onQueue(Queues::PHOTOS);
        }

        return response()->json([
            'queued'  => $pushable->count(),
            'skipped' => count($ids) - $pushable->count(),
        ]);
    }

    /**
     * Send one photo back through Photoroom. Worth having on its own: the
     * generative steps (AI background, mannequin removal) are non-deterministic,
     * so a disliked result often comes out differently on a second attempt
     * without touching anything else in the session.
     */
    public function reedit(PhotoEditSession $session, PhotoEditItem $item): JsonResponse
    {
        $this->authorizeSession($session);

        abort_unless($item->photo_edit_session_id === $session->id, 404);

        if (in_array($item->status, ['editing', 'pushing'], true)) {
            return response()->json(['error' => 'This photo is still processing.'], 409);
        }

        /*
         * A composed set has no photograph behind it to re-edit — no OneDrive
         * source, because it was built from two items that do. Re-editing it
         * would queue a download of nothing. Deleting it and composing again
         * is the way to change one.
         */
        if ($item->kind === 'set') {
            return response()->json([
                'error' => 'A set image is composed from two other photos, so there is nothing to '
                    . 're-edit. Make a new set from the pieces instead.',
            ], 422);
        }

        // Reset away from a terminal status: EditPhotoItemJob refuses to
        // touch an item that already reads 'edited'/'pushed'/'skipped', on
        // the assumption that status means the work is done.
        //
        // Sent straight to the queue, not through PhotoLane: one photo someone
        // is waiting on, and always a full edit (even of an "as is" photo),
        // which the lane would turn back into a copy. dispatched_at makes it
        // count against their lane and keeps the lane from sending it again.
        $item->update([
            'status'        => 'pending',
            'error_message' => null,
            'dispatched_at' => now(),
        ]);

        EditPhotoItemJob::dispatch($item->id)->onQueue(Queues::PHOTOS);

        return response()->json(['status' => 'queued']);
    }

    public function destroy(PhotoEditSession $session): RedirectResponse
    {
        $this->authorizeSession($session);

        $name = $session->name;

        // Files first: losing the rows while the images stay behind would leave
        // bytes on disk that nothing knows how to find again.
        $session->deleteFiles();
        $session->items()->delete();
        $session->delete();

        return redirect()->route('photo-editor.history')
            ->with('success', "Session \"{$name}\" and its edited files were deleted.");
    }

    // ──────────────────────────────────────────────────────────────────────

    /** Super admins see every session; everyone else sees only their own. */
    /**
     * How many photographs were edited in each billing period.
     *
     * Billing period, not calendar month. The Photoroom allowance resets on
     * the day the plan was last changed — the 8th, after the October upgrade —
     * so a run on the 7th and a run on the 9th fall in different allowances
     * while sitting in the same calendar month. Grouping by month would put
     * them together and the figure would never reconcile with the dashboard.
     *
     * Counted on created_at rather than updated_at: an item is scanned and
     * edited inside the same run, minutes apart, and created_at never moves
     * afterwards. updated_at does, every time a photo is re-pushed, which
     * would quietly migrate old work into the current period.
     *
     * This counts photographs, not credits. A redraw that falls back to a
     * plain cutout spends two of the plan's images on one photograph here, so
     * these numbers run at or below what Photoroom charges. The card above
     * carries Photoroom's own figure for the period in progress; this is for
     * the shape of the months behind it.
     *
     * @return list<array{starts:\Illuminate\Support\Carbon, ends:\Illuminate\Support\Carbon, images:int}>
     */
    private function billingPeriods(int $limit = 12): array
    {
        $day = max(1, min(28, (int) config('services.photoroom.cycle_day', 8)));

        $daily = PhotoEditItem::whereIn('status', ['edited', 'pushed'])
            ->whereIn('photo_edit_session_id', $this->scope()->select('id'))
            ->selectRaw('DATE(created_at) AS d, COUNT(*) AS n')
            ->groupBy('d')
            ->pluck('n', 'd');

        $totals = [];

        foreach ($daily as $date => $count) {
            $on    = \Illuminate\Support\Carbon::parse($date);
            $start = $on->day >= $day
                ? $on->copy()->startOfDay()->setDay($day)
                : $on->copy()->subMonthNoOverflow()->startOfDay()->setDay($day);

            $key          = $start->toDateString();
            $totals[$key] = ($totals[$key] ?? 0) + (int) $count;
        }

        krsort($totals);

        return collect($totals)->take($limit)->map(fn ($images, $start) => [
            'starts' => $starts = \Illuminate\Support\Carbon::parse($start),
            'ends'   => $starts->copy()->addMonthNoOverflow()->subDay(),
            'images' => $images,
        ])->values()->all();
    }

    private function scope()
    {
        $user = auth()->user();

        return $user->is_super_admin
            ? PhotoEditSession::query()
            : PhotoEditSession::where('user_id', $user->id);
    }

    /**
     * Send this run's photos to a different storefront.
     *
     * The run holds its own store, decided when it was created, and the push
     * reads it from there — not from the picker in the header, which only says
     * what the next new run starts against. So a folder fetched while Bluesalon
     * was selected goes to Bluesalon however the header is set afterwards, and
     * the only way to change that was to fetch the whole folder again.
     *
     * Refused once anything has been sent. A Shopify image id belongs to the
     * store it was created in: re-pointing a run afterwards would leave this
     * side believing it can replace or reorder images it can no longer reach,
     * and the gallery it thinks it is fixing would be on the other store.
     * Nothing is un-pushed, so the honest answer is to start a new run.
     */
    public function changeStore(Request $request, PhotoEditSession $session): RedirectResponse
    {
        $this->authorizeSession($session);

        $validated = $request->validate([
            'store_id' => ['required', 'integer'],
        ]);

        $store = Store::accessibleBy(auth()->user())->whereKey($validated['store_id'])->first();

        if (!$store) {
            return back()->with('error', 'That store is not one you can push to.');
        }

        $alreadySent = PhotoEditItem::where('photo_edit_session_id', $session->id)
            ->where(function ($q) {
                $q->whereNotNull('shopify_image_id')->orWhere('status', 'pushed');
            })
            ->count();

        if ($alreadySent) {
            return back()->with(
                'error',
                "{$alreadySent} photo(s) are already on {$session->store?->name}. "
                . 'Those images belong to that store, so this run stays with it — start a new edit for another store.',
            );
        }

        $session->update(['store_id' => $store->id]);

        /*
         * The SKU match was made against the old store and is now meaningless:
         * the same code is a different product, or no product, on the new one.
         * Cleared rather than left to look convincing until the push lands
         * somewhere unexpected. The edited files are untouched — the expensive
         * part is the editing, and none of that has to happen again.
         */
        PhotoEditItem::where('photo_edit_session_id', $session->id)->update([
            'product_id'    => null,
            'product_title' => null,
            'variant_id'    => null,
            'variant_sku'   => null,
            'error_message' => null,
        ]);

        return back()->with('success', "This run will now push to {$store->name}.");
    }

    private function authorizeSession(PhotoEditSession $session): void
    {
        $user = auth()->user();

        if (!$user->is_super_admin && $session->user_id !== $user->id) {
            abort(403);
        }
    }
}
