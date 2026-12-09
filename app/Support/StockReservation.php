<?php

namespace App\Support;

use App\Models\ProductSku;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 구매자가 "구매하기"를 눌러 결제 화면(배송지 입력·결제 수단 선택 포함)에 들어간 순간부터
 * 결제가 끝나거나 취소될 때까지 그 수량을 잠시 잡아 두는 규칙.
 * 실제 재고(stock_quantity)는 결제가 끝나야 줄고, 그 전에는 "예약(stock_holds)"으로만 계산한다.
 * 결제를 취소하거나 화면을 떠나거나 마감 시각이 지나면 예약이 풀려 다시 구매할 수 있다.
 */
class StockReservation
{
    public const HOLD_MINUTES = 15;

    /**
     * 다른 구매자가 잡아 둔 수량.
     *
     * @param  array<int, int>  $skuIds
     * @return array<int, int> [skuId => 예약 수량]
     */
    public static function reserved(array $skuIds, ?int $exceptBuyerId = null): array
    {
        if ($skuIds === []) {
            return [];
        }

        return DB::table('stock_holds')
            ->whereIn('product_sku_id', $skuIds)
            ->where('expires_at', '>', now())
            ->when($exceptBuyerId, fn ($query) => $query->where('buyer_id', '!=', $exceptBuyerId))
            ->groupBy('product_sku_id')
            ->selectRaw('product_sku_id as sku_id, SUM(quantity) as held')
            ->pluck('held', 'sku_id')
            ->map(fn ($held) => (int) $held)
            ->all();
    }

    /** 지금 살 수 있는 수량 = 재고 - 다른 구매자가 잡아 둔 수량 */
    public static function available(ProductSku $sku, array $reserved): int
    {
        return max(0, (int) $sku->stock_quantity - ($reserved[$sku->id] ?? 0));
    }

    /**
     * 구매하기를 누른 구매자의 수량을 잡는다. 이미 다른 구매자가 잡았거나 재고가 모자라면 예외를 던진다.
     *
     * @param  array<int, int>  $quantities  [skuId => 수량]
     */
    public static function hold(int $buyerId, array $quantities): void
    {
        $quantities = array_filter($quantities, fn ($quantity) => $quantity > 0);

        if ($quantities === []) {
            return;
        }

        ksort($quantities);

        DB::transaction(function () use ($buyerId, $quantities) {
            // 동시에 눌러도 한 명만 잡히도록 옵션 행을 잠근다.
            $skus = ProductSku::query()
                ->with('product')
                ->whereIn('id', array_keys($quantities))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $held = self::reserved(array_keys($quantities), $buyerId);

            foreach ($quantities as $skuId => $quantity) {
                $sku = $skus->get($skuId);
                $label = trim(($sku?->product?->product_name ?? '상품').' '.($sku?->option_name ?? ''));

                if (! $sku || $sku->status !== 'ON_SALE' || $sku->stock_quantity < 1) {
                    throw ValidationException::withMessages(['quantity' => '품절된 상품입니다: '.$label]);
                }

                if ($sku->stock_quantity < $quantity) {
                    throw ValidationException::withMessages(['quantity' => '재고가 부족합니다. (남은 수량 '.$sku->stock_quantity.'개): '.$label]);
                }

                if (self::available($sku, $held) < $quantity) {
                    throw ValidationException::withMessages(['quantity' => '다른 구매자가 결제를 진행 중입니다. 취소되면 다시 구매할 수 있어요: '.$label]);
                }
            }

            self::touch($buyerId, $quantities);
        });
    }

    /** 검사 없이 예약을 만들거나 마감 시각을 늘린다. 목록에 없는 이 구매자의 예전 예약은 풀어 준다. */
    public static function touch(int $buyerId, array $quantities): void
    {
        $quantities = array_filter($quantities, fn ($quantity) => $quantity > 0);
        $now = now();

        DB::table('stock_holds')
            ->where('buyer_id', $buyerId)
            ->whereNotIn('product_sku_id', array_keys($quantities))
            ->delete();

        foreach ($quantities as $skuId => $quantity) {
            DB::table('stock_holds')->upsert(
                [[
                    'buyer_id' => $buyerId,
                    'product_sku_id' => $skuId,
                    'quantity' => $quantity,
                    'expires_at' => self::holdUntil(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]],
                ['buyer_id', 'product_sku_id'],
                ['quantity', 'expires_at', 'updated_at'],
            );
        }
    }

    /** 이 구매자가 잡아 둔 재고를 모두 푼다. */
    public static function release(int $buyerId): void
    {
        DB::table('stock_holds')->where('buyer_id', $buyerId)->delete();
    }

    public static function holdUntil(): Carbon
    {
        return now()->addMinutes(self::HOLD_MINUTES);
    }
}
