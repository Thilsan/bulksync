<?php

namespace App\Services;

use App\Models\ProductRequest;
use App\Models\Store;

/**
 * Reads Shopify to see which of a request's products have no picture yet.
 *
 * For requests whose images come from the supplier: some arrive, some do not,
 * and the ones that do not are the ones to put forward for a photoshoot.
 */
class ProductRequestImageCheck
{
    /**
     * @return array{checked:int, without:int}
     */
    public function run(ProductRequest $request): array
    {
        $store = $request->store;

        if (!$store instanceof Store) {
            throw new \RuntimeException('This request has no website to check the images on.');
        }

        $shopify = app(ShopifyService::class, ['store' => $store]);

        $rows = $request->skus()->where('in_shopify', true)->orderBy('id')->get();

        if ($rows->isEmpty()) {
            return ['checked' => 0, 'without' => 0];
        }

        // SKU -> variant id, then variant id -> has a picture.
        $variantOf = [];

        foreach ($rows->pluck('sku')->chunk(50) as $chunk) {
            foreach ($shopify->findVariantsBySkus($chunk->all(), throwOnFailure: true) as $sku => $variants) {
                if (!empty($variants[0]['variant_id'])) {
                    $variantOf[mb_strtolower((string) $sku)] = (string) $variants[0]['variant_id'];
                }
            }
        }

        $status  = $shopify->variantsImageStatus(array_values($variantOf));
        $now     = now();
        $checked = 0;
        $without = 0;

        foreach ($rows as $row) {
            $variantId = $variantOf[mb_strtolower($row->sku)] ?? null;

            // Shopify did not answer for this one: leave what we knew, rather
            // than calling it "no picture" and sending it to the studio.
            if ($variantId === null || !array_key_exists($variantId, $status)) {
                continue;
            }

            $has = $status[$variantId];

            $row->update([
                'has_images'        => $has,
                'images_checked_at' => $now,
                // A picture that has since arrived withdraws the shoot request.
                'photoshoot_requested_at' => $has ? null : $row->photoshoot_requested_at,
            ]);

            $checked++;
            $without += $has ? 0 : 1;
        }

        return ['checked' => $checked, 'without' => $without];
    }
}
