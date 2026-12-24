<?php

namespace App\Services;

use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Every cancelled order across the connected stores, with the reason it was
 * cancelled — what the Ecom Delivery tab's Cancelled tile counts but cannot
 * explain.
 *
 * The delivery endpoint only reports how many orders sit in each status.
 * The reason and the staff note were typed into Shopify's cancel dialog, so
 * they come from each store's own Shopify, the way the analytics tab does.
 */
class OrderCancellationsService
{
    private const CACHE_TTL_MINUTES = 15;

    /**
     * Shopify's cancel reasons, in plain words for management. Anything
     * Shopify adds later keeps a readable version of its own name.
     */
    public const REASONS = [
        'CUSTOMER'  => 'Customer asked to cancel',
        'DECLINED'  => 'Payment failed',
        'FRAUD'     => 'Suspected fraud',
        'INVENTORY' => 'Item out of stock',
        'STAFF'     => 'Staff mistake',
        'OTHER'     => 'Other reason',
    ];

    /**
     * The note the AIH Delivery app writes when staff set an order to
     * Cancelled there. The app asks for no reason and always sends OTHER, so
     * these are told apart from an "Other" somebody chose in Shopify.
     */
    public const DELIVERY_APP_NOTE = '/^Cancelled from the AIH Delivery dashboard\b/i';

    public const DELIVERY_APP_REASON = 'Cancelled by the delivery team';

    /**
     * Builds the per-store Shopify client. A plain callable so tests can swap
     * in a stub that never touches the network.
     *
     * @var callable(Store): ShopifyService
     */
    private $clientFactory;

    public function __construct(?callable $clientFactory = null)
    {
        $this->clientFactory = $clientFactory ?? fn (Store $store) => new ShopifyService($store);
    }

    /**
     * @param  Collection<int, Store>  $stores
     * @return array{orders: list<array>, failed: list<array{store:string,message:string}>}
     */
    public function forStores(Collection $stores, Carbon $from, Carbon $to, string $basis = 'created'): array
    {
        $orders = [];
        $failed = [];

        foreach ($stores as $store) {
            // A store with no token has nothing to ask, and saying so here
            // would repeat what the analytics tab already says about it.
            if (!$store->shopify_domain || !$store->shopify_access_token) {
                continue;
            }

            $key = sprintf('order_cancellations.%d.%s.%s.%s', $store->id, $from->toDateString(), $to->toDateString(), $basis);

            try {
                $rows = Cache::remember($key, now()->addMinutes(self::CACHE_TTL_MINUTES),
                    fn () => ($this->clientFactory)($store)->getCancelledOrders($from, $to, $basis));
            } catch (\Throwable $e) {
                Log::warning("Cancelled orders failed for store {$store->id}: " . $e->getMessage());

                // Shopify's own words, trimmed: a scope or version problem is
                // fixed in the store's app settings, and nobody can fix what
                // the page only calls "did not answer".
                $failed[] = ['store' => $store->name, 'message' => self::why($e->getMessage())];

                continue;
            }

            foreach ($rows as $row) {
                $label = self::reason($row['reason'] ?? null, $row['staff_note'] ?? null);

                // The delivery app's own note says nothing the reason does not
                // already, so it is not repeated as if somebody had typed it.
                if ($label === self::DELIVERY_APP_REASON) {
                    $row['staff_note'] = null;
                }

                $orders[] = $row + [
                    'store'        => $store->name,
                    'reason_label' => $label,
                ];
            }
        }

        usort($orders, fn ($a, $b) => strcmp($b['cancelled_at'], $a['cancelled_at']));

        return ['orders' => $orders, 'failed' => $failed];
    }

    /** The part of a Shopify failure worth putting on a dashboard. */
    public static function why(string $message): string
    {
        if (stripos($message, 'access denied') !== false || stripos($message, 'HTTP 403') !== false) {
            return "This store's Shopify app is missing a permission: " . self::trim($message);
        }

        return self::trim($message);
    }

    private static function trim(string $message): string
    {
        $message = preg_replace('/^Shopify (GraphQL error|HTTP \\d+) in getCancelledOrders: /', '', $message);

        return mb_strimwidth(trim($message), 0, 180, '…');
    }

    /**
     * The reason in plain words. OTHER is only "Other reason" when somebody
     * wrote what it was; cancelled from the delivery app, or with nothing
     * written, it says so instead.
     */
    public static function reason(?string $code, ?string $note = null): string
    {
        $note = trim((string) $note);

        if ($code === 'OTHER' && preg_match(self::DELIVERY_APP_NOTE, $note)) {
            return self::DELIVERY_APP_REASON;
        }

        if ($code === null || $code === '' || ($code === 'OTHER' && $note === '')) {
            return 'No reason given';
        }

        return self::REASONS[$code] ?? ucfirst(strtolower(str_replace('_', ' ', $code)));
    }
}
