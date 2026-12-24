<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Everything the orders endpoint reports faithfully and no dashboard should
 * render raw.
 *
 * Six years of accumulated production data arrives exactly as it was typed:
 * the same payment method spelled four ways by four storefronts, quiet days
 * missing from the time series rather than sitting at zero, revenue counted
 * gross across cancelled orders, and twenty-three platforms of wildly
 * different size. None of that is the endpoint being wrong — it is the shape
 * the data actually has, and this is where it becomes readable.
 *
 * Pure functions on arrays, so every rule here is testable without a request.
 */
class OrdersSummary
{
    /**
     * The same payment method, spelled by different storefronts and eras.
     *
     * Card-on-delivery is deliberately not folded into cash-on-delivery. Both
     * are paid at the door, but one is a card terminal and the other is notes
     * in a hand — merging them would misreport how customers actually pay.
     *
     * Two vocabularies arrive here. The delivery app's final payment method,
     * written when an order is fulfilled (`online` is a MyFatoorah link,
     * `card` the card machine), and, where that is still empty, the gateway
     * the customer chose at checkout: Shopify's own names, such as "Split in 4
     * interest-free payments with PayLater". Each gateway sits under the
     * final method it becomes, so MyFatoorah and Tap are Online: an order
     * does not move to a different row when a driver later records it.
     *
     * Keys are matched after normalise(), which ignores case, the
     * non-breaking space Shopify leaves on some names and a trailing full
     * stop, so one name spelled with and without those is still one key.
     *
     * Anything not listed keeps its own value: the raw list grows whenever a
     * storefront invents a spelling, and a method silently vanishing from the
     * chart is worse than one with an ugly name.
     */
    public const PAYMENT_LABELS = [
        'cod'                                              => 'Cash on Delivery',
        'cash on delivery (cod)'                           => 'Cash on Delivery',
        'cash_on_delivery'                                 => 'Cash on Delivery',
        'cashondelivery'                                   => 'Cash on Delivery',
        'payment with credit/debit card upon delivery'     => 'Card on Delivery',
        'online'                                           => 'Online',
        'myfatoorah'                                       => 'Online',
        'myfatoorah_v2'                                    => 'Online',
        'tap'                                              => 'Online',
        'tap payments'                                     => 'Online',
        'paylater'                                         => 'PayLater',
        'split in 4 interest-free payments with paylater'  => 'PayLater',
        'card'                                             => 'Card',
        'mpgs_hostedcheckout'                              => 'Card',
        'tns_hosted'                                       => 'Card',
        'qpay'                                             => 'Card',
        'credit'                                           => 'Card',
        // Plain "cash" is the driver being paid too, as the team confirmed.
        'cash'                                             => 'Cash on Delivery',
        // So is "paid": the team counts it as cash on delivery.
        'paid'                                             => 'Cash on Delivery',
        'store'                                            => 'Paid in Store',
        'split'                                            => 'Split Payment',
        'pending'                                          => 'Payment Pending',
        'manual'                                           => 'Manual',
        'unknown'                                          => 'Not recorded',
    ];

    /**
     * What each storefront is called, as against what its database column is
     * called. `billjumlamerchant` and `outoftheblue` are schema, not names.
     *
     * Anything not listed keeps a capitalised version of its slug — new
     * storefronts are auto-discovered, so this map will always be a step
     * behind, and a shop appearing as "Newshop" is fine where one appearing
     * as nothing would not be. The slug stays on the row as a tooltip, so a
     * wrong guess here is visible rather than misleading.
     */
    public const PLATFORM_NAMES = [
        'americantourister' => 'American Tourister',
        'billjumla'         => 'Billjumla',
        'billjumlamerchant' => 'Billjumla Merchant',
        'bluesalon'         => 'Bluesalon',
        'colehaan'          => 'Cole Haan',
        'faceshop'          => 'Face Shop',
        'fifa'              => 'FIFA',
        'goldgourmet'       => 'Gold Gourmet',
        'outoftheblue'      => 'Out of the Blue',
        'oryxtec'           => 'Oryxtec',
        'parigallery'       => 'Pari Gallery',
        'qataroutlet'       => 'Qatar Outlet',
        'secretnotes'       => 'Secret Notes',
        'toys4me'           => 'Toys4me',
        'wcmq'              => 'WCMQ',
    ];

    /**
     * Store-row spellings that normalising alone does not turn into the
     * platform slug. Nothing links a Store to a platform, so the cancelled
     * orders card has to recognise one from the other by name.
     */
    public const PLATFORM_ALIASES = [
        'parigallery' => ['parisgallery'],
    ];

    /**
     * Whether a Store row (by its name or Shopify domain) is this platform.
     * Both sides are reduced to bare letters and digits with any web suffix
     * dropped, so "Toys4me.com" and "toys4me" are the same shop.
     */
    public static function storeIsPlatform(string $name, ?string $domain, string $slug): bool
    {
        $norm = fn (?string $v) => preg_replace('/[^a-z0-9]/', '', preg_replace(
            '/(\.myshopify\.com|\.com|\.qa)$/', '', preg_replace('/^www\./', '', Str::lower(trim((string) $v)))
        ));

        $wanted = [$norm($slug), ...array_map($norm, self::PLATFORM_ALIASES[$slug] ?? [])];

        return \in_array($norm($name), $wanted, true)
            || ($domain !== null && $domain !== '' && \in_array($norm($domain), $wanted, true));
    }

    /**
     * Which platform a Store row is, or null. An exact match (see
     * storeIsPlatform) wins; failing that, the longest platform slug that its
     * name or domain contains, so "Samsonite Website", "thefaceshopqatar.com"
     * and "Shoptriumph.qa" are found, and "Billjumla Merchant" is the merchant
     * store rather than Billjumla.
     *
     * @param  list<string>  $slugs  platforms known besides the named ones
     */
    public static function platformFor(string $name, ?string $domain, array $slugs = []): ?string
    {
        $candidates = array_values(array_unique([...array_keys(self::PLATFORM_NAMES), ...array_keys(self::PLATFORM_ALIASES), ...$slugs]));

        foreach ($candidates as $slug) {
            if (self::storeIsPlatform($name, $domain, $slug)) {
                return $slug;
            }
        }

        $norm = fn (?string $v) => preg_replace('/[^a-z0-9]/', '', preg_replace(
            '/(\.myshopify\.com|\.com|\.qa)$/', '', preg_replace('/^www\./', '', Str::lower(trim((string) $v)))
        ));
        $haystacks = array_filter([$norm($name), $norm($domain)]);

        $best = null;
        foreach ($candidates as $slug) {
            foreach ([$slug, ...(self::PLATFORM_ALIASES[$slug] ?? [])] as $spelling) {
                $needle = $norm($spelling);
                if (\strlen($needle) < 4) {
                    continue;
                }
                foreach ($haystacks as $h) {
                    if (str_contains($h, $needle) && ($best === null || \strlen($needle) > $best[1])) {
                        $best = [$slug, \strlen($needle)];
                    }
                }
            }
        }

        return $best[0] ?? null;
    }

    /**
     * The one name a store goes by on the dashboard: its platform's name when
     * it can be matched to one, so a store reads the same on every tab, and
     * its own name otherwise.
     *
     * @param  list<string>  $slugs
     */
    public static function storeName(string $name, ?string $domain = null, array $slugs = []): string
    {
        $slug = self::platformFor($name, $domain, $slugs);

        return $slug === null ? $name : self::platform($slug);
    }

    /**
     * The delivery system's cancelled orders, each joined to its Shopify
     * cancellation where one exists.
     *
     * The delivery list decides which orders appear, so the card and the
     * Cancelled tile count the same orders. Shopify only adds what the
     * delivery system never recorded: the reason and the staff note. An order Shopify never cancelled, or one entered by hand,
     * still appears, with the delivery system's status as its reason.
     *
     * Order numbers are compared without a leading # or punctuation, and
     * then by their digits alone, within the same platform — the two systems
     * need not spell "BS32011" the same way.
     *
     * @param  list<array>  $shopify   rows from OrderCancellationsService, each with a 'store'
     * @param  list<array>  $delivery  rows from the endpoint's cancelled_orders
     */
    public static function reconcile(array $shopify, array $delivery): array
    {
        $norm   = fn ($v) => preg_replace('/[^A-Z0-9]/', '', Str::upper((string) $v));
        $digits = fn ($v) => preg_replace('/\D/', '', (string) $v);
        $rows   = [];

        foreach ($delivery as $order) {
            $platform = (string) ($order['platform'] ?? '');
            $number   = (string) ($order['order_number'] ?? '');
            $status   = (string) ($order['status'] ?? 'Cancelled');

            $isHere = fn ($s) => self::platformFor((string) $s['store'], null, [$platform]) === $platform;
            $match = collect($shopify)->first(fn ($s) => $isHere($s) && $norm($s['number']) === $norm($number))
                ?? collect($shopify)->first(fn ($s) => $isHere($s) && $digits($number) !== '' && $digits($s['number']) === $digits($number));

            $rows[] = $match
                ? ['store' => self::platform($platform)] + $match + ['status' => $status, 'in_shopify' => true]
                : [
                    'id'            => $platform . ':' . $number,
                    'number'        => $number,
                    'store'         => self::platform($platform),
                    'reason'        => null,
                    'reason_label'  => $status,
                    'staff_note'    => null,
                    'cancelled_at'  => $order['cancelled_at'] ?? null,
                    'total'         => (float) ($order['total'] ?? 0),
                    'currency'      => $order['currency'] ?? null,
                    'url'           => null,
                    'status'        => $status,
                    'in_shopify'    => false,
                ];
        }

        usort($rows, fn ($a, $b) => strcmp((string) $b['cancelled_at'], (string) $a['cancelled_at']));

        return $rows;
    }

    /** The readable name for a storefront slug. */
    public static function platform(string $slug): string
    {
        return self::PLATFORM_NAMES[$slug] ?? Str::title(str_replace(['_', '-'], ' ', $slug));
    }

    /**
     * Two legacy spellings of one idea. Kept separate everywhere in the data,
     * shown as one thing, because nobody in the business thinks of them as two
     * different ways to receive a parcel.
     */
    public const SHIPPING_LABELS = [
        'local_delivery' => 'Local delivery',
        'delivery'       => 'Local delivery',
        'pickup'         => 'Pickup',
        'intl_shipping'  => 'International',
        'unknown'        => 'Not recorded',
    ];

    /**
     * Where an order sits, by status id.
     *
     * Twenty-odd raw statuses is a list nobody reads; three is a sentence.
     * The names are the ones the business uses for them, so a figure here can
     * be quoted in a meeting without translation:
     *
     *   - **Processing** is everything still in play, and that deliberately
     *     includes "Returned to Delivery Hub & Hold" — a parcel back at the
     *     hub can go out again, so writing it off beside a cancellation
     *     overstates what has actually been lost.
     *   - **Cancelled** takes cancelled, failed and returned together. They
     *     are different rows upstream and the same news to whoever is reading
     *     the screen: the order is not happening.
     */
    public const OUTCOMES = [
        'completed'  => ['label' => 'Completed',  'ids' => [3, 4, 10],                        'tone' => 'emerald'],
        'processing' => ['label' => 'Processing', 'ids' => [0, 1, 2, 5, 7, 11, 12, 14, 15, 16], 'tone' => 'sky'],
        'cancelled'  => ['label' => 'Cancelled',  'ids' => [6, 8, 17],                        'tone' => 'rose'],
    ];

    /**
     * How many orders are in each outcome, every one of them present.
     *
     * Unlike outcomes() this does not drop the empty ones: these feed the
     * headline tiles, and a tile that disappears when nothing was cancelled
     * reads as "no such thing" rather than "none".
     *
     * @return array<string, int>
     */
    public static function outcomeCounts(array $byStatus): array
    {
        $counts = array_fill_keys(array_keys(self::OUTCOMES), 0);

        foreach (self::group($byStatus) as $key => $group) {
            if (isset($counts[$key])) {
                $counts[$key] = $group['orders'];
            }
        }

        return $counts;
    }

    /**
     * The raw statuses inside one outcome, busiest first.
     *
     * For the Cancelled tile this is the reason an order is there — cancelled,
     * failed or returned — which is as much as the endpoint knows: it reports
     * counts per status, not a reason typed against each order.
     *
     * @return list<array{status:string,orders:int}>
     */
    public static function breakdown(array $byStatus, string $outcome): array
    {
        $rows = [];

        foreach (self::group($byStatus)[$outcome]['statuses'] ?? [] as $row) {
            $orders = (int) ($row['orders'] ?? 0);

            if ($orders > 0) {
                $rows[] = ['status' => (string) ($row['status'] ?? 'Unknown'), 'orders' => $orders];
            }
        }

        usort($rows, fn ($a, $b) => $b['orders'] <=> $a['orders']);

        return $rows;
    }

    /** Statuses rolled into completed / processing / cancelled, minus the empty buckets. */
    public static function outcomes(array $byStatus): array
    {
        return array_values(array_filter(self::group($byStatus), fn ($g) => $g['orders'] > 0));
    }

    /** Every bucket, empty ones included, keyed by outcome. */
    private static function group(array $byStatus): array
    {
        $groups = [];

        foreach (self::OUTCOMES as $key => $group) {
            $groups[$key] = $group + ['orders' => 0, 'revenue' => 0.0, 'statuses' => []];
        }

        // A NULL status arrives as "Unknown" with a null id, and an id nobody
        // mapped arrives as "Unmapped status <id>". Neither belongs in an
        // outcome, and neither should be dropped.
        $groups['other'] = ['label' => 'Unclassified', 'ids' => [], 'tone' => 'gray', 'orders' => 0, 'revenue' => 0.0, 'statuses' => []];

        foreach ($byStatus as $row) {
            $id  = $row['status_id'] ?? null;
            $key = 'other';

            foreach (self::OUTCOMES as $candidate => $group) {
                if (\in_array($id, $group['ids'], true)) {
                    $key = $candidate;
                    break;
                }
            }

            $groups[$key]['orders']  += (int) ($row['orders'] ?? 0);
            $groups[$key]['revenue'] += (float) ($row['revenue'] ?? 0);
            $groups[$key]['statuses'][] = $row;
        }

        return $groups;
    }

    /**
     * Twenty-one raw payment strings folded into the six or so methods that
     * actually exist. Sorted by revenue, like everything else on the page.
     */
    public static function payments(array $rows): array
    {
        return self::fold($rows, 'payment_method', self::PAYMENT_LABELS);
    }

    /** The two delivery spellings merged; see SHIPPING_LABELS. */
    public static function shipping(array $rows): array
    {
        return self::fold($rows, 'shipping_method', self::SHIPPING_LABELS);
    }

    /** Source values are readable enough raw — they just need capital letters. */
    public static function sources(array $rows): array
    {
        return self::fold($rows, 'source', ['unknown' => 'Not recorded', 'online_web' => 'Website']);
    }

    /**
     * Merge rows whose display label is the same thing, recomputing the shares
     * and the average from the merged totals rather than averaging averages.
     */
    private static function fold(array $rows, string $key, array $labels): array
    {
        $merged      = [];
        $totalOrders = 0;
        $totalRevenue = 0.0;

        foreach ($rows as $row) {
            $raw   = (string) ($row[$key] ?? 'unknown');
            $label = $labels[self::normalise($raw)] ?? self::loosely($raw, $labels) ?? self::titleise($raw);

            $merged[$label] ??= ['label' => $label, 'orders' => 0, 'revenue' => 0.0, 'raw' => []];
            $merged[$label]['orders']  += (int) ($row['orders'] ?? 0);
            $merged[$label]['revenue'] += (float) ($row['revenue'] ?? 0);
            $merged[$label]['raw'][]    = $raw;

            $totalOrders  += (int) ($row['orders'] ?? 0);
            $totalRevenue += (float) ($row['revenue'] ?? 0);
        }

        $merged = array_values($merged);

        foreach ($merged as &$row) {
            $row['average_order_value'] = $row['orders'] > 0 ? $row['revenue'] / $row['orders'] : 0.0;
            $row['share_of_orders']     = $totalOrders > 0 ? $row['orders'] / $totalOrders * 100 : 0.0;
            $row['share_of_revenue']    = $totalRevenue > 0 ? $row['revenue'] / $totalRevenue * 100 : 0.0;
        }
        unset($row);

        usort($merged, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

        return $merged;
    }

    /**
     * A second try for a spelling the list does not have word for word:
     * letters and digits only, so "Cash on delivery", "CASH-ON-DELIVERY" and
     * "cash_on_delivery." all find "cashondelivery". Without it an unknown
     * spelling is shown as itself and can sit beside the merged row under
     * the very same name.
     */
    private static function loosely(string $raw, array $labels): ?string
    {
        $squash = fn (string $s) => preg_replace('/[^a-z0-9]/', '', Str::lower($s));
        $key    = $squash($raw);

        foreach ($labels as $spelling => $label) {
            if ($key !== '' && $squash($spelling) === $key) {
                return $label;
            }
        }

        return null;
    }

    /**
     * The form a raw value is looked up in: lower case, every run of
     * whitespace (the non-breaking space included) one plain space, and no
     * trailing full stop.
     */
    private static function normalise(string $raw): string
    {
        return trim(rtrim(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', Str::lower($raw))), '.'));
    }

    /** `local_delivery` → `Local delivery`, for values no map has an opinion on. */
    private static function titleise(string $raw): string
    {
        return Str::ucfirst(str_replace('_', ' ', Str::lower(trim($raw)))) ?: 'Not recorded';
    }

    /**
     * The time series, with quiet buckets filled in.
     *
     * The endpoint omits buckets that hold no orders rather than sending them
     * as zero. Plotted as-is, a fortnight of nothing compresses to nothing at
     * all and the line reads as steady trade — so the full spine is generated
     * here and the returned buckets are joined onto it.
     */
    public static function series(array $byPeriod, string $from, string $to, string $granularity): array
    {
        $keyed = [];
        foreach ($byPeriod as $row) {
            $keyed[(string) ($row['period'] ?? '')] = $row;
        }

        $monthly = $granularity === 'monthly';
        $cursor  = Carbon::parse($from)->startOfDay();
        $end     = Carbon::parse($to)->startOfDay();
        $spine   = [];

        // A long all-time range is thousands of days; monthly buckets keep the
        // loop and the chart to a few dozen either way.
        while ($cursor->lessThanOrEqualTo($end)) {
            $period = $monthly ? $cursor->format('Y-m') : $cursor->format('Y-m-d');
            $row    = $keyed[$period] ?? null;

            $spine[] = [
                'period'  => $period,
                'label'   => $monthly ? $cursor->format('M Y') : $cursor->format('j M'),
                'orders'  => (int) ($row['orders'] ?? 0),
                'revenue' => (float) ($row['revenue'] ?? 0),
            ];

            $monthly ? $cursor->addMonthNoOverflow()->startOfMonth() : $cursor->addDay();
        }

        return $spine;
    }

    /**
     * Top N platforms and one "Other".
     *
     * Volumes across the twenty-three storefronts differ by three orders of
     * magnitude — Bluesalon against wcmq — so a chart of all of them is one
     * readable bar and twenty-two slivers.
     */
    public static function topN(array $rows, string $key, int $limit = 8): array
    {
        if (\count($rows) <= $limit + 1) {
            return array_map(fn ($r) => $r + ['label' => self::platform((string) $r[$key])], $rows);
        }

        $top  = \array_slice($rows, 0, $limit);
        $rest = \array_slice($rows, $limit);

        $top = array_map(fn ($r) => $r + ['label' => self::platform((string) $r[$key])], $top);

        $top[] = [
            'label'   => \count($rest) . ' others',
            $key      => null,
            'orders'  => array_sum(array_column($rest, 'orders')),
            'revenue' => array_sum(array_column($rest, 'revenue')),
        ];

        return $top;
    }

    /**
     * Storefronts with no orders in the range, so a shop that has stopped
     * selling reads as a zero rather than quietly disappearing off the list.
     */
    public static function dormant(array $byPlatform, array $allPlatforms): array
    {
        return array_values(array_diff($allPlatforms, array_column($byPlatform, 'platform')));
    }

    /**
     * Percentage change against the preceding period.
     *
     * Null when there is nothing to compare against: growth from zero is not
     * a percentage, and printing one invites reading it as a real figure.
     */
    public static function delta(?float $current, ?float $previous): ?float
    {
        if ($previous === null || $previous == 0.0) {
            return null;
        }

        return (($current ?? 0.0) - $previous) / abs($previous) * 100;
    }
}
