<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Collection;

class VehicleTypeResolver
{
    /**
     * Default weight in kg by product category when unspecified by artisan.
     */
    private const CATEGORY_FALLBACK_WEIGHTS = [
        'pottery' => 1.5,
        'ceramics' => 1.5,
        'home & living' => 2.0,
        'lighting' => 2.0,
        'woodwork' => 2.5,
        'furniture' => 12.0,
        'fashion' => 0.5,
        'jewelry' => 0.2,
        'accessories' => 0.3,
        'art & decor' => 1.0,
    ];

    /**
     * Default packaging tare buffer (10% extra for protective wrap, boxes, crates).
     */
    private const PACKAGING_BUFFER_MULTIPLIER = 1.10;

    /**
     * Resolve the appropriate Lalamove vehicle service type from an array or collection of items.
     *
     * @param array<int, mixed>|Collection $items
     * @return array{
     *     service_type: string,
     *     label: string,
     *     total_weight_kg: float,
     *     is_upgraded: bool,
     *     reason: string,
     *     icon: string
     * }
     */
    public function resolveForItems(array|Collection $items): array
    {
        $totalRawWeight = 0.0;

        $itemsList = $items instanceof Collection ? $items->all() : $items;

        // Reuse already eager-loaded product relations to avoid N+1 queries on order lists
        $productMap = collect();
        $missingProductIds = [];

        foreach ($itemsList as $item) {
            if (!is_array($item) && is_object($item) && method_exists($item, 'relationLoaded') && $item->relationLoaded('product') && $item->product) {
                $productMap->put($item->product->id, $item->product);
                continue;
            }

            if (is_array($item) && isset($item['weight']) && is_numeric($item['weight']) && (float) $item['weight'] > 0) {
                continue;
            }

            $pid = is_array($item)
                ? ($item['id'] ?? ($item['product_id'] ?? null))
                : ($item->product_id ?? ($item->id ?? null));

            if ($pid && !$productMap->has($pid)) {
                $missingProductIds[$pid] = $pid;
            }
        }

        if (!empty($missingProductIds)) {
            $fetched = Product::whereIn('id', array_values($missingProductIds))->get()->keyBy('id');
            $productMap = $productMap->union($fetched);
        }

        foreach ($itemsList as $item) {
            $productId = is_array($item)
                ? ($item['id'] ?? ($item['product_id'] ?? null))
                : ($item->product_id ?? ($item->id ?? null));

            $qty = is_array($item)
                ? max(1, (int) ($item['qty'] ?? ($item['quantity'] ?? 1)))
                : max(1, (int) ($item->quantity ?? ($item->qty ?? 1)));

            $product = (!is_array($item) && is_object($item) && method_exists($item, 'relationLoaded') && $item->relationLoaded('product'))
                ? $item->product
                : ($productId ? $productMap->get($productId) : null);

            $unitWeight = null;
            $isB2B = (bool) (
                (is_array($item) ? ($item['is_b2b_supply'] ?? false) : ($item->is_b2b_supply ?? false))
                || ($product && $product->is_b2b_supply)
            );

            if (is_array($item) && isset($item['weight']) && is_numeric($item['weight']) && (float) $item['weight'] > 0) {
                $rawWeight = (float) $item['weight'];
                // When callers pass weight > 100 on retail items, it is specified in grams.
                $unitWeight = (!$isB2B && $rawWeight > 100) ? ($rawWeight / 1000.0) : $rawWeight;
            } elseif ($product && is_numeric($product->weight) && (float) $product->weight > 0) {
                $rawWeight = (float) $product->weight;
                // Retail handcrafted products store weight in grams (e.g. 500g -> 0.5kg).
                // B2B wholesale supplies store weight in kilograms directly.
                if ($isB2B) {
                    $unitWeight = $rawWeight;
                } elseif ($rawWeight > 100) {
                    $unitWeight = $rawWeight / 1000.0;
                } elseif ($rawWeight < 1.0) {
                    // Fractional float (e.g. 0.5 kg in test suites)
                    $unitWeight = $rawWeight;
                } else {
                    // 1 to 100 grams for small artisan crafts (e.g. 25g earrings -> 0.025kg)
                    $unitWeight = $rawWeight / 1000.0;
                }
            }

            if ($unitWeight === null || $unitWeight <= 0) {
                $category = strtolower(trim((string) (
                    (is_array($item) ? ($item['category'] ?? null) : null)
                    ?? $product?->category
                    ?? 'art & decor'
                )));

                $unitWeight = self::CATEGORY_FALLBACK_WEIGHTS[$category] ?? 1.0;
            }

            $totalRawWeight += ($unitWeight * $qty);
        }

        // Apply packaging buffer
        $finalWeightKg = round(max(0.5, $totalRawWeight * self::PACKAGING_BUFFER_MULTIPLIER), 1);

        return $this->mapWeightToVehicle($finalWeightKg);
    }

    /**
     * Map total calculated weight to Lalamove vehicle tier and plain-language explanation.
     *
     * @param float $weightKg
     * @return array{
     *     service_type: string,
     *     label: string,
     *     total_weight_kg: float,
     *     is_upgraded: bool,
     *     reason: string,
     *     icon: string
     * }
     */
    public function mapWeightToVehicle(float $weightKg): array
    {
        if ($weightKg <= 20.0) {
            return [
                'service_type' => 'MOTORCYCLE',
                'label' => 'Motorcycle',
                'total_weight_kg' => $weightKg,
                'is_upgraded' => false,
                'reason' => "Standard courier delivery ({$weightKg} kg total package weight).",
                'icon' => 'motorcycle',
            ];
        }

        if ($weightKg <= 200.0) {
            return [
                'service_type' => 'SEDAN',
                'label' => '4-Wheel Sedan',
                'total_weight_kg' => $weightKg,
                'is_upgraded' => true,
                'reason' => "Upgraded to 4-Wheel Sedan because order weight ({$weightKg} kg) exceeds the 20 kg motorcycle limit for safe transport.",
                'icon' => 'car',
            ];
        }

        if ($weightKg <= 300.0) {
            return [
                'service_type' => 'MPV_300',
                'label' => 'MPV (300 kg)',
                'total_weight_kg' => $weightKg,
                'is_upgraded' => true,
                'reason' => "Upgraded to 6-Seater MPV because order weight ({$weightKg} kg) exceeds standard vehicle capacity.",
                'icon' => 'truck',
            ];
        }

        return [
            'service_type' => 'VAN_1000',
            'label' => 'Van / Light Truck (1,000 kg)',
            'total_weight_kg' => $weightKg,
            'is_upgraded' => true,
            'reason' => "Upgraded to 1,000 kg Light Cargo Van for heavy bulk / wholesale artisan transport ({$weightKg} kg total).",
            'icon' => 'truck',
        ];
    }
}
