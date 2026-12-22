<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Google Ads' own figures for a store, as its Ads account reports them, from
 * what the Google Ads Script has posted to google_ads_daily.
 *
 * These sit beside the GA4 figures rather than replacing them. GA4 credits a
 * sale only to the visit that came from the ad click; Google Ads also credits
 * a later return visit, another device, or a view of a Display or PMax ad.
 * Both are true, and management wants to see both.
 */
class GoogleAdsDirectService
{
    /**
     * @param  array<int, string|null>  $customerIds  store id => Ads customer id
     * @return array<int, array|null>  store id => figures, or null when nothing has been synced
     */
    public function forStores(array $customerIds, Carbon $from, Carbon $to): array
    {
        $wanted = array_filter(array_map(fn ($id) => $id ? preg_replace('/\D/', '', $id) : null, $customerIds));

        if ($wanted === []) {
            return array_fill_keys(array_keys($customerIds), null);
        }

        $rows = DB::table('google_ads_daily')
            ->whereIn('customer_id', array_unique($wanted))
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('customer_id', 'campaign_id', 'currency')
            ->selectRaw('customer_id, campaign_id, currency, MAX(campaign_name) AS campaign_name,
                SUM(cost) AS cost, SUM(clicks) AS clicks, SUM(conversions) AS conversions,
                SUM(conversions_value) AS conversions_value')
            ->get()
            ->groupBy('customer_id');

        // Whether the account has ever been synced, so "nothing in this
        // range" can be told apart from "the script has never run".
        $synced = DB::table('google_ads_daily')
            ->whereIn('customer_id', array_unique($wanted))
            ->groupBy('customer_id')
            ->selectRaw('customer_id, MAX(synced_at) AS synced_at')
            ->pluck('synced_at', 'customer_id');

        $out = [];
        foreach ($customerIds as $storeId => $raw) {
            $id = $wanted[$storeId] ?? null;
            $out[$storeId] = $id && isset($synced[$id])
                ? $this->shape($rows->get($id, collect()), $synced[$id])
                : null;
        }

        return $out;
    }

    private function shape($campaigns, ?string $syncedAt): array
    {
        $currency = $campaigns->first()->currency ?? 'QAR';
        $rate     = config('services.google_ads.to_qar.' . $currency);

        $cost  = (float) $campaigns->sum('cost');
        $value = (float) $campaigns->sum('conversions_value');

        $byName = [];
        foreach ($campaigns as $c) {
            $name = trim((string) $c->campaign_name);
            $byName[$name] ??= ['conversions' => 0.0, 'value' => 0.0];
            $byName[$name]['conversions'] += (float) $c->conversions;
            $byName[$name]['value']       += (float) $c->conversions_value;
        }

        return [
            'currency'    => $currency,
            // Null when there is no rate for the account's currency: the
            // view then shows the amount in that currency instead.
            'rate'        => $rate === null ? null : (float) $rate,
            'cost'        => $cost,
            'conversions' => (float) $campaigns->sum('conversions'),
            'value'       => $value,
            // A ratio of two amounts in the same currency needs no rate.
            'roas'        => $cost > 0 ? $value / $cost : null,
            'campaigns'   => $byName,
            'synced_at'   => $syncedAt ? Carbon::parse($syncedAt) : null,
        ];
    }
}
