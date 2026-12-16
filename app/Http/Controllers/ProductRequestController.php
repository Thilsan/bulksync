<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateAiContentJob;
use App\Jobs\CheckProductRequestImagesJob;
use App\Jobs\ValidateProductRequestSkusJob;
use App\Notifications\ProductRequestPhotoshoot;
use App\Models\AiContentSession;
use App\Models\ProductRequest;
use App\Models\ProductRequestActivity;
use App\Models\ProductRequestAttachment;
use App\Models\ProductRequestSku;
use App\Models\Store;
use App\Models\User;
use App\Notifications\ProductRequestAssigned;
use App\Notifications\ProductRequestCommented;
use App\Notifications\ProductRequestHoldChanged;
use App\Notifications\ProductRequestImagesWrong;
use App\Notifications\ProductRequestItSupportMapping;
use App\Models\Setting;
use App\Services\MailConfigurator;
use App\Models\ProductRequestDraftProduct;
use App\Services\ProductRequestDraftBuilder;
use App\Services\ProductRequestDraftCsv;
use App\Services\ProductRequestDraftPusher;
use App\Services\ProductRequestFollowUp;
use App\Services\ProductRequestWorkflow;
use App\Services\SkuMappingService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Support\Queues;
use App\Support\XlsxReader;

class ProductRequestController extends Controller implements HasMiddleware
{
    /** A single request can't carry more SKUs than this — keeps one bad CSV from flooding the table. */
    public const MAX_SKUS = 5000;

    /**
     * Stage-specific work queues. The photographer and the content team each
     * only care about their own leg of the workflow, so they get a board of
     * just those stages instead of the full request list.
     */
    public const QUEUES = [
        'photoshoot' => [
            'title'          => 'Photoshoot',
            'description'    => 'Requests waiting on images, and scheduled, running and completed shoots.',
            'owner_field'    => 'photographer_id',
            'owner_fields'   => ['photographer_id'],
            'owner_label'    => 'Photoshoot Coordinator',
            'stages'         => [
                ProductRequest::WAITING_IMAGES,
                ProductRequest::PHOTOSHOOT_PENDING,
                ProductRequest::PHOTOSHOOT_SCHEDULED,
                ProductRequest::PHOTOSHOOT_IN_PROGRESS,
                ProductRequest::PHOTOSHOOT_COMPLETED,
            ],
        ],
        'content' => [
            'title'          => 'Content Creation',
            'description'    => 'Requests generating product copy.',
            // Both stages belong to the E-Commerce owner now — editing came with
            // the photoshoot and content is part of running the request.
            'owner_field'    => 'assigned_to',
            'owner_fields'   => ['assigned_to'],
            'owner_label'    => 'Owner',
            'stages'         => [
                ProductRequest::IMAGE_EDITING,
                ProductRequest::AI_CONTENT,
            ],
        ],
    ];

    public function __construct(
        private readonly ProductRequestWorkflow $workflow,
        private readonly SkuMappingService $mapping,
        private readonly ProductRequestDraftBuilder $draftBuilder,
        private readonly ProductRequestDraftPusher $draftPusher,
        private readonly ProductRequestFollowUp $followUp,
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(function (Request $request, \Closure $next) {
                abort_unless($request->user()?->hasFeature('product_request'), 403, 'You do not have access to Product Creation Requests.');
                return $next($request);
            }),
        ];
    }

    // ── Dashboard ────────────────────────────────────────────────────────────

    public function index(#[CurrentUser] User $user): View
    {
        // A brand manager's question is not "how is my work going" but "are my
        // brands live yet" — they hand over the SKUs and the pictures, and the
        // rest of the pipeline is somebody else's to run.
        if ($user->isBrandManagerOnly()) {
            return $this->brandManagerDashboard($user);
        }

        // The dashboard answers "how is MY work going", so it counts what is on
        // this person's desk — not every request they are allowed to open.
        $base = fn () => ProductRequest::query()->onMyDesk($user);

        $stats = [
            'total'             => $base()->count(),
            'pending'           => $base()->pending()->count(),
            'waiting_mapping'   => $base()->where('status', ProductRequest::WAITING_MAPPING)->count(),
            // The tile counts requests; this is the SKUs inside them still to map.
            'waiting_mapping_skus' => (int) $base()->where('status', ProductRequest::WAITING_MAPPING)->sum('total_skus')
                                    - (int) $base()->where('status', ProductRequest::WAITING_MAPPING)->sum('mapped_skus'),
            'in_progress'       => $base()->inProgress()->count(),
            'waiting_photoshoot'=> $base()->whereIn('status', [ProductRequest::WAITING_IMAGES, ProductRequest::PHOTOSHOOT_PENDING, ProductRequest::PHOTOSHOOT_SCHEDULED, ProductRequest::PHOTOSHOOT_IN_PROGRESS])->count(),
            'qa_review'         => $base()->where('status', ProductRequest::QA_REVIEW)->count(),
            'on_hold'           => $base()->onHold()->count(),
            // Publishing closes a request, so live and done are the same number.
            // Legacy "completed" rows are counted here too.
            'published'         => $base()->whereIn('status', [ProductRequest::PUBLISHED, ProductRequest::COMPLETED])->count(),
        ];

        $breakdown = $base()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $recent = $base()->with(['user', 'currentAssignments.user'])->latest()->limit(8)->get();

        $deadlines = $base()
            ->whereNotIn('status', ProductRequest::CLOSED_STATUSES)
            ->whereNotNull('online_launch_date')
            ->orderBy('online_launch_date')
            ->limit(5)
            ->get();

        $topBrands = $base()
            ->selectRaw('brand, COUNT(*) as aggregate')
            ->groupBy('brand')
            ->orderByDesc('aggregate')
            ->limit(5)
            ->pluck('aggregate', 'brand');

        $activity = ProductRequestActivity::with(['user', 'productRequest'])
            ->whereIn('product_request_id', $base()->select('id'))
            ->latest('created_at')
            ->latest('id')
            ->limit(6)
            ->get();

        // Websites the requester can raise a request against. Who does the work
        // is decided by the category, not chosen on the form.
        $stores        = Store::selectableFor($user);
        $activeStoreId = Store::getActive($user->id)?->id;

        return view('product-requests.index', compact(
            'stats', 'breakdown', 'recent', 'deadlines', 'topBrands', 'activity', 'stores', 'activeStoreId'
        ));
    }

    /** Full, filterable request list — the "View Requests" screen. */
    public function list(Request $request, #[CurrentUser] User $user): View
    {
        // All four owner relations are eager-loaded: the "Waiting On" column
        // resolves whichever one the current stage belongs to, per row.
        // store is loaded too: the list shows which website each request is for,
        // which is the only thing separating two rows raised from one sheet row.
        // Everything but the status: the status tabs show their own counts
        // under the same search, priority and brand.
        $filtered = function () use ($request, $user) {
            $query = ProductRequest::query()->onMyDesk($user);

            if ($request->filled('priority')) {
                $query->where('priority', $request->string('priority'));
            }

            if ($request->filled('brand')) {
                $query->where('brand', $request->string('brand'));
            }

            if ($request->filled('search')) {
                $term = '%' . $request->string('search') . '%';
                $query->where(function ($q) use ($term) {
                    $q->where('reference', 'like', $term)
                      ->orWhere('name', 'like', $term)
                      ->orWhere('brand', 'like', $term)
                      ->orWhere('category', 'like', $term);
                });
            }

            return $query;
        };

        $byStatus = fn ($query, string $status) => match ($status) {
            ''            => $query,
            'pending'     => $query->pending(),
            'in_progress' => $query->inProgress(),
            'on_hold'     => $query->onHold(),
            default       => $query->where('status', $status),
        };

        $tabCounts = collect(['', 'pending', 'in_progress', 'on_hold'])
            ->mapWithKeys(fn ($s) => [$s => $byStatus($filtered(), $s)->count()]);

        // One tab per status, in pipeline order, counted in a single query.
        $perStatus = $filtered()->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusTabs = ['' => 'All', 'pending' => 'Pending', 'in_progress' => 'In progress', 'on_hold' => 'On hold'];

        foreach (array_merge(ProductRequest::PIPELINE, [ProductRequest::CANCELLED]) as $status) {
            $count = (int) ($perStatus[$status] ?? 0);

            // Retired stages only show while a request still sits on one.
            if (in_array($status, ProductRequest::RETIRED_STAGES, true) && $count === 0) {
                continue;
            }

            $statusTabs[$status] = ProductRequest::STATUS_LABELS[$status] ?? $status;
            $tabCounts[$status]  = $count;
        }

        // All four owner relations are eager-loaded: the "Waiting On" column
        // resolves whichever one the current stage belongs to, per row.
        // store is loaded too: the list shows which website each request is for,
        // which is the only thing separating two rows raised from one sheet row.
        $query = $byStatus($filtered(), $request->string('status')->toString())
            ->with(['user', 'store', 'currentAssignments.user']);

        // In sheet order, not the order the sync happened to create them in: a
        // row that only syncs today — its department fixed, say — belongs with
        // the other requests of its Request Date, not on top of the ones the
        // sheet lists after it. A request raised by hand has no sheet date and
        // goes by the day it was raised, newest first within that day.
        //
        // The id tiebreak keeps the two or three requests one sheet row makes
        // (BS / PG / SN) next to each other, in the order created.
        $requests = $query
            ->orderByRaw('COALESCE(DATE(sheet_request_date), DATE(created_at)) DESC')
            ->orderByRaw('sheet_request_no IS NOT NULL')
            ->orderByDesc('sheet_request_no')
            ->orderByRaw('CASE WHEN sheet_request_no IS NULL THEN id END DESC')
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        $brands = ProductRequest::query()->onMyDesk($user)
            ->distinct()->orderBy('brand')->pluck('brand');

        // The New Request slide-over lives on this page too, and needs the
        // websites this user may file against.
        $stores        = Store::selectableFor($user);
        $activeStoreId = Store::getActive($user->id)?->id;
        $teamPool      = User::where('is_active', true)->orderBy('name')->get(['id', 'name', 'pcr_role']);

        return view('product-requests.list', compact('requests', 'brands', 'stores', 'activeStoreId', 'teamPool', 'tabCounts', 'statusTabs'));
    }

    /**
     * Apply one change to several requests at once. At 50+ open requests,
     * re-assigning a departed photographer one page at a time is the kind of
     * chore that quietly pushes people back to spreadsheets.
     *
     * Anything not permitted on a given request is skipped and counted rather
     * than failing the whole batch — a partial result the user can see beats an
     * all-or-nothing error.
     */
    public function bulk(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $data = $request->validate([
            'action'    => 'required|in:assign,priority,status,delete',
            'ids'       => 'required|array|min:1',
            'ids.*'     => 'integer',
            'field'     => 'required_if:action,assign|nullable|in:' . implode(',', array_keys(ProductRequest::ASSIGNMENT_ROLES)),
            'user_id'   => 'required_if:action,assign|nullable|exists:users,id',
            'priority'  => 'required_if:action,priority|nullable|in:high,medium,low',
            'to_status' => 'required_if:action,status|nullable|string',
            'due_date'  => 'nullable|date',
            'remarks'   => 'nullable|string|max:255',
        ]);

        // Scoped the same way as the list it was posted from, so a bulk action
        // can never reach a request that was not on screen.
        $requests = ProductRequest::query()
            ->onMyDesk($user)
            ->whereIn('id', $data['ids'])
            ->get();

        // Same rule as deleting one request from its page.
        if ($data['action'] === 'delete') {
            abort_unless($user->hasFeature('delete_product_request'), 403, 'You do not have permission to delete a request.');

            foreach ($requests as $productRequest) {
                $productRequest->purge();
            }

            $references = $requests->pluck('reference')->implode(', ');
            Log::warning("ProductRequests {$references} deleted by {$user->email}.");

            return back()->with('success', $requests->count() . ' ' . str('request')->plural($requests->count()) . ' deleted.');
        }

        $done = 0;
        $skipped = 0;

        foreach ($requests as $productRequest) {
            $changed = match ($data['action']) {
                'assign'   => $this->workflow->assignRole(
                                  request: $productRequest,
                                  field:   $data['field'],
                                  userId:  (int) $data['user_id'],
                                  actor:   $user,
                                  dueDate: $data['due_date'] ?? null,
                              ),
                'priority' => $this->bulkPriority($productRequest, $data['priority'], $user),
                'status'   => $this->setStatus($productRequest, $data['to_status'], $user, $data['remarks'] ?? null),
                default    => false,
            };

            $changed ? $done++ : $skipped++;
        }

        $message = "{$done} " . str('request')->plural($done) . ' updated.';

        if ($skipped > 0) {
            $message .= " {$skipped} skipped — already at that status.";
        }

        return back()->with($done > 0 ? 'success' : 'warning', $message);
    }

    private function bulkPriority(ProductRequest $productRequest, string $priority, User $actor): bool
    {
        if ($productRequest->isClosed() || $productRequest->priority === $priority) {
            return false;
        }

        $was = $productRequest->priorityLabel();
        $productRequest->update(['priority' => $priority]);

        $this->workflow->log(
            request:     $productRequest,
            action:      'updated',
            description: "Priority changed from {$was} to " . $productRequest->priorityLabel(),
            actor:       $actor,
        );

        return true;
    }

    /** Everything currently sitting with this user, in any of the four roles. */
    /**
     * The brand manager's dashboard: their brands, and whether each is live.
     *
     * No stage counters and no queues. Waiting for Mapping, Photoshoot Scheduled
     * and the rest describe work they neither do nor can influence — the useful
     * split is published against not, and which ones are waiting on them.
     */
    private function brandManagerDashboard(User $user): View
    {
        $base = fn () => ProductRequest::query()->inBrandCategories($user);

        $requests = $base()
            ->with(['store', 'user'])
            ->orderByRaw('online_launch_date IS NULL, online_launch_date')
            ->orderByDesc('sheet_request_no')
            ->get();

        $waiting = ProductRequest::query()->needingBrandManager($user)->pluck('id')->all();

        return view('product-requests.brand-dashboard', [
            'requests'  => $requests,
            'waiting'   => array_flip($waiting),
            'published' => $requests->whereIn('status', [ProductRequest::PUBLISHED, ProductRequest::COMPLETED])->count(),
            'live'      => $requests->filter(fn ($r) => $r->status === ProductRequest::PUBLISHED
                                                        && !$r->isWaitingOnPhotoshoot())->count(),
            'openCount' => $requests->reject->isClosed()->count(),
        ]);
    }

    public function myTasks(Request $request, #[CurrentUser] User $user): View
    {
        // A brand manager holds the Brand Manager slot from the moment a request
        // is raised until it is published, so "everything I hold a role on" is
        // their entire category — hundreds of rows, none of them a task. Narrow
        // it to what is actually being asked of them.
        $brandManager = $user->isBrandManagerOnly();

        // The photoshoot is run from the Photoshoot Schedule, which has the calendar
        // and the studio detail this list cannot show — so it is not repeated
        // here. A request where this person also holds another role still counts.
        $query = ProductRequest::query()
            ->when($brandManager,
                fn ($q) => $q->needingBrandManager($user),
                fn ($q) => $q->assignedTo($user, ProductRequest::ROLES_ELSEWHERE))
            ->with(['user', 'store', 'assignments.user', 'currentAssignments.user']);

        // Closed work is hidden by default — this is a to-do list, not history.
        if (!$request->boolean('include_closed')) {
            $query->whereNotIn('status', ProductRequest::CLOSED_STATUSES);
        }

        $requests = $query
            ->orderByRaw("CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")
            ->orderByRaw('online_launch_date IS NULL, online_launch_date')
            ->get();

        return view('product-requests.my-tasks', [
            'requests'     => $requests,
            'brandManager' => $brandManager,
            'teamTasks'    => $brandManager ? collect() : $this->unclaimedForRole($user),
            'overdue'      => $requests->filter->isOverdue()->count(),
            'closedCount'  => $brandManager
                ? 0
                : ProductRequest::query()->assignedTo($user, ProductRequest::ROLES_ELSEWHERE)
                    ->whereIn('status', ProductRequest::CLOSED_STATUSES)->count(),
        ]);
    }

    /**
     * Requests parked at a stage this user's role owns, with nobody's name on
     * them. Without this, unassigned work is invisible to exactly the people
     * who are meant to pick it up.
     *
     * @return \Illuminate\Support\Collection<int, ProductRequest>
     */
    private function unclaimedForRole(User $user)
    {
        if (!$user->pcr_role) {
            return collect();
        }

        // A photoshoot coordinator's queue is the Photoshoot Schedule, where the dates
        // and studio live. Repeating it here would be the same work in two places,
        // each with a different amount of the detail needed to act on it.
        if ($user->pcr_role === 'photographer') {
            return collect();
        }

        $myStages = collect(ProductRequest::STAGE_GUIDE)
            ->filter(fn ($guide) => ($guide['role_key'] ?? null) === $user->pcr_role)
            ->keys();

        if ($myStages->isEmpty()) {
            return collect();
        }

        return ProductRequest::query()
            ->visibleTo($user)
            ->whereIn('status', $myStages)
            ->where(function ($q) use ($myStages) {
                foreach ($myStages as $stage) {
                    $field = ProductRequest::STAGE_GUIDE[$stage]['field'] ?? null;

                    $q->orWhere(function ($inner) use ($stage, $field) {
                        $inner->where('status', $stage);

                        // A stage with no assignment slot is always the whole
                        // team's; one with a slot only counts if nobody holds it.
                        if ($field) {
                            $inner->whereDoesntHave('currentAssignments',
                                fn ($a) => $a->where('role', $field));
                        }
                    });
                }
            })
            ->with(['store', 'currentAssignments.user'])
            ->orderByRaw("CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")
            ->orderByRaw('online_launch_date IS NULL, online_launch_date')
            ->get();
    }

    /**
     * A board of just one team's stages, grouped by stage so the photographer or
     * content team can see their workload at a glance.
     */
    public function queue(string $queue, Request $request, #[CurrentUser] User $user): View
    {
        abort_unless(isset(self::QUEUES[$queue]), 404);

        $config = self::QUEUES[$queue];

        $base = ProductRequest::query()->visibleTo($user)->whereIn('status', $config['stages']);

        // "Mine" lets a photographer filter to their own assignments without
        // losing sight of unassigned work by default.
        $ownerFields = $config['owner_fields'] ?? [$config['owner_field']];

        if ($request->boolean('mine')) {
            $base->whereHas('currentAssignments', fn ($q) => $q
                ->where('user_id', $user->id)
                ->whereIn('role', $ownerFields));
        }

        if ($request->boolean('unassigned')) {
            // No live assignment for any role this board covers.
            $base->whereDoesntHave('currentAssignments', fn ($q) => $q->whereIn('role', $ownerFields));
        }

        $requests = $base->with(['user', 'store', 'currentAssignments.user'])
            // High priority first, then soonest launch; undated requests last.
            // CASE rather than MySQL's FIELD() so this also runs on SQLite.
            ->orderByRaw("CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")
            ->orderByRaw('online_launch_date IS NULL, online_launch_date')
            ->get();

        $columns = collect($config['stages'])
            ->mapWithKeys(fn ($stage) => [$stage => $requests->where('status', $stage)->values()]);

        return view('product-requests.queue', [
            'queueKey'   => $queue,
            'config'     => $config,
            'columns'    => $columns,
            'total'      => $requests->count(),
            'overdue'    => $requests->filter->isOverdue()->count(),
            'blocked'    => $requests->filter->isOnHold()->count(),
            'unassigned' => $requests->filter(fn ($r) => $r->currentGuide()['owner'] === null)->count(),
        ]);
    }

    /**
     * What publishing this request would put live: each Shopify product behind
     * its SKUs, as Shopify has it now, and the website's sales channels.
     *
     * Bluesalon requests created in the system only (see publishesToShopify()).
     */
    public function publishPreview(ProductRequest $productRequest, #[CurrentUser] User $user): JsonResponse
    {
        $this->authorizeView($productRequest, $user);

        $store = $productRequest->store;
        abort_unless($store && $productRequest->publishesToShopify(), 404, 'Publishing to Shopify is only for Bluesalon requests created in the system.');

        // Product id => the request's SKUs on it.
        $bySku = $productRequest->skus()->where('in_shopify', true)->whereNotNull('shopify_product_id')
            ->get(['sku', 'shopify_product_id'])
            ->groupBy('shopify_product_id')
            ->map(fn ($rows) => $rows->pluck('sku')->values());

        $shopify = app(\App\Services\ShopifyService::class, ['store' => $store]);

        try {
            $products = $shopify->getProductsForPublishing($bySku->keys()->map(fn ($k) => (string) $k)->all());
        } catch (\Throwable $e) {
            Log::warning("Publish preview failed for {$productRequest->reference}: " . $e->getMessage());

            return response()->json(['error' => "Couldn't read the products from {$store->name} on Shopify right now."], 502);
        }

        $channels = null;
        $channelsError = null;
        try {
            $channels = $shopify->getSalesChannels();
        } catch (\Throwable $e) {
            $channelsError = "Sales channels can't be read on {$store->name} — its Shopify app needs the read_publications and write_publications permissions. Products can still be set to Active.";
        }

        return response()->json([
            'store'          => $store->name,
            'currency'       => $shopify->lastCurrency() ? $shopify->lastCurrency() . ' ' : '',
            'channels'       => $channels,
            'channels_error' => $channelsError,
            'missing'        => $productRequest->skus()->where('in_shopify', false)->pluck('sku'),
            'products'       => collect($products)->map(fn ($p) => $p + [
                'request_skus' => $bySku[$p['id']] ?? [],
                'admin_url'    => 'https://' . $store->shopify_domain . '/admin/products/' . $p['id'],
            ])->values(),
        ]);
    }

    /**
     * Put the chosen products live — Active, and on the chosen sales channels.
     * The request closes as Published once every one of its products is live,
     * whether that took one click or several.
     */
    public function publishToShopify(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        [$done, $failed, $closed, $channelNames] = $this->publishChosen($request, $productRequest, $user);

        if ($done === null) {
            return back()->withErrors(['to_status' => $failed]);
        }

        if ($done === [] && $failed) {
            return back()->with('warning', 'Nothing was published — every product failed on Shopify: ' . implode('; ', $failed));
        }

        $message = count($done) . ' product(s) are live' . ($done ? " on {$channelNames}" : '') . '.'
            . ($closed ? ' Every product is live, so the request is Published.' : ' The request stays open until every product is published.');

        return back()->with($failed ? 'warning' : 'success', $message . ($failed ? ' Failed: ' . implode('; ', $failed) . '.' : ''));
    }

    /** One product from the preview, without leaving it. */
    public function publishOneToShopify(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): JsonResponse
    {
        [$done, $failed, $closed] = $this->publishChosen($request, $productRequest, $user);

        if ($done === null || !$done) {
            return response()->json(['error' => is_string($failed) ? $failed : (implode('; ', $failed) ?: 'Nothing was published.')], 422);
        }

        return response()->json(['published' => $done, 'request_published' => $closed]);
    }

    /**
     * @return array{0: list<string>|null, 1: list<string>|string, 2: bool, 3: string}
     *         [published ids (null when refused), failures (or the refusal), request closed, channel names]
     */
    private function publishChosen(Request $request, ProductRequest $productRequest, User $user): array
    {
        $this->authorizeView($productRequest, $user);

        abort_unless($productRequest->publishesToShopify(), 404, 'Publishing to Shopify is only for Bluesalon requests created in the system.');

        $data = $request->validate([
            'product_ids'   => 'array',
            'product_ids.*' => 'string|max:40',
            'channel_ids'   => 'array',
            'channel_ids.*' => 'string|max:120',
            'channel_names' => 'array',
        ]);

        if (!$productRequest->canTransitionTo(ProductRequest::PUBLISHED)) {
            return [null, $productRequest->publishBlockedBecause() ?? 'This request cannot be published from ' . $productRequest->statusLabel() . '.', false, ''];
        }

        // Only products that really belong to this request.
        $own = $productRequest->skus()->whereNotNull('shopify_product_id')->pluck('shopify_product_id')->map(fn ($v) => (string) $v)->unique()->values();
        $ids = collect($data['product_ids'] ?? [])->map(fn ($v) => (string) $v)->intersect($own)->values();

        $shopify      = app(\App\Services\ShopifyService::class, ['store' => $productRequest->store]);
        $channels     = $data['channel_ids'] ?? [];
        $channelNames = implode(', ', array_filter($data['channel_names'] ?? [])) ?: 'no sales channel';
        $done = $failed = [];

        foreach ($ids as $id) {
            try {
                $shopify->activateProduct($id);
                $shopify->publishProductToChannels($id, $channels);
                $done[] = $id;
            } catch (\Throwable $e) {
                Log::warning("Publishing product {$id} for {$productRequest->reference} failed: " . $e->getMessage());
                $failed[] = $id . ' (' . \Illuminate\Support\Str::limit($e->getMessage(), 80) . ')';
            }
        }

        if ($done) {
            $this->workflow->log(
                request:     $productRequest,
                action:      'shopify_published',
                description: count($done) . ' product(s) set Active on Shopify and published to ' . $channelNames,
                actor:       $user,
                remarks:     $failed ? 'Failed: ' . implode('; ', $failed) : null,
            );
        }

        // Closed once every product on the request is live — asked of Shopify,
        // not assumed, so a product set back to draft there is noticed.
        $allLive = false;
        if ($done || $ids->isEmpty()) {
            try {
                $live    = collect($shopify->getProductsForPublishing($own->all()))->where('status', 'active')->keys()->map(fn ($k) => (string) $k);
                $allLive = $own->isNotEmpty() && $own->diff($live)->isEmpty();
            } catch (\Throwable $e) {
                $allLive = $own->diff($done)->isEmpty();
            }
        }

        if ($allLive) {
            $skipped = $productRequest->publishGaps();
            $this->workflow->transition($productRequest, ProductRequest::PUBLISHED, $user, trim(
                'Every product is live on Shopify.' . ($skipped ? ' Published without: ' . implode('; ', $skipped) . '.' : '')
            ));
        }

        // The SKU check reads the new status back, so the request shows them live.
        ValidateProductRequestSkusJob::dispatch($productRequest->id, $user->id, reconcile: false)->onQueue(Queues::PRODUCT_REQUESTS);

        return [$done, $failed, $productRequest->fresh()->status === ProductRequest::PUBLISHED, $channelNames];
    }

    /**
     * Check a product list against the website before the request is made.
     *
     * On a website with Cegid mapping only mapped SKUs can be worked on, so the
     * person sees which are ready and which they still have to map — before
     * anything is created, rather than finding out from the request afterwards.
     */
    public function precheck(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $request->validate([
            'store_id' => 'required|integer',
            'sku_csv'    => 'nullable|file|mimes:csv,txt,xlsx|max:20480',
            'sku_column' => 'nullable|integer|min:0',
            'skus'       => 'nullable|string',
        ]);

        $store = Store::selectableFor($user)->firstWhere('id', $request->integer('store_id'));
        abort_unless($store, 403, 'You do not have access to that website.');

        $skus = $this->parseSkus($request);

        if (!$store->requires_sku_mapping || $skus === []) {
            return response()->json(['mapping' => false]);
        }

        try {
            $found = app(\App\Services\ShopifyService::class, ['store' => $store])->findVariantsBySkus($skus, throwOnFailure: true);
        } catch (\Throwable $e) {
            Log::warning("Pre-submit SKU check failed on {$store->name}: " . $e->getMessage());

            return response()->json(['error' => "Couldn't check the SKUs on {$store->name} right now. You can still submit — they are checked again after."], 502);
        }

        $mapped = $unmapped = [];
        foreach ($skus as $sku) {
            if ($hit = ($found[$sku][0] ?? null)) {
                $mapped[] = ['sku' => $sku, 'title' => $hit['product_title'], 'published' => (bool) $hit['published']];
            } else {
                $unmapped[] = $sku;
            }
        }

        return response()->json([
            'mapping'  => true,
            'store'    => $store->name,
            'mapped'   => $mapped,
            'unmapped' => $unmapped,
        ]);
    }

    /** One SKU's colours and sizes on a chosen website, for the check before submitting. */
    public function precheckVariants(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $store = Store::selectableFor($user)->firstWhere('id', $request->integer('store_id'));
        abort_unless($store, 403, 'You do not have access to that website.');

        $sku = trim((string) $request->query('sku', ''));
        abort_if($sku === '', 422, 'No SKU given.');

        try {
            $breakdown = app(\App\Services\ShopifyService::class, ['store' => $store])->getSkuVariantBreakdown($sku, true);
        } catch (\Throwable $e) {
            Log::warning("Variant breakdown failed for {$sku} on {$store->name}: " . $e->getMessage());

            return response()->json(['error' => "Couldn't read this SKU from {$store->name} on Shopify right now. Try again in a moment."], 502);
        }

        return $breakdown === null
            ? response()->json(['error' => "No variant on {$store->name} carries the SKU {$sku}."], 404)
            : response()->json($breakdown);
    }

    /**
     * Who a request will land on, for the new-request form's Team box.
     *
     * Asks the same questions staffing asks on submit — brand first, then the
     * website, then the plain category — so the preview cannot name someone the
     * request will not actually go to.
     */
    public function teamPreview(Request $request): JsonResponse
    {
        $category = $request->string('category')->toString() ?: null;
        $brand    = $request->string('brand')->toString() ?: null;
        $storeId  = $request->integer('store_id') ?: null;

        $owner = User::ownerForCategory($category, $brand, $storeId);

        // Everyone who covers it: the first holds the task, the rest are copied.
        // Where nobody does, the owner keeps the role.
        $brandManagers = User::brandManagersForCategory($category, $brand, $storeId)->pluck('name');
        if ($brandManagers->isEmpty() && $owner) {
            $brandManagers = collect([$owner->name]);
        }

        return response()->json([
            'owner'          => $owner?->name,
            'brand_manager'  => $brandManagers->first(),
            'brand_managers' => $brandManagers->values(),
            'coordinator'   => User::photoshootCoordinator()?->name,
        ]);
    }

    // ── Create ───────────────────────────────────────────────────────────────

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        if ($problem = $this->rejectedUpload($request, ['content_sheet', 'sku_csv'])) {
            return back()->withInput()->withErrors(['content_sheet' => $problem]);
        }

        $maxKb = min(10240, ProductRequestAttachment::maxUploadKb());

        $data = $request->validate([
            'store_id'                  => 'required|exists:stores,id',
            'name'                      => 'nullable|string|max:255',
            'request_type'              => 'required|in:new_brand,existing_brand',
            'brand'                     => 'required|string|max:255',
            'category'                  => ['required', Rule::in(ProductRequest::CATEGORIES)],
            'skus'                      => 'nullable|string',
            'sku_csv'                   => 'nullable|file|mimes:csv,txt,xlsx|max:20480',
            'sku_column'                => 'nullable|integer|min:0',
            // Set afterwards, from the request page's header.
            'online_launch_date'        => 'nullable|date',
            'store_launch_date'         => 'nullable|date',
            // A folder link means the requester has vouched for the images.
            'images_quality_confirmed'  => 'nullable|accepted_if:images_location,' . ProductRequest::IMAGES_AT_URL,
            'image_source'              => 'required|in:' . implode(',', array_keys(ProductRequest::selectableImageSources())),
            // Only asked for when the supplier sent them; a photoshoot produces
            // its own images and has nowhere to point at yet.
            'images_location'           => 'nullable|required_if:image_source,' . ProductRequest::IMG_SUPPLIER . '|in:' . implode(',', array_keys(ProductRequest::IMAGE_LOCATIONS)),
            'images_url'                => 'nullable|required_if:images_location,' . ProductRequest::IMAGES_AT_URL . '|url|max:2048',
            'use_ai_content'            => 'required|boolean',
            'priority'                  => 'required|in:high,medium,low',
            'assignments'               => 'nullable|array|max:' . count(ProductRequest::ASSIGNMENT_ROLES),
            'assignments.*.role'        => 'nullable|in:' . implode(',', array_keys(ProductRequest::ASSIGNMENT_ROLES)),
            'assignments.*.user_id'     => 'nullable|exists:users,id',
            'assignments.*.due_date'    => 'nullable|date',
            'notes'                     => 'nullable|string|max:5000',
            'content_sheet'             => 'nullable|file|mimes:csv,txt,xlsx,xls|max:' . $maxKb,
        ]);

        // A user must not be able to file against a website they can't see.
        $store = Store::selectableFor($user)->firstWhere('id', (int) $data['store_id']);

        if (!$store) {
            return back()->withInput()->withErrors(['store_id' => 'You do not have access to that website.']);
        }

        // Role/person pairs, collapsed to one entry per role.
        $assignments = [];

        foreach ($data['assignments'] ?? [] as $row) {
            $role   = $row['role'] ?? null;
            $userId = $row['user_id'] ?? null;

            if (!$role || !$userId) {
                continue;   // a half-filled row is just an unused slot
            }

            if (isset($assignments[$role])) {
                return back()->withInput()->withErrors([
                    'assignments' => 'Each role can only be given to one person. "'
                        . ProductRequest::ASSIGNMENT_ROLES[$role] . '" is listed twice.',
                ]);
            }

            $assignments[$role] = [
                'user_id'  => (int) $userId,
                'due_date' => $row['due_date'] ?? null,
            ];
        }

        $skus = $this->parseSkus($request);

        // The check before submitting found some SKUs not mapped in Cegid yet and
        // the person chose to go ahead with only the mapped ones. The rest are
        // theirs to map; they are named in the log so nobody wonders where they went.
        $leftOut = [];
        $unmappedAtCheck = collect(json_decode((string) $request->input('unmapped_skus'), true) ?: [])
            ->map(fn ($s) => mb_strtolower(trim((string) $s)))->flip();
        if ($request->filled('only_skus')) {
            $keep    = collect(json_decode((string) $request->input('only_skus'), true) ?: [])
                ->map(fn ($s) => mb_strtolower(trim((string) $s)))->flip();
            $leftOut = array_values(array_filter($skus, fn ($s) => !$keep->has(mb_strtolower(trim($s)))));
            $skus    = array_values(array_filter($skus, fn ($s) => $keep->has(mb_strtolower(trim($s)))));
        }

        if (empty($skus)) {
            return back()->withInput()->withErrors(['skus' => 'Please enter at least one SKU or upload a CSV.']);
        }

        if (count($skus) > self::MAX_SKUS) {
            return back()->withInput()->withErrors([
                'skus' => 'A single request is limited to ' . number_format(self::MAX_SKUS) . ' SKUs. Please split this into multiple requests.',
            ]);
        }

        $productRequest = ProductRequest::create([
            'reference'                 => ProductRequest::nextReference(),
            'name'                      => $data['name'] ?? null,
            'user_id'                   => $user->id,
            'store_id'                  => $store->id,
            'request_type'              => $data['request_type'],
            'brand'                     => $data['brand'],
            'category'                  => $data['category'],
            'status'                    => ProductRequest::SUBMITTED,
            'priority'                  => $data['priority'],
            'online_launch_date'        => $data['online_launch_date'] ?? null,
            'store_launch_date'         => $data['store_launch_date'] ?? null,
            'image_source'              => $data['image_source'],
            'images_location'           => $data['image_source'] === ProductRequest::IMG_SUPPLIER ? ($data['images_location'] ?? null) : null,
            'images_url'                => ($data['images_location'] ?? null) === ProductRequest::IMAGES_AT_URL ? ($data['images_url'] ?? null) : null,
            'images_quality_confirmed_at' => ($data['images_location'] ?? null) === ProductRequest::IMAGES_AT_URL && !empty($data['images_quality_confirmed']) ? now() : null,
            // Kept in step with image_source so historic rows and any code still
            // reading these booleans stay correct.
            'supplier_images_available' => $data['image_source'] === ProductRequest::IMG_SUPPLIER,
            'photoshoot_required'       => $data['image_source'] === ProductRequest::IMG_PHOTOSHOOT,
            // Picking the image source on the form IS the decision — unlike the
            // sheet import, where nobody chose and it must be asked.
            'photoshoot_decision'       => $data['image_source'] === ProductRequest::IMG_PHOTOSHOOT ? 'yes' : 'no',
            'photoshoot_decided_at'     => now(),
            // A shoot enters the Photoshoot Schedule the moment the request is raised,
            // waiting for a date rather than waiting to be noticed.
            'photoshoot_status'         => $data['image_source'] === ProductRequest::IMG_PHOTOSHOOT
                ? ProductRequest::SHOOT_PENDING
                : null,
            'use_ai_content'            => (bool) $data['use_ai_content'],
            'notes'                     => $data['notes'] ?? null,
            // Checked against Shopify as soon as the request exists (queued below),
            // so every SKU comes out mapped, pending or not mapped without anyone
            // having to press Check SKUs.
            'validation_status'         => 'pending',
            'total_skus'                => count($skus),
            // Everything the upload asked for that did not go in, and why, so
            // the request is a record of the whole list.
            'left_out_skus'             => $leftOut ? array_map(fn ($sku) => [
                'sku'    => $sku,
                'reason' => $unmappedAtCheck->has(mb_strtolower(trim($sku))) ? 'not_mapped' : 'unticked',
            ], $leftOut) : null,
        ]);

        $this->mapping->syncSkus($productRequest, $skus);
        $this->applyCsvCopy($productRequest);

        // The form no longer asks who writes the copy: the CSV answers it. Every
        // SKU described there means the brand team supplied it all, and the AI
        // step would only be work nobody needs. A file with no description
        // column, or with gaps, keeps the AI step for whatever is missing.
        if ($this->csvCopy !== null && $this->csvCopy !== [] && !in_array(false, $this->csvCopy, true)) {
            $productRequest->update(['use_ai_content' => false]);
        }

        // Reference images are attached from the request page, not at submission.
        $this->storeAttachments($request, $productRequest, $user, 'content_sheet', ProductRequestAttachment::KIND_CONTENT);

        // Keep the SKU CSV as uploaded. Only one column becomes SKUs, so the
        // original is the only record of what the brand team actually sent.
        $this->storeAttachments($request, $productRequest, $user, 'sku_csv', ProductRequestAttachment::KIND_SKU_FILE);

        $this->workflow->log(
            request:     $productRequest,
            action:      'created',
            description: 'Product request created',
            actor:       $user,
            toStatus:    ProductRequest::SUBMITTED,
            remarks:     count($skus) . ' SKUs submitted'
                . ($leftOut ? '; ' . count($leftOut) . ' left out at the check (not mapped yet, or unticked): ' . implode(', ', array_slice($leftOut, 0, 50)) . (count($leftOut) > 50 ? '…' : '') : ''),
        );

        // Apply each role the requester filled in. assignRole writes the owner
        // column, the brief, the audit entry and the notification together.
        $assigned = 0;

        foreach ($assignments as $field => $detail) {
            if ($this->workflow->assignRole(
                request:  $productRequest,
                field:    $field,
                userId:   $detail['user_id'],
                actor:    $user,
                dueDate:  $detail['due_date'],
            )) {
                $assigned++;
            }
        }

        // Whatever the requester left blank is staffed from the category — its
        // owner takes the request, and a shoot goes to the photoshoot coordinator.
        $staffed = $this->workflow->staffFromCategory($productRequest, $user);
        $assigned += count($staffed);

        // What the check would have ended with, without the check: the counts,
        // then the stage they put the request in.
        $this->mapping->rollUp($productRequest);
        $this->workflow->reconcileMapping($productRequest->refresh(), $user);

        // The real check: which SKUs are on Shopify, and which are still waiting
        // on Cegid. Runs on the queue, so a long list never holds the form up.
        if ($productRequest->skus()->exists()) {
            ValidateProductRequestSkusJob::dispatch($productRequest->id, $user->id)->onQueue(Queues::PRODUCT_REQUESTS);
        }

        $names = collect($staffed)->unique('id')->pluck('name')->join(', ', ' and ');

        return redirect()
            ->route('product-requests.show', $productRequest)
            ->with('success', "Request {$productRequest->reference} submitted."
                . ($names !== '' ? " {$productRequest->category} goes to {$names}." : '')
                . ($assigned > 0 ? " {$assigned} " . str('assignment')->plural($assigned) . ' made.' : '')
                . ' Checking the SKUs against Shopify now.');
    }

    // ── Detail ───────────────────────────────────────────────────────────────

    public function show(ProductRequest $productRequest, #[CurrentUser] User $user): View
    {
        $this->authorizeView($productRequest, $user);

        $productRequest->load([
            'user', 'store', 'attachments.user', 'skuFiles.user', 'aiContentSession', 'assignments.user', 'assignments.assignedBy', 'currentAssignments.user',
        ]);

        $skus       = $productRequest->skus()->orderBy('id')->paginate(50, ['*'], 'skus');
        $activities = $productRequest->activities()->with('user')->limit(20)->get();
        $teamPool   = User::where('is_active', true)->orderBy('name')->get(['id', 'name', 'pcr_role']);

        // The draft builder only applies where SKUs are not resolved through
        // Cegid — everywhere else an unmatched SKU is simply a product nobody made.
        $drafts     = $productRequest->requiresMapping()
            ? collect()
            : $productRequest->draftProducts()->with('variants')->orderBy('id')->get();

        return view('product-requests.show', [
            'request'      => $productRequest,
            // Shoot folders filed against it, for the Images card.
            'photoUploads' => PhotoUploadController::canView($user)
                ? $productRequest->photoUploads()->latest()->get()
                : collect(),
            'canUploadPhotos' => $user->hasFeature('photo_upload') && $productRequest->acceptsShootPhotos(),
            'skus'         => $skus,
            'activities'   => $activities,
            'teamPool'     => $teamPool,
            'drafts'       => $drafts,
            // The push asks which website to create the products in, rather than
            // assuming the one the request was raised against.
            'pushStores'   => $productRequest->requiresMapping() ? collect() : Store::selectableFor($user),
            'missingSkus'  => $productRequest->requiresMapping()
                ? 0
                : $productRequest->skus()->where('in_shopify', false)->count(),
            'itSupport'    => $this->itSupportEmail($productRequest, $user),
            'followUp'     => $this->followUpOffer($productRequest),
        ]);
    }

    /**
     * The "start a new request for the rest" offer on a published request, or
     * null. It asks by itself the first time someone opens the request after
     * it was published — once a session — when SKUs were set aside for it.
     */
    private function followUpOffer(ProductRequest $productRequest): ?array
    {
        if (!$productRequest->offersFollowUp()) {
            return null;
        }

        $key  = "pcr_follow_up_asked.{$productRequest->id}";
        $open = $productRequest->setAsideSkus() !== [] && !session()->has($key);
        session()->put($key, true);

        return ['skus' => $productRequest->followUpSkus(), 'open' => $open];
    }

    /**
     * The "Email IT support" popup for SKUs a Cegid website still cannot see,
     * or null when there are none. It opens by itself on the page a person's
     * own Check SKUs reloads into, when that check left some unmapped.
     */
    private function itSupportEmail(ProductRequest $productRequest, User $user): ?array
    {
        $checking = in_array($productRequest->validation_status, ['pending', 'running'], true);

        // Taken once the check has an answer, whatever it is, so the popup
        // comes up after that one check and not on every visit after.
        $justChecked = !$checking
            && session()->pull(self::itSupportPromptKey($productRequest), false)
            && $productRequest->validation_status === 'completed';

        $skus    = array_column(ProductRequestItSupportMapping::unmappedOf($productRequest), 'sku');
        $count   = count($skus);
        $website = $productRequest->store?->name ?? 'the website';

        if ($count === 0) {
            return null;
        }

        return [
            'open'    => $justChecked,
            'to'      => Setting::get(ProductRequestItSupportMapping::SETTING),
            'subject' => ProductRequestItSupportMapping::subjectFor($productRequest, $count),
            'skus'    => $skus,
            'message' => "Hi IT Support,\n\n"
                       . "The {$count} " . ($count === 1 ? 'SKU' : 'SKUs') . " listed below "
                       . ($count === 1 ? 'is' : 'are') . " still not mapped in Cegid for {$website}, so "
                       . ($count === 1 ? 'it is' : 'they are') . " not showing on Shopify. "
                       . "Could you please check " . ($count === 1 ? 'it' : 'them') . "?\n\n"
                       . "Thanks,\n{$user->name}",
            'mailOff' => !MailConfigurator::effective()['sending'],
            // Only a super admin can save the address, so only they are sent there.
            'settings' => $user->is_super_admin ? route('settings.index') . '#it-support' : null,
        ];
    }

    private static function itSupportPromptKey(ProductRequest $productRequest): string
    {
        return "pcr_it_support_prompt.{$productRequest->id}";
    }

    /** Polled while validation runs so the detail page fills in without a refresh. */
    public function status(ProductRequest $productRequest, #[CurrentUser] User $user): JsonResponse
    {
        $this->authorizeView($productRequest, $user);

        return response()->json([
            'status'            => $productRequest->status,
            'status_label'      => $productRequest->statusLabel(),
            'validation_status' => $productRequest->validation_status,
            'total_skus'        => $productRequest->total_skus,
            'mapped'            => $productRequest->mapped_skus,
            'pending'           => $productRequest->pending_skus,
            'not_mapped'        => $productRequest->not_mapped_skus,
            'progress'          => $productRequest->progressPercent(),
            'validated_at'      => $productRequest->validated_at?->toIso8601String(),
            // AI content generation runs on the queue; the show page polls this
            // so the progress bar moves without a manual reload.
            'ai_content'        => ($ai = $productRequest->aiContentSession) ? [
                'status'          => $ai->status,
                'status_label'    => $ai->statusLabel(),
                'total_items'     => $ai->total_items,
                'processed_items' => $ai->processed_items,
                'progress'        => $ai->progressPercent(),
                'error_message'   => $ai->error_message,
            ] : null,
        ]);
    }

    /** Set or change one of the two launch dates from the header chips. */
    public function updateDates(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        abort_if($productRequest->isClosed(), 403, 'This request is closed and can no longer be edited.');

        $data = $request->validate([
            'online_launch_date' => 'sometimes|required|date',
            'store_launch_date'  => 'sometimes|nullable|date',
        ]);

        if (isset($data['online_launch_date'])) {
            // The chip picks a day; keep the slot's time if it already had one.
            $time = $productRequest->online_launch_date?->format('H:i') ?? '10:00';
            $data['online_launch_date'] = \Illuminate\Support\Carbon::parse($data['online_launch_date'])->format('Y-m-d') . ' ' . $time;
        }

        $productRequest->update($data);

        $this->workflow->log(
            request:     $productRequest,
            action:      'updated',
            description: 'Launch date updated',
            actor:       $user,
        );

        return back()->with('success', 'Date updated.');
    }

    public function update(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        abort_if($productRequest->isClosed(), 403, 'This request is closed and can no longer be edited.');

        $data = $request->validate([
            'name'                      => 'nullable|string|max:255',
            'brand'                     => 'required|string|max:255',
            // The request's own category stays valid even if it predates the list,
            // so editing anything else on an older request doesn't force a change.
            'category'                  => ['required', Rule::in($productRequest->categoryOptions())],
            'online_launch_date'        => 'required|date',
            'store_launch_date'         => 'nullable|date',
            'image_source'              => 'required|in:' . implode(',', array_keys(ProductRequest::IMAGE_SOURCES)),
            'images_location'           => 'nullable|in:' . implode(',', array_keys(ProductRequest::IMAGE_LOCATIONS)),
            'images_url'                => 'nullable|required_if:images_location,' . ProductRequest::IMAGES_AT_URL . '|url|max:2048',
            'photoshoot_scheduled_at'   => 'nullable|date',
            'use_ai_content'            => 'required|boolean',
            'priority'                  => 'required|in:high,medium,low',
            'notes'                     => 'nullable|string|max:5000',
        ]);

        $isSupplier  = $data['image_source'] === ProductRequest::IMG_SUPPLIER;
        $needsShoot  = $data['image_source'] === ProductRequest::IMG_PHOTOSHOOT;

        $productRequest->update($data + [
            'supplier_images_available' => $isSupplier,
            'photoshoot_required'       => $needsShoot,
            // Changing the image source here is answering the photoshoot question,
            // so it counts as decided and stops being asked.
            'photoshoot_decision'       => $needsShoot ? 'yes' : 'no',
            'photoshoot_decided_at'     => now(),
            // Deciding to shoot puts the request in the Photoshoot Schedule; deciding
            // not to takes it back out, and its old booking with it.
            'photoshoot_status'         => $needsShoot
                ? ($productRequest->photoshoot_status ?? ProductRequest::SHOOT_PENDING)
                : null,
            // Switching away from supplier images clears a location that no
            // longer describes anything.
            'images_location'           => $isSupplier ? ($data['images_location'] ?? null) : null,
            'images_url'                => $isSupplier && ($data['images_location'] ?? null) === ProductRequest::IMAGES_AT_URL
                                              ? ($data['images_url'] ?? null) : null,
        ]);

        $this->workflow->log(
            request:     $productRequest,
            action:      'updated',
            description: 'Request details updated',
            actor:       $user,
        );

        return back()->with('success', 'Request updated.');
    }

    /**
     * Delete a request outright. Super admins only.
     *
     * Cancelling is what everyone else does — it keeps the history, which is the
     * point of an audit trail. This is for requests that should never have
     * existed: a duplicate, a test, a mistake. It takes the SKUs, activity,
     * assignments and attachments with it, files included, and clears the bell
     * entries so nothing links to a request that is gone.
     */
    public function destroy(ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        abort_unless($user->hasFeature('delete_product_request'), 403, 'You do not have permission to delete a request.');

        $reference = $productRequest->reference;

        $productRequest->purge();

        Log::warning("ProductRequest {$reference} deleted by {$user->email}.");

        return redirect()
            ->route('product-requests.list')
            ->with('success', "Request {$reference} and everything attached to it has been deleted.");
    }

    // ── SKUs ─────────────────────────────────────────────────────────────────

    /** Re-run validation on demand — the "Validate SKUs" button. */
    public function revalidate(ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        $productRequest->update(['validation_status' => 'pending']);

        $this->workflow->log(
            request:     $productRequest,
            action:      'sku_validation',
            description: 'SKU validation re-run requested',
            actor:       $user,
        );

        ValidateProductRequestSkusJob::dispatch($productRequest->id, $user->id)->onQueue(Queues::PRODUCT_REQUESTS);

        // On a Cegid website, whatever this check leaves unmapped is offered to
        // IT support once the page reloads with the answer — see show().
        if ($productRequest->requiresMapping()) {
            session()->put(self::itSupportPromptKey($productRequest), true);
        }

        return back()->with('success', 'SKU validation started.');
    }

    /** Add SKUs to an existing request without re-submitting it. */
    public function addSkus(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        abort_if($productRequest->isClosed(), 403, 'This request is closed.');

        if ($problem = $this->rejectedUpload($request, ['sku_csv'])) {
            return back()->withErrors(['sku_csv' => $problem]);
        }

        $request->validate([
            'skus'    => 'nullable|string',
            'sku_csv' => 'nullable|file|mimes:csv,txt,xlsx|max:' . min(20480, ProductRequestAttachment::maxUploadKb()),
        ]);

        $incoming = $this->parseSkus($request);

        if (empty($incoming)) {
            return back()->withErrors(['skus' => 'Please enter at least one SKU or upload a CSV.']);
        }

        $merged = array_values(array_unique(array_merge(
            $productRequest->skus()->pluck('sku')->all(),
            $incoming,
        )));

        if (count($merged) > self::MAX_SKUS) {
            return back()->withErrors([
                'skus' => 'A single request is limited to ' . number_format(self::MAX_SKUS) . ' SKUs.',
            ]);
        }

        $added = count($merged) - $productRequest->skus()->count();

        $this->mapping->syncSkus($productRequest, $merged);
        $this->applyCsvCopy($productRequest);

        // A SKU left out at submission and added now is no longer left out.
        if ($productRequest->left_out_skus) {
            $added = collect($merged)->map(fn ($x) => mb_strtolower(trim($x)))->flip();
            $still = array_values(array_filter($productRequest->left_out_skus,
                fn ($row) => !$added->has(mb_strtolower(trim($row['sku'])))));
            $productRequest->update(['left_out_skus' => $still ?: null]);
        }

        $this->storeAttachments($request, $productRequest, $user, 'sku_csv', ProductRequestAttachment::KIND_SKU_FILE);

        $this->workflow->log(
            request:     $productRequest,
            action:      'sku_added',
            description: "{$added} SKU(s) added to the request",
            actor:       $user,
        );

        if ($productRequest->validation_status === 'skipped') {
            $this->mapping->rollUp($productRequest);

            return back()->with('success', "{$added} SKU(s) added.");
        }

        ValidateProductRequestSkusJob::dispatch($productRequest->id, $user->id)->onQueue(Queues::PRODUCT_REQUESTS);

        return back()->with('success', "{$added} SKU(s) added. Validation restarted.");
    }

    /**
     * One SKU's colours and sizes from Shopify, for the request's SKUs tab —
     * the same breakdown the SKU Checker opens, read from the request's own
     * website, and only for SKUs that are on this request.
     */
    public function variants(ProductRequest $productRequest, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->authorizeView($productRequest, $user);

        $sku = trim((string) $request->query('sku', ''));

        abort_if($sku === '' || !$productRequest->skus()->where('sku', $sku)->exists(), 404, 'That SKU is not on this request.');

        $store = $productRequest->store ?? Store::getActive($productRequest->user_id);

        if (!$store) {
            return response()->json(['error' => 'This request has no website to read from.'], 422);
        }

        try {
            $breakdown = app(\App\Services\ShopifyService::class, ['store' => $store])->getSkuVariantBreakdown($sku, true);
        } catch (\Throwable $e) {
            Log::warning("Variant breakdown failed for {$sku} on {$store->name}: " . $e->getMessage());

            return response()->json(['error' => "Couldn't read this SKU from {$store->name} on Shopify right now. Try again in a moment."], 502);
        }

        return $breakdown === null
            ? response()->json(['error' => "No variant on {$store->name} carries the SKU {$sku}."], 404)
            : response()->json($breakdown);
    }

    /** Streamed so no export file ever lands on disk. */
    public function downloadSkus(ProductRequest $productRequest, Request $request, #[CurrentUser] User $user): StreamedResponse
    {
        $this->authorizeView($productRequest, $user);

        $filter = $request->get('filter', 'all');

        // Need photos: leaves off the SKUs the image check found already pictured.
        $query = ($filter === 'need_photos' ? $productRequest->skusToPhotograph() : $productRequest->skus())->orderBy('id');

        // Pending and not mapped download as one list, as the page shows them.
        if ($filter === ProductRequest::MAP_MAPPED) {
            $query->where('mapping_status', $filter);
        } elseif (in_array($filter, [ProductRequest::MAP_PENDING, ProductRequest::MAP_NOT_MAPPED], true)) {
            $query->whereIn('mapping_status', [ProductRequest::MAP_PENDING, ProductRequest::MAP_NOT_MAPPED]);
        }

        $filename = "{$productRequest->reference}-skus-{$filter}.csv";

        return response()->stream(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['SKU', 'Mapping Status', 'In Shopify', 'Shopify Product ID', 'Product Name', 'Published', 'Last Checked']);

            $query->chunk(500, function ($rows) use ($out) {
                foreach ($rows as $row) {
                    fputcsv($out, [
                        $row->sku,
                        $row->label(),
                        $row->in_shopify ? 'Yes' : 'No',
                        $row->shopify_product_id,
                        $row->shopify_product_title,
                        $row->shopify_published === null ? '' : ($row->shopify_published ? 'TRUE' : 'FALSE'),
                        $row->last_checked_at?->format('Y-m-d H:i'),
                    ]);
                }
            });

            fclose($out);
        }, 200, [
            'Content-Type'        => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    // ── Shopify drafts ───────────────────────────────────────────────────────

    /**
     * Pulls the product information for this request's not-in-Shopify SKUs off
     * the tracking sheet and stages them as draft products for review.
     */
    public function buildDrafts(ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        set_time_limit(300);   // a category tab can be thousands of rows

        try {
            $result = $this->draftBuilder->build($productRequest);
        } catch (\Throwable $e) {
            Log::error("Draft build failed for {$productRequest->reference}: " . $e->getMessage());
            return back()->with('open_tab', 'drafts')->with('warning', $e->getMessage());
        }

        if ($result['built'] === 0 && $result['skipped_existing'] === 0) {
            return back()->with('open_tab', 'drafts')->with('warning', 'Nothing to build — every SKU on this request is already in Shopify, or neither the uploaded product list nor the sheet has rows for the ones that are not.');
        }

        $message = "{$result['built']} draft product(s) built from {$result['variants']} SKU(s).";

        if ($result['skipped_existing'] > 0) {
            $message .= " {$result['skipped_existing']} left alone — already pushed, or corrected by hand.";
        }

        if ($missing = $result['missing_from_sheet']) {
            $shown    = array_slice($missing, 0, 10);
            $message .= ' ' . count($missing) . ' SKU(s) have no row in the uploaded product list or the sheet: ' . implode(', ', $shown)
                . (count($missing) > count($shown) ? '…' : '') . '.';
        }

        // Which sheet column became which field, so a wrong guess is visible now
        // rather than after fourteen products land in Shopify without prices.
        $columns = $result['columns'];

        if ($columns['missing']) {
            $message .= ' No column found for: ' . implode(', ', $columns['missing'])
                . '. The tab also has ' . (count($columns['ignored']) ?: 'no')
                . ' unused column(s)'
                . ($columns['ignored'] ? ': ' . implode(', ', array_slice($columns['ignored'], 0, 12)) : '') . '.';
        }

        if ($columns['loose']) {
            $message .= ' Matched loosely — check these: ' . implode(', ', $columns['loose']) . '.';
        }

        return back()->with('open_tab', 'drafts')->with('success', $message);
    }

    /** The staged drafts in Shopify's product import CSV format. Streamed. */
    public function downloadDrafts(ProductRequest $productRequest, #[CurrentUser] User $user, ProductRequestDraftCsv $csv): StreamedResponse
    {
        $this->authorizeView($productRequest, $user);

        $filename = "{$productRequest->reference}-shopify-import.csv";

        return response()->stream(function () use ($productRequest, $csv) {
            $out = fopen('php://output', 'w');
            $csv->write($productRequest, $out);
            fclose($out);
        }, 200, [
            'Content-Type'        => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /** Corrections made on the review screen — anything the sheet left blank. */
    public function updateDraft(Request $request, ProductRequest $productRequest, ProductRequestDraftProduct $draft, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);
        abort_unless($draft->product_request_id === $productRequest->id, 404);

        if ($draft->isPushed()) {
            return back()->with('open_tab', 'drafts')->with('warning', 'This product is already in Shopify — edit it there.');
        }

        $data = $request->validate([
            'title'                    => ['required', 'string', 'max:255'],
            'body_html'                => ['nullable', 'string', 'max:65535'],
            'vendor'                   => ['nullable', 'string', 'max:255'],
            'product_type'             => ['nullable', 'string', 'max:255'],
            'tags'                     => ['nullable', 'string', 'max:1000'],
            'image_src'                => ['nullable', 'url', 'max:2048'],
            'variants'                 => ['nullable', 'array'],
            'variants.*.id'            => ['required', 'integer'],
            'variants.*.price'         => ['nullable', 'numeric', 'min:0'],
            'variants.*.compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.barcode'       => ['nullable', 'string', 'max:255'],
            'variants.*.option1_value' => ['nullable', 'string', 'max:255'],
            'variants.*.option2_value' => ['nullable', 'string', 'max:255'],
            'variants.*.option3_value' => ['nullable', 'string', 'max:255'],
            'variants.*.inventory_qty' => ['nullable', 'integer', 'min:0'],
        ]);

        // Stamped so rebuilding from the sheet keeps this rather than replacing it.
        $draft->update(collect($data)->except('variants')->all() + ['edited_at' => now()]);

        foreach ($data['variants'] ?? [] as $row) {
            // Scoped to this draft so a crafted id cannot edit another request's.
            $draft->variants()->whereKey($row['id'])->first()?->update(
                collect($row)->except('id')->all()
            );
        }

        return back()->with('open_tab', 'drafts')->with('success', "\"{$draft->title}\" updated.");
    }

    public function destroyDraft(ProductRequest $productRequest, ProductRequestDraftProduct $draft, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);
        abort_unless($draft->product_request_id === $productRequest->id, 404);

        if ($draft->isPushed()) {
            return back()->with('open_tab', 'drafts')->with('warning', 'This product is already in Shopify — deleting the draft here would not remove it.');
        }

        $title = $draft->title;
        $draft->delete();

        return back()->with('open_tab', 'drafts')->with('success', "\"{$title}\" removed from the drafts.");
    }

    /**
     * Creates the reviewed drafts in the chosen Shopify store. Always as drafts —
     * going live stays a decision someone makes in Shopify.
     */
    public function pushDrafts(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        $data = $request->validate([
            'store_id'    => ['required', 'exists:stores,id'],
            'draft_ids'   => ['nullable', 'array'],
            'draft_ids.*' => ['integer'],
        ]);

        // The push writes to a real storefront, so the target has to be a website
        // this person actually works in — not just any id they can type.
        $store = Store::selectableFor($user)->firstWhere('id', (int) $data['store_id']);

        if (!$store) {
            return back()->with('open_tab', 'drafts')->withErrors(['store_id' => 'You do not have access to that website.']);
        }

        set_time_limit(600);   // Shopify fetches every image URL server-side

        $result = $this->draftPusher->push($productRequest, $store, $user, $data['draft_ids'] ?? null);

        $message = "{$result['pushed']} product(s) created as drafts in {$store->name}.";

        if ($result['skipped'] > 0) {
            $message .= " {$result['skipped']} skipped — already pushed, or still missing a title or price.";
        }

        if ($result['failed'] > 0) {
            $message .= " {$result['failed']} failed — the reason is on each row.";
        }

        // The request only moves on once the SKU check sees the products, so say
        // what to do next while it is in front of them.
        if ($result['pushed'] > 0) {
            $message .= ' Now click Check SKUs so the request picks them up and moves on.';
        }

        return back()->with('open_tab', 'drafts')->with($result['pushed'] > 0 ? 'success' : 'warning', $message);
    }

    // ── Workflow ─────────────────────────────────────────────────────────────

    public function transition(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        $data = $request->validate([
            'to_status'               => 'required|string',
            'remarks'                 => 'nullable|string|max:1000',
            'photoshoot_scheduled_at' => 'nullable|date',
        ]);

        if (!empty($data['photoshoot_scheduled_at'])) {
            $productRequest->update(['photoshoot_scheduled_at' => $data['photoshoot_scheduled_at']]);
        }

        // Publishing ends the request, so it is the last chance to say plainly
        // what did not make it — SKUs never mapped, copy never written. Left to
        // the activity log alone, nobody reads it until something is wrong.
        $skipped = $data['to_status'] === ProductRequest::PUBLISHED
            ? $productRequest->publishGaps()
            : [];

        $remarks = trim(($data['remarks'] ?? '') . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : '')) ?: null;

        $moved = $this->setStatus($productRequest, $data['to_status'], $user, $remarks);

        if (!$moved) {
            // Named blocks first: "not allowed from SKU Verified" tells somebody
            // nothing they can act on, and the photoshoot one has a clear answer.
            if ($data['to_status'] === ProductRequest::PUBLISHED && $blocked = $productRequest->publishBlockedBecause()) {
                return back()->withErrors(['to_status' => $blocked]);
            }

            return back()->withErrors([
                'to_status' => 'That status change is not allowed from ' . $productRequest->statusLabel()
                    . ($productRequest->isBlockedOnMapping() ? ' — no SKU has been mapped yet.' : '.'),
            ]);
        }

        $message = 'Status updated to ' . $productRequest->fresh()->statusLabel() . '.';

        if ($skipped) {
            $message .= ' Published without: ' . implode('; ', $skipped) . '.';
        }

        return back()->with($skipped ? 'warning' : 'success', $message);
    }

    /**
     * Move a request to a status, by the usual rules or, outside them, by hand.
     *
     * Anyone on the request can set any status (an integration issue, a shoot
     * running over, a published request reopened), because real work does not
     * always follow the usual path. A move the rules would not make is logged
     * as set manually, so the trail shows it was a person's call.
     */
    private function setStatus(ProductRequest $productRequest, string $to, User $user, ?string $remarks): bool
    {
        $manual = !$productRequest->canTransitionTo($to)
            && array_key_exists($to, $productRequest->manualStatusOptions());

        $moved = $this->workflow->transition(
            $productRequest,
            $to,
            $user,
            trim(($manual ? 'Status set manually. ' : '') . ($remarks ?? '')) ?: null,
            force: $manual,
        );

        if ($moved) {
            // The note typed with the change, shown under the status in the
            // list. transition() has just cleared the previous one.
            if (filled($remarks)) {
                $productRequest->update(['status_note' => mb_substr(trim($remarks), 0, 500)]);
            }

            $this->matchShootToStage($productRequest, $user);
        }

        return $moved;
    }

    /**
     * Keep the Photoshoot Schedule in step with a stage someone set by hand.
     *
     * The schedule shows the shoot's own status. If a request is moved to
     * Photoshoot In Progress here while the shoot still reads Scheduled, the
     * two disagree, and the next automatic check would move the request to
     * match the shoot. Only requests that need a shoot are touched.
     */
    private function matchShootToStage(ProductRequest $productRequest, User $user): void
    {
        if ($productRequest->photoshoot_decision !== 'yes') {
            return;
        }

        $shoot = match ($productRequest->status) {
            ProductRequest::PHOTOSHOOT_PENDING     => ProductRequest::SHOOT_PENDING,
            ProductRequest::PHOTOSHOOT_SCHEDULED   => ProductRequest::SHOOT_SCHEDULED,
            ProductRequest::PHOTOSHOOT_IN_PROGRESS => ProductRequest::SHOOT_IN_PROGRESS,
            ProductRequest::PHOTOSHOOT_COMPLETED,
            ProductRequest::IMAGE_EDITING          => ProductRequest::SHOOT_COMPLETED,
            default                                => null,
        };

        if ($shoot === null || $productRequest->photoshoot_status === $shoot) {
            return;
        }

        // The schedule will not call a shoot booked or running without a date.
        // With none given, a shoot already marked done goes back to Pending (a
        // reshoot to book) so it does not push the request forward again;
        // otherwise the shoot is left as it is.
        if ($shoot !== ProductRequest::SHOOT_COMPLETED && !$productRequest->photoshoot_scheduled_at) {
            if (!in_array($productRequest->photoshoot_status, [ProductRequest::SHOOT_COMPLETED, ProductRequest::SHOOT_CANCELLED], true)) {
                return;
            }

            $shoot = ProductRequest::SHOOT_PENDING;
        }

        $was = $productRequest->photoshoot_status;

        $productRequest->update(['photoshoot_status' => $shoot]);

        $this->workflow->log(
            request:     $productRequest,
            action:      'photoshoot',
            description: 'Photoshoot ' . strtolower(ProductRequest::SHOOT_STATUSES[$shoot]),
            actor:       $user,
            remarks:     'Matched to the status set on the request'
                . ($was ? ' (was ' . strtolower(ProductRequest::SHOOT_STATUSES[$was] ?? $was) . ').' : '.'),
        );
    }

    /**
     * Carry on with the SKUs that are mapped, and leave the rest as the balance.
     *
     * Ten mappable SKUs used to wait on ten nobody had mapped yet, so
     * a whole launch moved at the speed of its slowest line. The mapped part goes
     * ahead; the hourly SKU check keeps watching the balance and tells whoever
     * holds the request as soon as more of it lands.
     */
    public function continueWithMapped(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        if (!$productRequest->canContinueWithMapped()) {
            return back()->withErrors([
                'to_status' => $productRequest->mapped_skus < 1
                    ? 'No SKU is mapped yet, so there is nothing to carry on with.'
                    : 'This request is not waiting on a partial mapping.',
            ]);
        }

        // Whether to write the copy for the mapped half now. Skipping is a fine
        // answer — but it is recorded, so publishing can say it was skipped
        // rather than leaving someone to notice the empty descriptions later.
        $data = $request->validate(['ai_content' => 'nullable|in:generate,skip']);
        $wants = $data['ai_content'] ?? null;

        $mapped  = (int) $productRequest->mapped_skus;
        $total   = (int) $productRequest->total_skus;
        $percent = $productRequest->skuCompletionPercent();

        // Recorded before the request moves on, so the stages it passes
        // through already know where the copy is coming from.
        if ($wants) {
            $productRequest->update([
                'ai_content_decision'   => $wants,
                'ai_content_decided_at' => now(),
                'use_ai_content'        => $wants === 'generate',
            ]);

            $this->workflow->log(
                request:     $productRequest,
                action:      'ai_content',
                description: $wants === 'generate'
                    ? "AI content chosen for the {$mapped} mapped SKU(s)"
                    : 'AI content skipped — the brand team supplies the copy',
                actor:       $user,
            );
        }

        // The unmapped SKUs come off the request onto its record, so it goes
        // on as an ordinary, fully mapped one; once it is published they are
        // offered back as a new request of their own.
        $setAside = $this->followUp->setAside($productRequest);
        $count    = count($setAside);

        $this->workflow->log(
            request:     $productRequest,
            action:      'sku_set_aside',
            description: "Continuing with {$mapped} of {$total} SKUs ({$percent}%) — {$count} not mapped set aside for a new request",
            actor:       $user,
            remarks:     implode(', ', array_slice($setAside, 0, 50)) . ($count > 50 ? '…' : ''),
        );

        $productRequest = $productRequest->fresh();
        $this->workflow->reconcileMapping($productRequest, $user);

        $message = "Carrying on with {$mapped} SKUs. The {$count} not mapped are set aside — once this request is "
            . 'published you will be asked to start a new request for them.';

        if ($wants) {
            if ($wants === 'generate') {
                $started  = $this->startAiContent($productRequest, $user);
                $message .= $started
                    ? " AI content generation started for {$started} SKU(s)."
                    : ' AI content could not start — none of the mapped SKUs is in Shopify yet.';
            } else {
                $message .= ' AI content skipped — the brand team supplies the copy.';
            }
        }

        return back()->with('success', $message);
    }

    /**
     * Start a new request for the SKUs a published one never put live — set
     * aside when it went ahead with the mapped ones, or left out as not mapped.
     */
    public function startFollowUp(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        if (!$productRequest->offersFollowUp()) {
            return back()->with('warning', 'There are no SKUs left over from this request to start a new one for.');
        }

        $data = $request->validate([
            'follow_up_name'        => 'nullable|string|max:255',
            'follow_up_launch_date' => 'required|date',
        ], [
            'follow_up_launch_date.required' => 'Please pick the website go-live date for the new request.',
        ]);

        // The same rule as raising one by hand.
        if (!Store::selectableFor($user)->contains('id', $productRequest->store_id)) {
            return back()->withInput()->withErrors(['follow_up_launch_date' => 'You do not have access to this website, so you cannot raise a request on it.']);
        }

        $new = $this->followUp->start($productRequest, $user, [
            'name'               => $data['follow_up_name'] ?? null,
            'online_launch_date' => $data['follow_up_launch_date'],
        ]);

        return redirect()
            ->route('product-requests.show', $new)
            ->with('success', "Request {$new->reference} started for the {$new->total_skus} SKU(s) left over from {$productRequest->reference}.");
    }

    /**
     * Start AI content for the SKUs that exist in Shopify.
     *
     * Shared with generateAiContent(): the generator reads the live product
     * images, so a SKU that is not in Shopify yet has nothing to work from.
     *
     * @return int how many SKUs it started on, 0 when there was nothing eligible
     */
    private function startAiContent(ProductRequest $productRequest, User $user, bool $onlyMissingDescription = false): int
    {
        $eligible = ($onlyMissingDescription
                ? $productRequest->skusNeedingContent()
                : $productRequest->draftSkusOnShopify())
            ->orderBy('id')
            ->pluck('sku');

        if ($eligible->isEmpty()) {
            return 0;
        }

        // Carrying on with the mapped half writes copy for those SKUs. Marking
        // them is what lets the balance be offered separately when it lands.
        $productRequest->skus()->whereIn('sku', $eligible)->update(['content_started_at' => now()]);

        // Uppercased and deduped exactly as the AI Content Generator screen does,
        // so a request raised from here behaves identically.
        $skus = $eligible->map(fn ($sku) => strtoupper(trim($sku)))->filter()->unique()->values();

        $session = AiContentSession::create([
            'user_id'     => $user->id,
            'store_id'    => $productRequest->store_id,
            'input_type'  => 'sku_list',
            'sku_raw'     => $skus->implode("\n"),
            'skus_json'   => json_encode($skus->all()),
            'status'      => 'pending',
            'total_items' => $skus->count(),
        ]);

        $productRequest->update(['ai_content_session_id' => $session->id]);

        GenerateAiContentJob::dispatch($session->id)->onQueue(Queues::AI);

        return $skus->count();
    }

    /**
     * Answer "does this need a photoshoot?".
     *
     * Yes puts it in the Photoshoot Schedule and asks the brand manager for the
     * products; no keeps it out of the studio's way. Until it is answered the
     * request is in neither state, which is why the room was full of requests
     * nobody had chosen to shoot.
     */
    public function decidePhotoshoot(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        $data   = $request->validate(['needed' => 'required|in:yes,no']);
        $needed = $data['needed'] === 'yes';

        $this->workflow->decidePhotoshoot($productRequest, $needed, $user);
        $this->workflow->autoAdvance($productRequest->refresh(), $user);

        return back()->with('success', $needed
            ? 'Added to the Photoshoot Schedule — the shoot is booked from there.'
            : 'Noted — no photoshoot. Say where the images are coming from below.');
    }

    /**
     * Look on Shopify for which of this request's products have no picture.
     * Queued: a long list is one lookup per fifty SKUs.
     */
    public function checkImages(ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        if (!$productRequest->skus()->where('in_shopify', true)->exists()) {
            return back()->with('warning', 'None of these products are on Shopify yet, so there are no pictures to look for.');
        }

        $productRequest->update(['images_check_status' => 'running', 'images_check_error' => null]);

        CheckProductRequestImagesJob::dispatch($productRequest->id, $user->id)->onQueue(Queues::PRODUCT_REQUESTS);

        return back()->with('success', 'Checking which products have pictures on Shopify. Reload in a minute for the answer.');
    }

    /**
     * Put the products with no picture forward for a photoshoot.
     *
     * The coordinator is told in-app, picks the date in the Photoshoot Schedule,
     * and everyone on the request is told when it is booked.
     */
    public function requestPhotoshootForMissing(ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        $data = request()->validate(['note' => 'nullable|string|max:500']);

        if ($productRequest->isClosed()) {
            return back()->with('warning', 'This request is closed.');
        }

        if (!$productRequest->imagesCheckedSinceShoot()) {
            return back()->with('warning', 'The last shoot is finished. Check the images again first, so only the products still without a picture are sent.');
        }

        $skus = $productRequest->skusNeedingShoot()->orderBy('id')->pluck('sku');

        if ($skus->isEmpty()) {
            return back()->with('warning', $productRequest->images_checked_at
                ? 'Every product without a picture has already been sent for a photoshoot.'
                : 'Check the images first, so we know which products need a photoshoot.');
        }

        // A shoot that is over or called off is not this one: start a fresh booking.
        if (in_array($productRequest->photoshoot_status, [ProductRequest::SHOOT_COMPLETED, ProductRequest::SHOOT_CANCELLED], true)) {
            $productRequest->update([
                'photoshoot_status'       => ProductRequest::SHOOT_PENDING,
                'photoshoot_scheduled_at' => null,
            ]);
        }

        // By SKU rather than skusNeedingShoot(): resetting the shoot to Pending
        // above changes what that would match, and the balance from the last
        // shoot has to be stamped for this one.
        $productRequest->skus()->whereIn('sku', $skus)->update(['photoshoot_requested_at' => now()]);

        $this->workflow->decidePhotoshoot($productRequest->refresh(), true, $user);

        $list = $skus->take(30)->implode(', ') . ($skus->count() > 30 ? '…' : '');
        $note = "Shoot needed for {$skus->count()} product(s) with no pictures: {$list}"
            . (filled($data['note'] ?? null) ? "\nNote from {$user->name}: " . trim($data['note']) : '');
        // An earlier "Shoot needed for…" line describes an earlier batch; left in,
        // it reached the scheduling email ahead of this one with the old count.
        $kept = collect(preg_split('/\R/', (string) $productRequest->photoshoot_notes))
            ->map(fn ($line) => trim($line))
            ->reject(fn ($line) => $line === '' || preg_match('/^Shoot needed for \d+ product/i', $line))
            ->implode("\n");
        $productRequest->update(['photoshoot_notes' => trim(($kept !== '' ? $kept . "\n" : '') . $note)]);

        $this->workflow->log(
            request:     $productRequest,
            action:      'photoshoot_requested',
            description: "Photoshoot requested for {$skus->count()} product(s) with no pictures",
            actor:       $user,
            remarks:     $list,
        );

        $coordinators = User::where('is_active', true)->where('pcr_role', 'photographer')->get();

        try {
            if ($coordinators->isNotEmpty()) {
                NotificationFacade::send($coordinators, ProductRequestPhotoshoot::requested($productRequest, $skus->count(), $user->name));
            }
        } catch (\Throwable $e) {
            report($e);   // the request is already made; a failed notice must not undo it
        }

        $this->workflow->autoAdvance($productRequest->refresh(), $user);

        return back()->with('success', "Photoshoot requested for {$skus->count()} product(s). "
            . ($coordinators->isNotEmpty()
                ? 'The photoshoot team will set the date, and you will be told when it is booked.'
                : 'Nobody holds the photoshoot coordinator role yet, so it is waiting in the Photoshoot Schedule.'));
    }

    /**
     * The images arrived (no photoshoot on this request). The one stage nothing
     * else can see finish, so a person says so and the request moves itself on.
     */
    public function imagesReceived(ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        abort_unless($productRequest->status === ProductRequest::WAITING_IMAGES && !$productRequest->needsPhotoshoot(), 422,
            'This request is not waiting for images.');

        $this->workflow->log(
            request:     $productRequest,
            action:      'images_received',
            description: $productRequest->images_return_to ? 'The right images were received' : 'Images received',
            actor:       $user,
        );

        // Sent back for wrong images: clear the flags and return to where it was.
        if ($label = $this->workflow->rightImagesArrived($productRequest, $user)) {
            return back()->with('success', "Right images received — the request is back on {$label}.");
        }

        $moved = $this->workflow->autoAdvance($productRequest->refresh(), $user);

        return back()->with('success', $moved
            ? "Images received — the request moved on to {$productRequest->fresh()->statusLabel()}."
            : 'Images received. The request moves on by itself once the products are live on Shopify.');
    }

    /**
     * The supplier's images for some SKUs are wrong or missing.
     *
     * Marks those SKUs, sends the request back to Waiting for Images (so the
     * Content Creation step is on hold) and asks the brand manager for the
     * right ones. "Images received" later returns it to where it was.
     */
    public function imagesProblem(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        abort_if($productRequest->isClosed(), 403, 'This request is closed and can no longer be edited.');

        if ($productRequest->needsPhotoshoot()) {
            return back()->with('warning', 'This request gets its pictures from a photoshoot, not from the supplier.');
        }

        $data = $request->validate([
            'skus'   => 'required|array|min:1',
            'skus.*' => 'integer',
            'note'   => 'nullable|string|max:500',
        ], ['skus.required' => 'Tick the SKUs whose images are wrong or missing.', 'skus.min' => 'Tick the SKUs whose images are wrong or missing.']);

        $skus = $productRequest->skus()->whereIn('id', $data['skus'])->orderBy('id')->get();

        if ($skus->isEmpty()) {
            return back()->with('warning', 'None of those SKUs are on this request.');
        }

        $return = $productRequest->status === ProductRequest::WAITING_IMAGES
            ? ($productRequest->images_return_to ?? ProductRequest::WAITING_IMAGES)
            : $productRequest->status;

        $productRequest->skus()->whereIn('id', $skus->pluck('id'))->update(['images_problem_at' => now()]);
        $productRequest->update([
            'images_problem_note' => filled($data['note'] ?? null) ? trim($data['note']) : $productRequest->images_problem_note,
            'images_return_to'    => $return,
        ]);

        $list = $skus->pluck('sku')->take(30)->implode(', ') . ($skus->count() > 30 ? '…' : '');

        $this->workflow->log(
            request:     $productRequest,
            action:      'images_problem',
            description: "Supplier images wrong or missing for {$skus->count()} SKU(s)",
            actor:       $user,
            remarks:     $list . (filled($data['note'] ?? null) ? "\nNote: " . trim($data['note']) : ''),
        );

        $this->workflow->transition($productRequest->refresh(), ProductRequest::WAITING_IMAGES, $user, "Waiting for the right images for {$skus->count()} SKU(s).", force: true);

        // The task goes to the person who raised the request: they pointed at the
        // wrong images, so they send the right ones.
        $requester = $productRequest->user;
        $told      = null;

        if ($requester?->is_active && $requester->id !== $user->id) {
            try {
                $requester->notify(ProductRequestImagesWrong::forRequest($productRequest, $skus->count(), $user->name, $data['note'] ?? null));
                $told = $requester;
            } catch (\Throwable $e) {
                report($e);   // the request is already sent back; a failed notice must not undo it
            }
        }

        return back()->with('success', "Sent back to Waiting for Images for {$skus->count()} SKU(s)."
            . ($told ? " {$told->name} has been asked for the right ones." : ' The task is with the person who raised the request.'));
    }

    /**
     * With no photoshoot, say where the images come from.
     *
     * Asking writes to the brand manager; not asking records that the team
     * already has them, so the request is not left looking like it is waiting on
     * somebody who was never told.
     */
    public function decideImageRequest(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        $data = $request->validate(['ask' => 'required|in:yes,no']);
        $ask  = $data['ask'] === 'yes';

        $told = $this->workflow->decideImageRequest($productRequest, $ask, $user);
        $this->workflow->autoAdvance($productRequest->refresh(), $user);

        if (!$ask) {
            return back()->with('success', 'Noted — the images are already in hand.');
        }

        return back()->with($told ? 'success' : 'warning', $told
            ? "{$told->name} has been asked for the images."
            : 'Nobody holds the brand manager role on this request, so there was no one to ask.');
    }

    /**
     * Ask the brand manager again for the SKUs still unmapped in Cegid.
     *
     * The automatic ask happens once, when the request parks. This is for when
     * that was a while ago and the balance has not moved.
     */
    public function chaseMapping(ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        if (!$productRequest->requiresMapping()) {
            return back()->with('warning', ($productRequest->store?->name ?? 'This website') . ' does not use Cegid mapping.');
        }

        if (!$productRequest->hasSkuBalance()) {
            return back()->with('warning', 'Every SKU on this request is mapped — there is nothing to chase.');
        }

        $told = $this->workflow->askForMapping($productRequest, $user);

        return back()->with($told ? 'success' : 'warning', $told
            ? "{$told->name} asked to map the remaining {$productRequest->balanceSkus()} SKU(s), with the list attached."
            : 'Nobody holds the brand manager role on this request, so there was no one to ask.');
    }

    /**
     * Email IT support the SKUs a Cegid website still cannot see, with the
     * note the person wrote in the popup and the list attached.
     */
    public function emailItSupport(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        if (!ProductRequestItSupportMapping::unmappedOf($productRequest)) {
            return back()->with('warning', 'Every SKU on this request is mapped — there is nothing to send to IT support.');
        }

        $data = $request->validate([
            'it_support_to'      => 'required|string|max:500',
            'it_support_message' => 'required|string|max:5000',
        ], [
            'it_support_to.required'      => 'Please enter IT support\'s email address.',
            'it_support_message.required' => 'Please write a message for IT support.',
        ]);

        $to = ProductRequestItSupportMapping::addresses($data['it_support_to']);

        if (!$to) {
            return back()->withInput()->withErrors([
                'it_support_to' => 'That is not a valid email address. Several can be separated by commas.',
            ]);
        }

        // With the log mailer the email would only land in a log file, while
        // the page said it had gone — say so instead.
        if (!MailConfigurator::effective()['sending']) {
            return back()->withInput()->withErrors([
                'it_support_to' => 'Email is not set up on this server, so nothing was sent. An admin can turn it on in Settings → Mail.',
            ]);
        }

        $notification = ProductRequestItSupportMapping::forRequest($productRequest, $user, $data['it_support_message']);

        NotificationFacade::route('mail', $to)->notify($notification);

        $count = count($notification->unmapped);
        $list  = implode(', ', $to);

        $this->workflow->log(
            request:     $productRequest,
            action:      'it_support_emailed',
            description: "Emailed IT support ({$list}) about {$count} unmapped SKU(s)",
            actor:       $user,
            remarks:     $data['it_support_message'],
        );

        return back()->with('success', "Sent to {$list}: {$count} unmapped SKU(s), with the list attached.");
    }

    /**
     * Re-apply the category settings to the roles the app filled in itself.
     *
     * A role with nobody configured falls back to the category owner, so their
     * name shows up in slots that were never theirs — this is how those get
     * corrected once the right person is set, without disturbing anything a
     * person chose.
     */
    public function restaff(ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        $moved = $this->workflow->restaffFromCategory($productRequest, $user, notify: true);

        if (!$moved) {
            return back()->with('warning', 'Nothing to change — every role either matches the category settings or was chosen by hand.');
        }

        $changes = collect($moved)
            ->map(fn ($change, $role) => "{$role}: {$change['from']} → {$change['to']}")
            ->implode(', ');

        return back()->with('success', count($moved) . ' role(s) updated from the category settings. ' . $changes . '.');
    }

    public function assign(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        $fields = array_keys(ProductRequest::ASSIGNMENT_ROLES);

        $data = $request->validate(
            collect($fields)->mapWithKeys(fn ($f) => [$f => 'nullable|exists:users,id'])->all()
        );

        $changed = 0;

        foreach ($fields as $field) {
            if ($this->workflow->assignRole(
                request: $productRequest,
                field:   $field,
                userId:  isset($data[$field]) ? (int) $data[$field] : null,
                actor:   $user,
                // No per-person deadlines any more — a request has one date, the
                // launch. A date already on an old assignment is left alone
                // rather than wiped by the next save.
                dueDate: $productRequest->assignmentFor($field)?->due_date?->toDateString(),
            )) {
                $changed++;
            }
        }

        return back()->with($changed > 0 ? 'success' : 'warning', $changed > 0
            ? "{$changed} " . str('assignment')->plural($changed) . ' updated.'
            : 'Nothing changed.');
    }

    /**
     * Put your own name on the current stage. This is how unassigned work stops
     * being nobody's job — whoever picks it up says so, and everyone else can
     * see the ball is in their court.
     */
    public function claim(ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        if (!$productRequest->claimableBy($user)) {
            return back()->withErrors([
                'claim' => 'This stage is already assigned, or has no owner slot to claim.',
            ]);
        }

        $guide = $productRequest->currentGuide();

        // notify: false — you don't need telling about your own action.
        $this->workflow->assignRole(
            request:     $productRequest,
            field:       $guide['field'],
            userId:      $user->id,
            actor:       $user,
            notify:      false,
            description: "{$user->name} took this task as {$guide['role']}",
        );

        return back()->with('success', "You are now the {$guide['role']} on this request.");
    }

    /**
     * Flag that work has stalled — most often that the samples never reached
     * the studio, so the photographer physically cannot shoot. The request keeps
     * its stage; it is just visibly blocked, and everyone involved is told.
     */
    public function hold(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        abort_if($productRequest->isClosed(), 403, 'This request is closed.');

        $data = $request->validate([
            'hold_reason'       => 'required_without:hold_reason_other|nullable|string|max:255',
            'hold_reason_other' => 'nullable|string|max:255',
        ]);

        $reason = trim($data['hold_reason_other'] ?? '') ?: trim((string) ($data['hold_reason'] ?? ''));

        if ($reason === '') {
            return back()->withErrors(['hold_reason' => 'Please give a reason so the team knows what is blocking this.']);
        }

        $productRequest->update([
            'on_hold'     => true,
            'hold_reason' => $reason,
            'hold_since'  => now(),
            'hold_by'     => $user->id,
        ]);

        $this->workflow->log(
            request:     $productRequest,
            action:      'on_hold',
            description: 'Request put on hold',
            actor:       $user,
            remarks:     $reason,
        );

        $this->notifyHold($productRequest, $user);

        return back()->with('success', 'Request put on hold. Everyone involved has been notified.');
    }

    /** Clear the block and put the request back in play at the same stage. */
    public function resume(ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        if (!$productRequest->isOnHold()) {
            return back();
        }

        $was = $productRequest->hold_reason;

        $productRequest->update([
            'on_hold'     => false,
            'hold_reason' => null,
            'hold_since'  => null,
            'hold_by'     => null,
        ]);

        $this->workflow->log(
            request:     $productRequest,
            action:      'resumed',
            description: 'Request taken off hold',
            actor:       $user,
            remarks:     $was ? "Was blocked by: {$was}" : null,
        );

        $this->notifyHold($productRequest, $user);

        return back()->with('success', 'Request is back in progress.');
    }

    /**
     * Hand the current stage to someone else. The photographer who can't do a
     * shoot needs to pass it on without an admin rewiring the whole assignment
     * panel.
     */
    public function reassign(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        abort_if($productRequest->isClosed(), 403, 'This request is closed.');

        $data = $request->validate(['user_id' => 'required|exists:users,id']);

        $guide = $productRequest->currentGuide();
        $field = $guide['field'];

        if (!$field) {
            return back()->withErrors(['user_id' => 'This stage has no owner to hand over.']);
        }

        $newOwner = User::find($data['user_id']);

        if (!$newOwner?->is_active) {
            return back()->withErrors(['user_id' => 'That user is not active.']);
        }

        // Keeps whatever brief and deadline the role already carried.
        $this->workflow->assignRole(
            request:     $productRequest,
            field:       $field,
            userId:      $newOwner->id,
            actor:       $user,
            description: "Handed over to {$newOwner->name} as {$guide['role']}",
        );

        return back()->with('success', "Handed over to {$newOwner->name}.");
    }

    /**
     * Tell everyone on the request about a comment. @mentions are singled out so
     * a direct question reads differently from general chatter.
     *
     * @return int  people notified
     */
    private function notifyComment(ProductRequest $productRequest, string $body, User $actor): int
    {
        try {
            // @Name / @name.surname — matched against active users on this request
            // and anyone holding a workflow role.
            preg_match_all('/@([\p{L}][\p{L}0-9._-]{1,60})/u', $body, $matches);
            $handles = collect($matches[1])->map(fn ($h) => strtolower(str_replace(['.', '_', '-'], ' ', $h)));

            $recipients = $this->workflow->recipients($productRequest)
                ->reject(fn (User $u) => $u->id === $actor->id);   // don't ping yourself

            if ($recipients->isEmpty()) {
                return 0;
            }

            foreach ($recipients as $recipient) {
                $name      = strtolower($recipient->name);
                $firstName = strtolower(strtok($recipient->name, ' '));

                $mentioned = $handles->contains(fn ($h) => $h === $name || $h === $firstName);

                $recipient->notify(
                    ProductRequestCommented::forRequest($productRequest, $body, $actor->name, $mentioned)
                );
            }

            return $recipients->count();
        } catch (\Throwable $e) {
            // A failed notification must never lose the comment itself.
            report($e);
            return 0;
        }
    }

    private function notifyHold(ProductRequest $productRequest, User $actor): void
    {
        try {
            $recipients = $this->workflow->recipients($productRequest->fresh());

            if ($recipients->isNotEmpty()) {
                NotificationFacade::send(
                    $recipients,
                    ProductRequestHoldChanged::forRequest($productRequest->fresh(), $actor->name),
                );
            }
        } catch (\Throwable $e) {
            // Never let a notification failure undo the hold the user just set.
            report($e);
        }
    }

    /**
     * Kick off the AI Content Generator for this request's SKUs.
     *
     * Generation reads product images from Shopify, so only SKUs already live
     * there can be processed — for a brand-new product that means after upload.
     * Rather than failing on the rest, we generate for what exists and say
     * plainly how many were skipped and why.
     */
    public function generateAiContent(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        $data  = $request->validate([
            'scope'  => 'nullable|in:all,missing_description',
            'answer' => 'nullable|in:generate,skip',
        ]);

        $onlyBlank = ($data['scope'] ?? 'all') === 'missing_description';

        abort_if($productRequest->isClosed(), 403, 'This request is closed.');

        // Filling in the SKUs that have no copy is worth offering whatever the
        // request was raised with: "the brand team supplies the copy" is about
        // the ones they wrote, not the ten nobody has touched.
        if (!$onlyBlank && !$productRequest->use_ai_content) {
            return back()->withErrors(['ai' => 'This request is set to use content supplied by the brand team.']);
        }

        // Turning the offer down is an answer, and recording it is what lets
        // publishing say the copy was left as it was.
        if (($data['answer'] ?? null) === 'skip') {
            // Stamped on the SKUs so the offer does not come back for these —
            // but does come back for any that are mapped later.
            $blank = $productRequest->skusNeedingContent()->count();
            $productRequest->skusNeedingContent()->update(['content_skipped_at' => now()]);

            $productRequest->update([
                'ai_content_decision'   => 'skip',
                'ai_content_decided_at' => now(),
            ]);

            $this->workflow->log(
                request:     $productRequest,
                action:      'ai_content',
                description: "AI content skipped for {$blank} SKU(s) with no description",
                actor:       $user,
            );

            $this->workflow->autoAdvance($productRequest->refresh(), $user);

            return back()->with('success', "Left as it is. {$blank} SKU(s) stay without a description, and publishing will say so.");
        }

        // Ordered so generation runs in the order the SKUs were submitted, which
        // is what someone watching the progress bar expects to see.
        $target   = $onlyBlank
            ? $productRequest->skusNeedingContent()
            : $productRequest->draftSkusOnShopify();
        $eligible = $target->orderBy('id')->pluck('sku');
        $skipped  = $productRequest->total_skus - $eligible->count();

        if ($eligible->isEmpty()) {
            return back()->withErrors([
                'ai' => $onlyBlank
                    ? 'Every draft product on this request already has a description. Published products are left as they are.'
                    : 'None of these SKUs exist in Shopify yet. AI content is generated from the live product images, '
                      . 'so upload the products first (or re-run SKU validation if they are already there).',
            ]);
        }

        // Marked as under way, so a later run picks up only what arrived since.
        $productRequest->skus()->whereIn('sku', $eligible)->update(['content_started_at' => now()]);

        $productRequest->update([
            'ai_content_decision'   => 'generate',
            'ai_content_decided_at' => now(),
            // Asking for it IS choosing the generator. Without this the request
            // still read as "copy comes from the brand team", which hid the panel
            // showing the very generation that had just been started.
            'use_ai_content'        => true,
        ]);

        // Uppercased and deduped exactly as the AI Content Generator screen does,
        // so a request raised from here behaves identically.
        $skus = $eligible->map(fn ($sku) => strtoupper(trim($sku)))->filter()->unique()->values();

        $session = AiContentSession::create([
            'user_id'    => $user->id,
            'store_id'   => $productRequest->store_id,
            'input_type' => 'sku_list',
            'sku_raw'    => $skus->implode("\n"),
            // The job reads skus_json — sku_raw is only what the user typed. Without
            // this the job found no SKUs, did nothing, and reported itself ready:
            // "Status Ready, Progress 0/1" with no error anywhere.
            'skus_json'  => json_encode($skus->all()),
            'status'     => 'pending',
            'total_items'=> $skus->count(),
        ]);

        $productRequest->update(['ai_content_session_id' => $session->id]);

        GenerateAiContentJob::dispatch($session->id)->onQueue(Queues::AI);

        $handled = $productRequest->contentHandledCount() - $eligible->count();
        $why     = $onlyBlank
            ? "AI content generation started for the {$eligible->count()} SKU(s) with no description"
            : "AI content generation started for {$eligible->count()} SKU(s)";

        $this->workflow->log(
            request:     $productRequest,
            action:      'ai_content',
            description: $why,
            actor:       $user,
            remarks:     $onlyBlank
                ? "{$handled} SKU(s) left alone — their copy is already written or under way"
                : ($skipped > 0 ? "{$skipped} SKU(s) skipped — not in Shopify yet" : null),
        );

        return back()->with('success', $onlyBlank
            ? ($handled > 0
                ? "{$why}. The other {$handled} were left alone — their copy is already written or under way."
                : "{$why}.")
            : ($skipped > 0
                ? "{$why}. {$skipped} skipped — not in Shopify yet."
                : "{$why}."));
    }

    public function comment(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse|JsonResponse
    {
        $this->authorizeView($productRequest, $user);

        $data = $request->validate(['remarks' => 'required|string|max:2000', 'tab' => 'nullable|in:chat']);

        $entry = $this->workflow->log(
            request:     $productRequest,
            action:      'comment',
            description: 'Comment added',
            actor:       $user,
            remarks:     $data['remarks'],
        );

        $told = $this->notifyComment($productRequest, $data['remarks'], $user);

        // Writing in the conversation means having read it.
        $productRequest->markMessagesReadBy($user);

        // The Discussion tab sends this in the background and adds the bubble
        // itself, so the page never reloads under someone who is typing.
        if ($request->wantsJson()) {
            return response()->json($this->renderMessages($productRequest, collect([$entry->load('user')]), $user) + ['told' => $told]);
        }

        // Posted from the Discussion tab: land back in the conversation.
        $back = ($data['tab'] ?? null) === 'chat' ? back()->with('open_tab', 'chat') : back();

        return $back->with('success', $told > 0
            ? "Comment added. {$told} " . str('person')->plural($told) . ' notified.'
            : 'Comment added.');
    }

    /** Messages newer than `after`, as ready-made bubbles — what the open Discussion tab polls for. */
    public function messages(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): JsonResponse
    {
        $this->authorizeView($productRequest, $user);

        $rows = $productRequest->activities()->where('action', 'comment')
            ->where('id', '>', (int) $request->query('after', 0))
            ->with('user')->orderBy('id')->limit(100)->get();

        return response()->json($this->renderMessages($productRequest, $rows, $user));
    }

    /** The Discussion tab is open: everything up to now has been seen. */
    public function markMessagesRead(ProductRequest $productRequest, #[CurrentUser] User $user): \Illuminate\Http\Response
    {
        $this->authorizeView($productRequest, $user);

        $productRequest->markMessagesReadBy($user);

        return response()->noContent();
    }

    /** @return array{html:string, last_id:int|null, count:int} */
    private function renderMessages(ProductRequest $productRequest, $rows, User $user): array
    {
        $productRequest->loadMissing('currentAssignments');

        $roleOf = $productRequest->currentAssignments->mapWithKeys(
            fn ($a) => [$a->user_id => ProductRequest::ASSIGNMENT_ROLES[$a->role] ?? null]
        );

        return [
            'html'    => $rows->map(fn ($msg) => view('product-requests.partials.chat-message', [
                'msg' => $msg, 'request' => $productRequest, 'roleOf' => $roleOf,
            ])->render())->implode(''),
            'last_id' => $rows->max('id'),
            'count'   => $productRequest->activities()->where('action', 'comment')->count(),
        ];
    }

    public function cancel(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        abort_if($productRequest->isClosed(), 403, 'This request is already closed.');

        $data = $request->validate(['cancel_reason' => 'required|string|max:255']);

        $productRequest->update(['cancel_reason' => $data['cancel_reason']]);

        $this->workflow->transition(
            $productRequest,
            ProductRequest::CANCELLED,
            $user,
            $data['cancel_reason'],
        );

        return redirect()
            ->route('product-requests.show', $productRequest)
            ->with('success', 'Request cancelled.');
    }

    // ── Activity log ─────────────────────────────────────────────────────────

    public function activities(ProductRequest $productRequest, #[CurrentUser] User $user): View
    {
        $this->authorizeView($productRequest, $user);

        $activities = $productRequest->activities()->with('user')->paginate(50);

        return view('product-requests.activities', [
            'request'    => $productRequest,
            'activities' => $activities,
        ]);
    }

    // ── Attachments ──────────────────────────────────────────────────────────

    public function uploadAttachments(Request $request, ProductRequest $productRequest, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        if ($problem = $this->rejectedUpload($request, ['reference_images', 'content_sheet'])) {
            return back()->withErrors(['reference_images' => $problem]);
        }

        $maxKb     = min(10240, ProductRequestAttachment::maxUploadKb());
        $isContent = $request->input('kind') === ProductRequestAttachment::KIND_CONTENT;

        $request->validate($isContent ? [
            'content_sheet' => 'required|file|mimes:csv,txt,xlsx,xls|max:' . $maxKb,
        ] : [
            'reference_images'   => 'required|array|max:10',
            'reference_images.*' => 'file|mimes:jpg,jpeg,png,pdf|max:' . $maxKb,
        ]);

        $count = $isContent
            ? $this->storeAttachments($request, $productRequest, $user, 'content_sheet', ProductRequestAttachment::KIND_CONTENT)
            : $this->storeAttachments($request, $productRequest, $user);

        $this->workflow->log(
            request:     $productRequest,
            action:      'attachment_added',
            description: $isContent ? 'Content sheet uploaded' : "{$count} file(s) attached",
            actor:       $user,
        );

        return back()->with('success', $isContent ? 'Content sheet uploaded.' : "{$count} file(s) uploaded.");
    }

    public function downloadAttachment(ProductRequest $productRequest, ProductRequestAttachment $attachment, #[CurrentUser] User $user)
    {
        $this->authorizeView($productRequest, $user);

        abort_if($attachment->product_request_id !== $productRequest->id, 404);

        $path = storage_path("app/{$attachment->path}");
        abort_unless(is_file($path), 404, 'File no longer available.');

        return response()->download($path, $attachment->original_name);
    }

    public function destroyAttachment(ProductRequest $productRequest, ProductRequestAttachment $attachment, #[CurrentUser] User $user): RedirectResponse
    {
        $this->authorizeView($productRequest, $user);

        abort_if($attachment->product_request_id !== $productRequest->id, 404);

        $path = storage_path("app/{$attachment->path}");
        if (is_file($path)) {
            @unlink($path);
        }

        $name = $attachment->original_name;
        $attachment->delete();

        $this->workflow->log(
            request:     $productRequest,
            action:      'attachment_removed',
            description: "Attachment removed: {$name}",
            actor:       $user,
        );

        return back()->with('success', 'Attachment removed.');
    }

    // ── Notifications ────────────────────────────────────────────────────────

    /**
     * The reader's notifications, their own work first.
     *
     * Defaults to "mine": the messages that name this person. Team-wide status
     * changes and the copies that go to followers are still here under
     * "everything", but they are not what the page opens on.
     */
    public function notifications(Request $request, #[CurrentUser] User $user): View
    {
        $scope = $request->query('scope') === 'all' ? 'all' : 'mine';

        $notifications = ($scope === 'all' ? $user->notifications() : $user->ownNotifications())
            ->latest()
            ->paginate(30)
            ->withQueryString();

        return view('product-requests.notifications', [
            'notifications' => $notifications,
            'scope'         => $scope,
            'mineUnread'    => $user->unreadOwnNotifications()->count(),
            'allUnread'     => $user->unreadNotifications()->count(),
        ]);
    }

    /**
     * Unread count and the newest few, for the top bar to poll.
     *
     * Notifications arrive from queued jobs and hourly checks, so without this
     * the bell only updates when somebody happens to load a page.
     */
    public function notificationFeed(#[CurrentUser] User $user): JsonResponse
    {
        $unread = $user->unreadOwnNotifications()->latest()->limit(8)->get();

        return response()->json([
            'unread' => $unread->count(),
            'items'  => $unread->map(fn ($note) => [
                'id'      => $note->id,
                'kind'    => $note->data['kind'] ?? null,
                'title'   => $note->data['reference'] ?? 'Request',
                'body'    => trim(($note->data['brand'] ?? '') . ' · ' . ($note->data['status_label'] ?? ''), ' ·'),
                'url'     => !empty($note->data['request_id'])
                    ? route('product-requests.show', $note->data['request_id'])
                    : route('product-requests.notifications'),
            ])->values(),
        ]);
    }

    public function readNotifications(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        if ($id = $request->input('notification_id')) {
            $user->notifications()->where('id', $id)->update(['read_at' => now()]);
        } else {
            $user->unreadNotifications->markAsRead();
        }

        return back();
    }

    // ── Internals ────────────────────────────────────────────────────────────

    private function authorizeView(ProductRequest $productRequest, User $user): void
    {
        $visible = ProductRequest::query()
            ->visibleTo($user)
            ->whereKey($productRequest->getKey())
            ->exists();

        abort_unless($visible, 403, 'You do not have access to this request.');
    }

    /**
     * @param  string  $field  form field holding the upload(s)
     * @param  string  $kind   ProductRequestAttachment::KIND_*
     */
    private function storeAttachments(
        Request $request,
        ProductRequest $productRequest,
        User $user,
        string $field = 'reference_images',
        string $kind = ProductRequestAttachment::KIND_REFERENCE,
    ): int {
        if (!$request->hasFile($field)) {
            return 0;
        }

        $dir      = "product-requests/{$productRequest->id}";
        $absolute = storage_path("app/{$dir}");

        if (!is_dir($absolute)) {
            mkdir($absolute, 0755, true);
        }

        $files = $request->file($field);
        $files = is_array($files) ? $files : [$files];   // single-file fields too
        $count = 0;

        foreach ($files as $file) {
            $name = uniqid("{$kind}_", true) . '.' . $file->getClientOriginalExtension();

            ProductRequestAttachment::create([
                'product_request_id' => $productRequest->id,
                'user_id'            => $user->id,
                'kind'               => $kind,
                'original_name'      => $file->getClientOriginalName(),
                'path'               => "{$dir}/{$name}",
                'mime'               => $file->getMimeType(),
                'size'               => $file->getSize(),
                'created_at'         => now(),
            ]);

            $file->move($absolute, $name);
            $count++;
        }

        return $count;
    }

    /**
     * PHP silently discards a file larger than upload_max_filesize: it never
     * reaches hasFile(), a `nullable` rule passes, and the user is told nothing.
     * Catch that and say so, rather than saving a record with a missing file.
     *
     * @param  string[]  $fields
     */
    private function rejectedUpload(Request $request, array $fields): ?string
    {
        $limit = ProductRequestAttachment::maxUploadLabel();

        foreach ($fields as $field) {
            $files = $request->file($field);

            if ($files === null) {
                continue;
            }

            foreach (is_array($files) ? $files : [$files] as $file) {
                if ($file && !$file->isValid()) {
                    $reason = match ($file->getError()) {
                        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE =>
                            "is larger than this server accepts ({$limit} max). Please split or compress it.",
                        UPLOAD_ERR_PARTIAL   => 'was only partially uploaded. Please try again.',
                        UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE =>
                            'could not be saved on the server. Please contact an administrator.',
                        default              => 'could not be uploaded. Please try again.',
                    };

                    return "The file \"{$file->getClientOriginalName()}\" {$reason}";
                }
            }
        }

        return null;
    }

    private function parseSkus(Request $request): array
    {
        $skus = [];

        if ($request->hasFile('sku_csv')) {
            $column = $request->filled('sku_column') ? $request->integer('sku_column') : null;
            $skus   = $this->skusFromCsv($request->file('sku_csv'), $column);
        }

        if ($request->filled('skus')) {
            foreach (preg_split('/[\r\n,]+/', $request->input('skus')) as $line) {
                if ($sku = trim($line)) {
                    $skus[] = $sku;
                }
            }
        }

        return array_values(array_unique(array_filter($skus)));
    }

    /** Header names a SKU CSV may use for its SKU column, compared case-insensitively. */
    private const SKU_CSV_HEADERS = ['sku', 'item sku', 'variant sku'];

    /** Its copy column, most specific first. */
    private const COPY_CSV_HEADERS = ['long description', 'description'];

    /**
     * SKU => whether the uploaded CSV carries a description for it, or null
     * when the file has no description column. Set by skusFromCsv(), written
     * onto the SKUs by applyCsvCopy() once they exist.
     *
     * @var array<string, bool>|null
     */
    private ?array $csvCopy = null;

    /**
     * The columns of a SKU file, for the new-request form to ask which one
     * holds the SKUs when the file calls it something else — "Variant SKU",
     * "Item Code". Read by the same rules as the submit, so the column it
     * suggests is the one the submit would take on its own.
     */
    public function skuFileColumns(Request $request): JsonResponse
    {
        if ($problem = $this->rejectedUpload($request, ['sku_csv'])) {
            return response()->json(['message' => $problem], 422);
        }

        // Answered here: outside api/* a failed check would redirect, not explain.
        try {
            $request->validate(['sku_csv' => 'required|file|mimes:csv,txt,xlsx|max:20480'], [
                'sku_csv.mimes' => 'Please upload an Excel (.xlsx) or CSV file. An old .xls file can be saved as .xlsx from Excel.',
                'sku_csv.max'   => 'The file is over 20 MB. Please split it and upload it again.',
            ]);

            $rows = $this->skuFileRows($request->file('sku_csv'));
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->validator->errors()->first()], 422);
        }

        [$found, $hasHeader] = self::skuFileLayout($rows);
        $body = $hasHeader ? array_slice($rows, 1) : $rows;

        $width   = max(array_map('count', $rows));
        $columns = [];
        for ($i = 0; $i < $width; $i++) {
            $name   = $hasHeader ? trim(preg_replace('/\s+/', ' ', (string) ($rows[0][$i] ?? ''))) : '';
            $values = array_values(array_unique(array_filter(
                array_map(fn ($row) => trim((string) ($row[$i] ?? '')), $body),
                fn ($v) => $v !== '',
            )));

            $columns[] = [
                'label'  => $name !== '' ? $name : 'Column ' . self::columnLetter($i),
                'count'  => count($values),
                'sample' => array_slice($values, 0, 3),
            ];
        }

        if (!array_filter(array_column($columns, 'count'))) {
            return response()->json(['message' => 'There are no SKUs in the file. Please check it and upload it again.'], 422);
        }

        return response()->json([
            'columns' => $columns,
            // The SKU header's column, or the only one there is. Otherwise
            // nothing: the first column is too often a date or a barcode to
            // pick it for them.
            'column'  => $found ?? ($width === 1 ? 0 : null),
        ]);
    }

    /** 0 → "A", 25 → "Z", 26 → "AA", as Excel names them. */
    private static function columnLetter(int $index): string
    {
        $letter = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letter = chr(65 + ($n - 1) % 26) . $letter;
        }

        return $letter;
    }

    /**
     * Reads the SKUs from an Excel or CSV file: the column the person picked
     * on the form, else the "SKU" / "Item SKU" / "Variant SKU" column
     * wherever it sits, otherwise the first column.
     *
     * A CSV is read as CSV, not line by line: a Long Description often runs
     * over several lines inside quotes, and splitting on newlines would cut
     * those rows in half.
     *
     * @throws ValidationException
     */
    private function skusFromCsv(UploadedFile $file, ?int $column = null): array
    {
        $rows = $this->skuFileRows($file);

        $headers = array_map(fn ($h) => strtolower(preg_replace('/\s+/', ' ', trim((string) $h))), $rows[0]);

        [$found, $hasHeader] = self::skuFileLayout($rows);

        if ($column !== null && ($column < 0 || $column >= max(array_map('count', $rows)))) {
            throw ValidationException::withMessages([
                'sku_csv' => 'The SKU column picked is not in this file. Please upload it again and pick the column.',
            ]);
        }

        if ($hasHeader) {
            array_shift($rows);
        }

        $column ??= $found ?? 0;

        $copyColumn = null;
        foreach (self::COPY_CSV_HEADERS as $name) {
            if (($at = array_search($name, $headers, true)) !== false) {
                $copyColumn = $at;
                break;
            }
        }

        $skus = [];
        $copy = [];
        $last = null;
        foreach ($rows as $row) {
            $sku = trim((string) ($row[$column] ?? ''));
            $has = $copyColumn !== null && filled(trim(strip_tags((string) ($row[$copyColumn] ?? ''))));

            if ($sku !== '') {
                $skus[] = $sku;
                $last   = $sku;

                if ($copyColumn !== null) {
                    $copy[$sku] = ($copy[$sku] ?? false) || $has;   // a repeated SKU counts if any row has copy
                }
            } elseif ($has && $last !== null) {
                // Excel writes a long description's later paragraphs as rows of
                // their own with no SKU; they belong to the product above.
                $copy[$last] = true;
            }
        }

        if ($skus === []) {
            throw ValidationException::withMessages([
                'sku_csv' => 'There are no SKUs in the file. Please check it and upload it again.',
            ]);
        }

        $this->csvCopy = $copyColumn === null ? null : $copy;

        return $skus;
    }

    /**
     * The rows of a SKU file with blank ones dropped and Excel's BOM removed.
     *
     * @throws ValidationException
     */
    private function skuFileRows(UploadedFile $file): array
    {
        $rows = array_values(array_filter(
            $this->rowsOf($file),
            fn ($row) => trim(implode('', array_map('strval', $row)), " \t") !== '',
        ));

        if ($rows === []) {
            throw ValidationException::withMessages(['sku_csv' => 'The file is empty. Please check it and upload it again.']);
        }

        $rows[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($rows[0][0] ?? ''));   // Excel's BOM

        return $rows;
    }

    /**
     * [the column a SKU header names, or null; whether the first row is a header].
     *
     * Without a SKU header the first row is still taken for a header when any
     * cell of it reads like one — "Item Code", "Product ID", even beside a
     * heading typed as "AAA" — and for the first SKU when none does, so a bare
     * list of SKUs loses nothing.
     */
    private static function skuFileLayout(array $rows): array
    {
        $found = null;
        foreach ($rows[0] as $i => $header) {
            if (in_array(strtolower(preg_replace('/\s+/', ' ', trim((string) $header))), self::SKU_CSV_HEADERS, true)) {
                $found = $i;
                break;
            }
        }

        $worded = array_filter($rows[0], fn ($cell) => self::looksLikeHeader((string) $cell));

        return [$found, $found !== null || $worded !== []];
    }

    /**
     * A header names a column in words ("Item Code"); a SKU is a code
     * ("WOA122PAN00115"). Lowercase letters or a space give a header away.
     */
    private static function looksLikeHeader(string $cell): bool
    {
        return preg_match('/[a-z]|\s/', trim($cell)) === 1;
    }

    /**
     * Every row of an uploaded Excel or CSV file, cells as strings.
     *
     * @throws ValidationException
     */
    private function rowsOf(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if ($extension === 'xls') {
            throw ValidationException::withMessages([
                'sku_csv' => 'That is an old .xls file. Please save it as .xlsx (Excel Workbook) or CSV from Excel and upload it again.',
            ]);
        }

        if ($extension === 'xlsx') {
            try {
                return XlsxReader::rows($file->getRealPath());
            } catch (\RuntimeException $e) {
                throw ValidationException::withMessages([
                    'sku_csv' => "The Excel file could not be opened ({$e->getMessage()}). Please save it again as .xlsx or CSV and upload it.",
                ]);
            }
        }

        $handle = fopen($file->getRealPath(), 'r');
        $rows   = [];

        while ($handle && ($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }

        if ($handle) {
            fclose($handle);
        }

        return $rows;
    }

    /**
     * Record which SKUs the uploaded CSV already has a description for.
     *
     * The same answer the sheet check gives, so a request only offers to write
     * copy for the SKUs whose Description / Long Description cell was empty.
     * A file with no such column says nothing, and the sheet check still can.
     */
    private function applyCsvCopy(ProductRequest $productRequest): void
    {
        if ($this->csvCopy === null) {
            return;
        }

        foreach ([true, false] as $has) {
            $skus = array_keys(array_filter($this->csvCopy, fn ($v) => $v === $has));

            foreach (array_chunk($skus, 500) as $chunk) {
                $productRequest->skus()->whereIn('sku', $chunk)
                    ->update(['sheet_has_description' => $has, 'sheet_checked_at' => now()]);
            }
        }
    }
}
