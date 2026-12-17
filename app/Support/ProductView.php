<?php

namespace App\Support;

use App\Models\Product;

class ProductView
{
    public static function skuRegular(Product $product, mixed $sku): int
    {
        if ($sku->regular_price !== null) {
            return self::money($sku->regular_price);
        }

        return self::money($product->regular_price) + self::money($sku->additional_price);
    }

    public static function skuSale(Product $product, mixed $sku): int
    {
        $sale = $sku->sale_price !== null
            ? self::money($sku->sale_price)
            : self::money($product->sale_price) + self::money($sku->additional_price);

        if (! self::discountActive($product)) {
            return self::skuRegular($product, $sku);
        }

        return $sale;
    }

    public static function money(mixed $value): int
    {
        return (int) round((float) $value);
    }

    public static function discountActive(Product $product): bool
    {
        if ($product->discount_starts_at === null && $product->discount_ends_at === null) {
            return true;
        }

        $now = now();

        if ($product->discount_starts_at && $now->lt($product->discount_starts_at)) {
            return false;
        }

        if ($product->discount_ends_at && $now->gt($product->discount_ends_at)) {
            return false;
        }

        return true;
    }

    public static function discount(int $regular, int $sale): int
    {
        if ($regular <= 0 || $sale >= $regular) {
            return 0;
        }

        return (int) round((1 - $sale / $regular) * 100);
    }

    public static function card(Product $product): array
    {
        $image = $product->images->firstWhere('is_main', true) ?? $product->images->first();
        $priced = $product->relationLoaded('skus')
            ? $product->skus->filter(fn ($sku) => $sku->sale_price !== null)->sortBy(fn ($sku) => (float) $sku->sale_price)->first()
            : null;
        $regular = self::money($priced?->regular_price ?? $product->regular_price);
        $sale = self::money($priced?->sale_price ?? $product->sale_price);

        return [
            'id' => 'seller-'.$product->id,
            'name' => $product->product_name,
            'image' => $image?->image_url,
            'price' => $sale,
            'originalPrice' => $regular,
            'discount' => self::discount($regular, $sale),
            'rating' => (float) $product->rating,
            'reviews' => (int) $product->review_count,
            'badge' => null,
            'href' => '/products/'.$product->id,
        ];
    }

    public static function detail(Product $product, ?int $exceptBuyerId = null): array
    {
        // 다른 구매자가 결제 진행 중이라 잡혀 있는 수량은 살 수 없는 것으로 보여 준다.
        $held = StockReservation::reserved($product->skus->pluck('id')->all(), $exceptBuyerId);
        $regular = self::money($product->regular_price);
        $sale = self::money($product->sale_price);
        $images = $product->images
            ->sortBy([['is_main', 'desc'], ['sort_order', 'asc']])
            ->values()
            ->map(fn ($image) => [
                'id' => $image->id,
                'url' => $image->image_url,
                'isMain' => (bool) $image->is_main,
            ])
            ->all();

        return [
            'id' => $product->id,
            'name' => $product->product_name,
            'description' => $product->description ?? '',
            'regularPrice' => $regular,
            'salePrice' => $sale,
            'discount' => self::discount($regular, $sale),
            'rating' => (float) $product->rating,
            'reviewCount' => (int) $product->review_count,
            'statusName' => StatusLabel::name('sale', $product->sale_status),
            'statusCode' => $product->sale_status,
            'images' => $images,
            'options' => $product->skus->map(function ($sku) use ($product, $held) {
                $regular = self::skuRegular($product, $sku);
                $optionSale = self::skuSale($product, $sku);

                $available = StockReservation::available($sku, $held);
                $onSale = $sku->status === 'ON_SALE';

                return [
                    'id' => $sku->id,
                    'name' => $sku->option_name,
                    'regularPrice' => $regular,
                    'salePrice' => $optionSale,
                    'price' => $optionSale,
                    'discount' => self::discount($regular, $optionSale),
                    'stock' => $available,
                    'soldOut' => ! $onSale || $available < 1,
                    // 재고는 있지만 다른 구매자가 결제를 진행 중인 경우
                    'holding' => $onSale && $sku->stock_quantity > 0 && $available < 1,
                ];
            })->values()->all(),
        ];
    }
}
