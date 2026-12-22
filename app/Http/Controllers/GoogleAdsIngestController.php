<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Receives one Google Ads account's campaign figures for a date window, as
 * posted by the Google Ads Script in resources/google-ads/sync-script.js.
 *
 * The window is replaced, not merged: every row the account has for those
 * days is deleted and the posted rows put in their place. Ads keeps restating
 * conversions for weeks after a click, and a campaign renamed or with nothing
 * on a day must not leave yesterday's answer behind.
 */
class GoogleAdsIngestController extends Controller
{
    /** Longest window one post may replace; the script sends a month at a time. */
    private const MAX_DAYS = 62;

    private const MAX_ROWS = 20000;

    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('services.google_ads.ingest_secret');

        if ($secret === '') {
            return response()->json(['error' => 'Ingest is not configured on this server.'], 503);
        }

        if (! hash_equals($secret, (string) $request->bearerToken())) {
            return response()->json(['error' => 'Unauthorized.'], 401);
        }

        $data = $request->validate([
            'customer_id'              => ['required', 'string', 'regex:/^\d{3}-?\d{3}-?\d{4}$/'],
            'currency'                 => ['required', 'string', 'size:3'],
            'from'                     => ['required', 'date_format:Y-m-d'],
            'to'                       => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'rows'                     => ['present', 'array', 'max:' . self::MAX_ROWS],
            'rows.*.date'              => ['required', 'date_format:Y-m-d'],
            'rows.*.campaign_id'       => ['required', 'string', 'max:30'],
            'rows.*.campaign_name'     => ['required', 'string', 'max:255'],
            'rows.*.cost'              => ['required', 'numeric', 'min:0'],
            'rows.*.clicks'            => ['required', 'integer', 'min:0'],
            'rows.*.impressions'       => ['required', 'integer', 'min:0'],
            'rows.*.conversions'       => ['required', 'numeric', 'min:0'],
            'rows.*.conversions_value' => ['required', 'numeric', 'min:0'],
        ]);

        $from = Carbon::parse($data['from']);
        $to   = Carbon::parse($data['to']);

        if ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
            return response()->json(['error' => 'A window may cover at most ' . self::MAX_DAYS . ' days.'], 422);
        }

        $customer = preg_replace('/\D/', '', $data['customer_id']);
        $currency = strtoupper($data['currency']);
        $now      = now();

        $rows = [];
        foreach ($data['rows'] as $r) {
            // A row outside the window would survive the next replace of its
            // own day's window only by accident; refuse it here instead.
            if ($r['date'] < $data['from'] || $r['date'] > $data['to']) {
                return response()->json(['error' => "Row dated {$r['date']} is outside {$data['from']}..{$data['to']}."], 422);
            }

            // GAQL gives one row per campaign and day already; summing guards
            // against a script that splits a day further.
            $key = $r['campaign_id'] . '|' . $r['date'];
            $rows[$key] ??= [
                'customer_id'       => $customer,
                'campaign_id'       => $r['campaign_id'],
                'campaign_name'     => $r['campaign_name'],
                'date'              => $r['date'],
                'currency'          => $currency,
                'cost'              => 0.0,
                'clicks'            => 0,
                'impressions'       => 0,
                'conversions'       => 0.0,
                'conversions_value' => 0.0,
                'synced_at'         => $now,
            ];
            $rows[$key]['cost']              += (float) $r['cost'];
            $rows[$key]['clicks']            += (int) $r['clicks'];
            $rows[$key]['impressions']       += (int) $r['impressions'];
            $rows[$key]['conversions']       += (float) $r['conversions'];
            $rows[$key]['conversions_value'] += (float) $r['conversions_value'];
        }

        DB::transaction(function () use ($customer, $data, $rows) {
            DB::table('google_ads_daily')
                ->where('customer_id', $customer)
                ->whereBetween('date', [$data['from'], $data['to']])
                ->delete();

            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                DB::table('google_ads_daily')->insert($chunk);
            }
        });

        return response()->json(['ok' => true, 'customer_id' => $customer, 'rows' => \count($rows)]);
    }
}
