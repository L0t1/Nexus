<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Exceptions\OrderException;
use App\Models\Merchant;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Saves a product and its variants. Stock numbers typed on the product form
 * are treated as a stock count: the difference is recorded as an adjustment
 * in stock_movements, never written over silently.
 */
class ProductService
{
    public function __construct(private InventoryService $inventory) {}

    /**
     * @param  array{name: string, sku?: ?string, description?: ?string, image_path?: string, price: numeric,
     *     stock?: ?int, track_stock?: bool, is_active?: bool,
     *     variants?: array<int, array{id?: ?int, name: string, sku?: ?string, price?: numeric|string|null, stock?: ?int, is_active?: bool}>}  $data
     */
    public function save(Merchant $merchant, ?Product $product, array $data, ?User $user): Product
    {
        return DB::transaction(function () use ($merchant, $product, $data, $user) {
            $variants = array_values($data['variants'] ?? []);
            $attributes = array_intersect_key($data, array_flip(['name', 'sku', 'description', 'category', 'image_path', 'price', 'cost_price', 'track_stock', 'is_active']));
            $isNew = $product === null;
            $hadVariants = false;

            if ($isNew) {
                $product = $merchant->products()->create($attributes + ['stock' => 0]);
            } else {
                $hadVariants = $product->variants()->exists();
                if ($hadVariants !== ($variants !== []) && $product->reserved > 0) {
                    throw new OrderException('This product has stock reserved for open orders. Ship or cancel them before adding or removing all variants.', 'variants');
                }
                $product->update($attributes);
            }

            if ($variants === []) {
                if (! $isNew) {
                    $this->removeVariants($product, []);
                }
                if (array_key_exists('stock', $data) && $data['stock'] !== null) {
                    $this->inventory->setStock($product->fresh(), null, (int) $data['stock'], $user,
                        $isNew ? 'Opening stock' : 'Stock count on the product form',
                        $isNew ? StockMovementType::Restock : StockMovementType::Adjustment);
                }

                return $product->fresh('variants');
            }

            // Switching to variants: the product-level count is replaced by the
            // variants' counts, so record it going to zero first.
            if (! $isNew && ! $hadVariants && $product->stock !== 0) {
                $this->inventory->setStock($product->fresh(), null, 0, $user, 'Stock moved to variants');
            }

            $keep = [];
            foreach ($variants as $position => $row) {
                $variant = ! empty($row['id'])
                    ? $product->variants()->whereKey($row['id'])->first()
                    : null;

                $fields = [
                    'name' => $row['name'],
                    'sku' => $row['sku'] ?? null,
                    'price' => isset($row['price']) && $row['price'] !== '' ? $row['price'] : null,
                    'is_active' => $row['is_active'] ?? true,
                    'position' => $position,
                ];

                $created = false;
                if ($variant) {
                    $variant->update($fields);
                } else {
                    $variant = $product->variants()->create($fields + ['merchant_id' => $merchant->id, 'stock' => 0]);
                    $created = true;
                }
                $keep[] = $variant->id;

                if (isset($row['stock'])) {
                    $this->inventory->setStock($product->fresh(), $variant->fresh(), (int) $row['stock'], $user,
                        $created ? 'Opening stock' : 'Stock count on the product form',
                        $created ? StockMovementType::Restock : StockMovementType::Adjustment);
                }
            }

            $this->removeVariants($product, $keep);
            $this->inventory->syncProductTotals($product);

            return $product->fresh('variants');
        });
    }

    /** Delete variants not in $keep. Variants with reserved stock stay. */
    private function removeVariants(Product $product, array $keep): void
    {
        $toRemove = $product->variants()->whereNotIn('id', $keep)->get();
        foreach ($toRemove as $variant) {
            if ($variant->reserved > 0) {
                throw new OrderException("The option \"{$variant->name}\" has stock reserved for open orders and cannot be removed. Turn it off instead.", 'variants');
            }
            $variant->delete();
        }
    }
}
