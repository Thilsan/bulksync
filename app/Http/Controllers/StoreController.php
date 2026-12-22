<?php

namespace App\Http\Controllers;

use App\Models\ProductRequest;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductRequestWorkflow;
use App\Services\ShopifyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StoreController extends Controller
{
    public function __construct(
        private readonly ProductRequestWorkflow $workflow,
    ) {}

    public function index(): View
    {
        $user          = auth()->user();
        $activeStoreId = Store::getActive()?->id;

        // Whatever this person has active sits on top — that is theirs alone,
        // so the ordering cannot come from the database.
        $stores = Store::accessibleBy($user)->orderBy('name')->get()
            ->sortByDesc(fn (Store $store) => $store->id === $activeStoreId)
            ->values();

        return view('stores.index', compact('stores', 'activeStoreId'));
    }

    /**
     * The GA4 property id is all digits. The measurement id (G-XXXXXXX) sits
     * beside it in the Google Analytics admin and is the one people copy by
     * mistake — taking it would leave a store looking configured while every
     * report it answers is empty, so it is refused here with a message that
     * names the difference.
     */
    private const GA4_RULES = ['nullable', 'string', 'regex:/^\d{4,20}$/'];

    /** A Google Ads customer ID, as Ads shows it (356-965-6167) or as bare digits. */
    private const ADS_RULES = ['nullable', 'string', 'regex:/^\s*\d{3}-?\d{3}-?\d{4}\s*$/'];

    private const GA4_MESSAGES = [
        'google_ads_customer_id.regex' => 'The Google Ads customer ID is ten digits, shown at the top of Google Ads as 123-456-7890.',
        'ga4_property_id.regex' => 'The GA4 property ID is all digits (e.g. 123456789). A measurement ID like G-AB12CD34EF is a different thing and will not work here.',
        'gsc_site_url.regex'    => 'Search Console site URLs come in two shapes: a domain property is "sc-domain:example.com", and a URL-prefix property is the full address with its trailing slash, e.g. "https://example.com/". Copy it exactly as Search Console shows it.',
    ];

    /**
     * Search Console will only answer for a site string it issued itself, in
     * one of its own two shapes. Anything else leaves a store looking connected
     * while every query it makes returns a 403.
     */
    private const GSC_RULES = ['nullable', 'string', 'max:255', 'regex:/^(sc-domain:[a-z0-9.-]+|https?:\/\/[^\s]+\/)$/i'];

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name'                  => ['required', 'string', 'max:255'],
            'shopify_domain'        => ['required', 'string', 'max:255'],
            'shopify_client_id'     => ['nullable', 'string', 'max:255'],
            'shopify_client_secret' => ['nullable', 'string', 'max:500'],
            'shopify_access_token'  => ['nullable', 'string', 'max:500'],
            'ga4_property_id'       => self::GA4_RULES,
            'google_ads_customer_id' => self::ADS_RULES,
            'gsc_site_url'          => self::GSC_RULES,
            'requires_sku_mapping'  => ['nullable', 'boolean'],
        ], self::GA4_MESSAGES);

        $validated['requires_sku_mapping'] = $request->boolean('requires_sku_mapping');
        $validated['google_ads_customer_id'] = self::adsCustomerId($validated['google_ads_customer_id'] ?? null);

        $user = auth()->user();

        $store = Store::create(array_merge($validated, ['user_id' => $user->id]));

        // Nothing picked yet — start them off in the store they just added.
        if (!$user->active_store_id) {
            $user->forceFill(['active_store_id' => $store->id])->save();
        }

        return back()->with('success', "Store \"{$store->name}\" added.");
    }

    public function update(Request $request, Store $store): RedirectResponse
    {
        $validated = $request->validate([
            'name'                  => ['required', 'string', 'max:255'],
            'shopify_domain'        => ['required', 'string', 'max:255'],
            'shopify_client_id'     => ['nullable', 'string', 'max:255'],
            'shopify_client_secret' => ['nullable', 'string', 'max:500'],
            'shopify_access_token'  => ['nullable', 'string', 'max:500'],
            'ga4_property_id'       => self::GA4_RULES,
            'google_ads_customer_id' => self::ADS_RULES,
            'gsc_site_url'          => self::GSC_RULES,
            'requires_sku_mapping'  => ['nullable', 'boolean'],
        ], self::GA4_MESSAGES);

        $validated['requires_sku_mapping'] = $request->boolean('requires_sku_mapping');

        // An emptied box means "this website has no GA4 property", not "leave
        // whatever was there" — otherwise one can never be cleared. A request
        // that never carried the field at all is a different thing again, and
        // validate() simply omits it, so it is read defensively.
        $validated['ga4_property_id'] = ($validated['ga4_property_id'] ?? null) ?: null;
        $validated['gsc_site_url']    = ($validated['gsc_site_url'] ?? null) ?: null;
        $validated['google_ads_customer_id'] = self::adsCustomerId($validated['google_ads_customer_id'] ?? null);

        $mappingChanged = $store->requires_sku_mapping !== $validated['requires_sku_mapping'];

        $store->update($validated);

        $message = "Store \"{$store->name}\" updated.";

        // The tick is the only thing that decides whether this website's requests
        // wait on Cegid, so flipping it has to reach the requests already open —
        // otherwise they keep the stage they were given under the old setting.
        if ($mappingChanged) {
            $moved = $this->reconcileOpenRequests($store);

            if ($moved > 0) {
                $message .= " {$moved} open request(s) re-checked against the new mapping setting.";
            }
        }

        return back()->with('success', $message);
    }

    /** Stored as bare digits, so it compares with what the sync script posts. */
    private static function adsCustomerId(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        return $digits === '' ? null : $digits;
    }

    /**
     * Re-runs the mapping decision for this website's open requests after the
     * Cegid tick changed. Notifications are suppressed: one admin toggle is not
     * hundreds of individual status-change emails, and the activity log on each
     * request still records the move.
     *
     * @return int how many requests actually changed stage
     */
    private function reconcileOpenRequests(Store $store): int
    {
        $moved = 0;

        ProductRequest::where('store_id', $store->id)
            ->whereIn('status', [ProductRequest::SUBMITTED, ProductRequest::WAITING_MAPPING, ProductRequest::SKU_VERIFIED])
            ->with('store')
            ->chunkById(200, function ($requests) use (&$moved) {
                foreach ($requests as $productRequest) {
                    $before = $productRequest->status;

                    $this->workflow->reconcileMapping($productRequest, auth()->user(), notify: false);

                    if ($productRequest->status !== $before) {
                        $moved++;
                    }
                }
            });

        return $moved;
    }

    public function destroy(Store $store): RedirectResponse
    {
        // Anyone sitting in this store falls back to their first store instead
        // of pointing at a row that is about to disappear.
        User::where('active_store_id', $store->id)->update(['active_store_id' => null]);

        $name = $store->name;
        $store->delete();

        return back()->with('success', "Store \"{$name}\" removed.");
    }

    public function switch(Store $store): RedirectResponse
    {
        abort_unless(Store::switchTo($store->id), 403);

        return back()->with('success', "Switched to \"{$store->name}\".");
    }

    public function test(Store $store): JsonResponse
    {
        $ok = (new ShopifyService($store))->testConnection();

        return response()->json([
            'ok'      => $ok,
            'message' => $ok ? 'Connected!' : 'Connection failed. Check domain and access token.',
        ]);
    }
}
