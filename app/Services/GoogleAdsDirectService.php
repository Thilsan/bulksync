<?php

namespace App\Services;

use App\Models\Store;
use App\Support\OrdersSummary;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A store's Google Ads card built from Google Ads' own figures, as posted by
 * the Google Ads Script to google_ads_daily, instead of GA4's.
 *
 * GA4's API credits a sale only to the visit that came from the ad click.
 * Google Ads also credits a later return visit, another device, or a view of
 * a Display or PMax ad, which is the figure the team reads in Google Ads, so
 * a store whose account is synced shows these.
 *
 * Rows come out in the same shape as GoogleAdsViaGa4Service's 'ok' rows, so
 * the combined totals and the view take either without knowing which.
 */
class GoogleAdsDirectService
{
    /** How many campaigns fit on a card, as on the GA4 card. */
    private const TOP_CAMPAIGNS = 10;

    /**
     * @param  Collection<int, Store>  $stores
     * @return array<int, array|null>  store id => card row, or null when nothing has been synced for it
     */
    public function forStores(Collection $stores, Carbon $from, Carbon $to, bool $compare = true): array
    {
        $ids = $stores->mapWithKeys(fn (Store $s) => [
            $s->id => $s->google_ads_customer_id ? preg_replace('/\D/', '', $s->google_ads_customer_id) : null,
        ])->filter()->all();

        $out = $stores->mapWithKeys(fn (Store $s) => [$s->id => null])->all();

        if ($ids === []) {
            return $out;
        }

        $customers = array_values(array_unique($ids));

        // What each account has ever sent: its currency, how far back its
        // history reaches, and when it last synced.
        $accounts = DB::table('google_ads_daily')
            ->whereIn('customer_id', $customers)
            ->groupBy('customer_id')
            ->selectRaw('customer_id, MAX(currency) AS currency, MIN(date) AS first_date, MAX(synced_at) AS synced_at')
            ->get()
            ->keyBy('customer_id');

        [$prevFrom, $prevTo] = GoogleAdsViaGa4Service::previousRange($from, $to);

        $current  = $this->totals($customers, $from, $to);
        $previous = $compare ? $this->totals($customers, $prevFrom, $prevTo) : collect();
        $campaigns = $this->campaigns($customers, $from, $to);
        $trend     = $this->trend($customers, $from, $to);

        foreach ($stores as $store) {
            $id      = $ids[$store->id] ?? null;
            $account = $id ? $accounts->get($id) : null;

            if (! $account) {
                continue;
            }

            $rate = config('services.google_ads.to_qar.' . $account->currency);

            // An account in a currency with no rate cannot be put in QAR
            // beside the others; its card stays on GA4.
            if ($rate === null) {
                continue;
            }

            $rate = (float) $rate;
            $cur  = $this->ratios($this->row($current->get($id), $rate));

            // Only compare when the account's history reaches back over the
            // whole previous period. A partly synced period would show as a
            // fall or a rise that never happened.
            $prev = $compare && $account->first_date <= $prevFrom->toDateString()
                ? $this->ratios($this->row($previous->get($id), $rate))
                : null;

            $out[$store->id] = [
                'store'     => $store->name,
                'store_id'  => $store->id,
                'currency'  => GoogleAdsViaGa4Service::CURRENCY,
                'source'    => 'google_ads',
                'status'    => 'ok',
                'current'   => $cur,
                'previous'  => $prev,
                'deltas'    => $this->deltas($cur, $prev),
                'campaigns' => $this->campaignRows($campaigns->get($id, collect()), $rate),
                'trend'     => $this->trendPoints($trend->get($id, collect()), $rate, $from, $to),
                'synced_at' => $account->synced_at ? Carbon::parse($account->synced_at) : null,
                'account_currency' => $account->currency,
                'rate'      => $rate,
            ];
        }

        return $out;
    }

    private function totals(array $customers, Carbon $from, Carbon $to): Collection
    {
        return DB::table('google_ads_daily')
            ->whereIn('customer_id', $customers)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('customer_id')
            ->selectRaw('customer_id, SUM(cost) AS cost, SUM(clicks) AS clicks, SUM(impressions) AS impressions,
                SUM(conversions) AS conversions, SUM(conversions_value) AS conversions_value')
            ->get()
            ->keyBy('customer_id');
    }

    private function campaigns(array $customers, Carbon $from, Carbon $to): Collection
    {
        return DB::table('google_ads_daily')
            ->whereIn('customer_id', $customers)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('customer_id', 'campaign_id')
            ->selectRaw('customer_id, campaign_id, MAX(campaign_name) AS campaign_name, SUM(cost) AS cost,
                SUM(clicks) AS clicks, SUM(conversions) AS conversions, SUM(conversions_value) AS conversions_value')
            ->get()
            ->groupBy('customer_id');
    }

    private function trend(array $customers, Carbon $from, Carbon $to): Collection
    {
        return DB::table('google_ads_daily')
            ->whereIn('customer_id', $customers)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('customer_id', 'date')
            ->selectRaw('customer_id, date, SUM(cost) AS cost, SUM(conversions_value) AS conversions_value')
            ->get()
            ->groupBy('customer_id');
    }

    /** One period's figures in QAR; a period with nothing in it is all zeros. */
    private function row(?object $t, float $rate): array
    {
        return [
            'cost'        => (float) ($t->cost ?? 0) * $rate,
            'clicks'      => (int) ($t->clicks ?? 0),
            'impressions' => (int) ($t->impressions ?? 0),
            'conversions' => (float) ($t->conversions ?? 0),
            'revenue'     => (float) ($t->conversions_value ?? 0) * $rate,
        ];
    }

    private function ratios(array $row): array
    {
        return $row + [
            'cpc'  => $row['clicks'] > 0 ? $row['cost'] / $row['clicks'] : null,
            'roas' => $row['cost'] > 0 ? $row['revenue'] / $row['cost'] : null,
        ];
    }

    private function deltas(array $current, ?array $previous): array
    {
        $d = fn (string $k) => OrdersSummary::delta(
            $current[$k] === null ? null : (float) $current[$k],
            $previous && $previous[$k] !== null ? (float) $previous[$k] : null,
        );

        return [
            'cost'    => $d('cost'),
            'clicks'  => $d('clicks'),
            'cpc'     => $d('cpc'),
            'roas'    => $d('roas'),
            'revenue' => $d('revenue'),
        ];
    }

    private function campaignRows(Collection $campaigns, float $rate): array
    {
        return $campaigns
            ->sortByDesc(fn ($c) => (float) $c->cost)
            ->take(self::TOP_CAMPAIGNS)
            ->map(fn ($c) => [
                'name'        => trim((string) $c->campaign_name) ?: 'Unknown',
                'cost'        => (float) $c->cost * $rate,
                'clicks'      => (int) $c->clicks,
                'conversions' => (float) $c->conversions,
                'revenue'     => (float) $c->conversions_value * $rate,
            ])
            ->values()
            ->all();
    }

    /**
     * Cost and value per day, or per month for a long range, with the
     * buckets that had nothing filled in as zero, as on the GA4 card.
     */
    private function trendPoints(Collection $days, float $rate, Carbon $from, Carbon $to): array
    {
        $monthly = GoogleAdsViaGa4Service::trendDimension($from, $to) === 'yearMonth';

        $found = [];
        foreach ($days as $d) {
            $key = Carbon::parse($d->date)->format($monthly ? 'Ym' : 'Ymd');
            $found[$key] ??= [0.0, 0.0];
            $found[$key][0] += (float) $d->cost * $rate;
            $found[$key][1] += (float) $d->conversions_value * $rate;
        }

        $points = [];
        $cursor = $monthly ? $from->copy()->startOfMonth() : $from->copy()->startOfDay();

        while ($cursor->lte($to)) {
            $key = $cursor->format($monthly ? 'Ym' : 'Ymd');

            $points[] = [
                'key'     => $key,
                'label'   => $cursor->format($monthly ? 'M Y' : 'd M'),
                'cost'    => $found[$key][0] ?? 0.0,
                'revenue' => $found[$key][1] ?? 0.0,
            ];

            $monthly ? $cursor->addMonthNoOverflow() : $cursor->addDay();
        }

        return $points;
    }
}
