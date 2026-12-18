<?php

namespace App\Support;

use App\Models\ProductSku;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 구매하기를 눌러 결제 화면에 있는 동안, 그 수량만큼 실제 재고를 빼 둔다.
 * 다른 사람은 그 수량을 품절로 본다. 결제 화면을 나가면 바로 되돌린다.
 * 브라우저가 꺼져 나가기 신호를 못 보내면, 안전 시간 뒤에 재고를 되돌린다.
 */
class StockReservation
{
    public const HOLD_MINUTES = 120;

    /** 나간 신호가 없는 오래된 결제 화면의 재고를 되돌린다. */
    public static function sweep(): void
    {
        $stale = DB::table('stock_holds')->where('expires_at', '<=', now())->exists();

        if (! $stale) {
            return;
        }

        DB::transaction(function () {
            $ids = DB::table('stock_holds')->where('expires_at', '<=', now())->pluck('product_sku_id');

            if ($ids->isEmpty()) {
                return;
            }

            $skus = ProductSku::query()
                ->whereIn('id', $ids->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $rows = DB::table('stock_holds')->where('expires_at', '<=', now())->lockForUpdate()->get();

            if ($rows->isEmpty()) {
                return;
            }

            foreach ($rows as $row) {
                $sku = $skus->get($row->product_sku_id);

                if ($sku) {
                    self::apply($sku, (int) $row->quantity, '결제 화면을 나가 재고를 되돌렸다');
                }
            }

            DB::table('stock_holds')->whereIn('id', $rows->pluck('id')->all())->delete();
        });
    }

    /**
     * @param  array<int, int>  $skuIds
     * @return array<int, int>
     */
    public static function reserved(array $skuIds, ?int $exceptBuyerId = null): array
    {
        self::sweep();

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

    /** 재고 칸은 이미 결제 화면 수량만큼 빠져 있다. */
    public static function available(ProductSku $sku, array $reserved): int
    {
        return max(0, (int) $sku->stock_quantity);
    }

    /** @return array<int, int> */
    public static function own(int $buyerId): array
    {
        self::sweep();

        return DB::table('stock_holds')
            ->where('buyer_id', $buyerId)
            ->where('expires_at', '>', now())
            ->pluck('quantity', 'product_sku_id')
            ->map(fn ($quantity) => (int) $quantity)
            ->all();
    }

    /**
     * 결제 화면에 들어간 수량만큼 재고를 뺀다. 같은 수량을 다시 잡으면 한 번만 빠진다.
     *
     * @param  array<int, int>  $quantities
     */
    public static function hold(int $buyerId, array $quantities): void
    {
        self::sweep();
        $quantities = self::normalize($quantities);

        DB::transaction(function () use ($buyerId, $quantities) {
            self::sync($buyerId, $quantities, false);
        });
    }

    /** 검사 없이 이 구매자의 결제 화면 수량을 맞춘다. */
    public static function touch(int $buyerId, array $quantities): void
    {
        self::hold($buyerId, $quantities);
    }

    /** 결제 화면을 나가면 빼 둔 재고를 바로 되돌린다. */
    public static function release(int $buyerId): void
    {
        self::sweep();

        DB::transaction(function () use ($buyerId) {
            self::sync($buyerId, [], false);
        });
    }

    /**
     * 결제가 끝난 수량만 재고에서 빼고, 결제 화면 기록은 지운다.
     * 이미 결제 화면에서 뺀 수량은 다시 빼지 않는다.
     *
     * @param  array<int, int>  $quantities
     */
    public static function consume(int $buyerId, array $quantities, bool $afterPayment = false): void
    {
        self::sweep();
        $quantities = self::normalize($quantities);

        DB::transaction(function () use ($buyerId, $quantities, $afterPayment) {
            self::sync($buyerId, $quantities, true, $afterPayment);
        });
    }

    public static function holdUntil(): Carbon
    {
        return now()->addMinutes(self::HOLD_MINUTES);
    }

    /**
     * @param  array<int, int>  $quantities
     * @return array<int, int>
     */
    private static function normalize(array $quantities): array
    {
        $clean = [];

        foreach ($quantities as $skuId => $quantity) {
            $quantity = (int) $quantity;

            if ($quantity > 0) {
                $clean[(int) $skuId] = $quantity;
            }
        }

        ksort($clean);

        return $clean;
    }

    /**
     * @param  array<int, int>  $quantities  결제 화면에 남겨 둘 수량. 결제를 끝내면 이 수량만 빠진 채로 기록을 지운다.
     */
    private static function sync(int $buyerId, array $quantities, bool $finish, bool $afterPayment = false): void
    {
        $heldIds = DB::table('stock_holds')->where('buyer_id', $buyerId)->pluck('product_sku_id');
        $ids = collect(array_keys($quantities))
            ->merge($heldIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        $skus = ProductSku::query()
            ->with('product')
            ->whereIn('id', $ids->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        $existing = DB::table('stock_holds')
            ->where('buyer_id', $buyerId)
            ->lockForUpdate()
            ->get()
            ->keyBy('product_sku_id');
        $now = now();

        foreach ($ids as $skuId) {
            $sku = $skus->get($skuId);
            $previous = (int) ($existing->get($skuId)->quantity ?? 0);
            $next = (int) ($quantities[$skuId] ?? 0);
            $label = trim(($sku?->product?->product_name ?? '상품').' '.($sku?->option_name ?? ''));

            if (! $sku) {
                throw ValidationException::withMessages(['quantity' => '상품 옵션을 찾을 수 없습니다.']);
            }

            if (! $finish && $next > 0 && ! in_array($sku->status, ['ON_SALE', 'SOLD_OUT'], true)) {
                throw ValidationException::withMessages(['quantity' => '품절된 상품입니다: '.$label]);
            }

            $need = $next - $previous;

            if ($need > 0 && (int) $sku->stock_quantity < $need) {
                $message = '재고가 부족합니다. (남은 수량 '.$sku->stock_quantity.'개): '.$label;

                if ($afterPayment) {
                    throw new \RuntimeException('stock');
                }

                throw ValidationException::withMessages(['quantity' => $previous > 0
                    ? '다른 구매자가 먼저 구매했습니다. 잠시 후 다시 시도해 주세요: '.$label
                    : ($sku->stock_quantity < 1 ? '품절된 상품입니다: '.$label : $message)]);
            }

            if ($need > 0) {
                self::apply($sku, -$need, $finish ? '주문 결제' : '결제 화면에서 재고를 잠시 뺐다');
            } elseif ($need < 0) {
                self::apply($sku, -$need, '결제 화면을 나가 재고를 되돌렸다');
            }

            if ($finish || $next < 1) {
                DB::table('stock_holds')->where('buyer_id', $buyerId)->where('product_sku_id', $skuId)->delete();

                continue;
            }

            DB::table('stock_holds')->upsert(
                [[
                    'buyer_id' => $buyerId,
                    'product_sku_id' => $skuId,
                    'quantity' => $next,
                    'expires_at' => self::holdUntil(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]],
                ['buyer_id', 'product_sku_id'],
                ['quantity', 'expires_at', 'updated_at'],
            );
        }
    }

    private static function apply(ProductSku $sku, int $change, string $reason): void
    {
        if ($change === 0) {
            return;
        }

        $before = (int) $sku->stock_quantity;
        $sku->stock_quantity = max(0, $before + $change);

        if ($sku->stock_quantity > 0 && $sku->status === 'SOLD_OUT') {
            $sku->status = 'ON_SALE';
        }

        $sku->save();
        StockLedger::write($sku, $before, $reason);
    }
}
