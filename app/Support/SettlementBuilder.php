<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 판매자·월 단위 정산서를 만든다. 수수료율 우선순위: 판매자 > 카테고리 > 쇼핑몰 기본 > 환경설정 */
class SettlementBuilder
{
    public const STATUSES = ['PENDING' => '정산 예정', 'APPROVED' => '승인', 'PAID' => '지급 완료', 'ON_HOLD' => '보류', 'FAILED' => '지급 실패'];

    public static function defaultRate(): float
    {
        $rate = (float) DB::table('shop_settings')->value('default_commission_rate');

        return $rate > 0 ? $rate : (float) config('shop.fee_rate') * 100;
    }

    /** 이 주문상품에 적용할 수수료율(%) */
    public static function rateFor(?float $sellerRate, ?float $categoryRate): float
    {
        return $sellerRate ?? $categoryRate ?? self::defaultRate();
    }

    /** 구매확정·배송 완료된 주문 중, 아직 정산서에 들어가지 않은 상품만 모은다. */
    public static function build(int $sellerId, string $month): int
    {
        $start = now()->parse($month.'-01')->startOfMonth();
        $end = (clone $start)->endOfMonth();
        $sellerRate = DB::table('sellers')->where('id', $sellerId)->value('commission_rate');

        $items = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('stores', 'stores.id', '=', 'order_items.store_id')
            ->join('product_skus', 'product_skus.id', '=', 'order_items.product_sku_id')
            ->join('products', 'products.id', '=', 'product_skus.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('stores.seller_id', $sellerId)
            ->whereIn('orders.order_status', ['DELIVERED', 'CONFIRMED'])
            ->whereBetween('orders.ordered_at', [$start, $end])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('settlement_items')->whereColumn('settlement_items.order_item_id', 'order_items.id'))
            ->select('order_items.id', 'order_items.order_id', 'order_items.item_amount', 'categories.commission_rate as category_rate')
            ->get();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['month' => $month.' 에 정산할 주문이 없습니다. (배송 완료·구매 확정 주문 중 이미 정산되지 않은 건만 대상입니다.)']);
        }

        return DB::transaction(function () use ($items, $sellerId, $start, $end, $sellerRate) {
            $id = DB::table('settlements')->insertGetId(['seller_id' => $sellerId, 'period_start_at' => $start, 'period_end_at' => $end, 'settlement_status' => 'PENDING', 'created_at' => now(), 'updated_at' => now()]);
            $rows = [];
            foreach ($items as $item) {
                $rows[] = self::line($id, $item->id, (float) $item->item_amount, $item->order_id, self::rateFor($sellerRate !== null ? (float) $sellerRate : null, $item->category_rate !== null ? (float) $item->category_rate : null));
            }
            DB::table('settlement_items')->insert($rows);
            self::recalc($id);

            return $id;
        });
    }

    /** 환불 반영: 정산서에 들어간 주문의 환불액을 다시 계산한다. */
    public static function refreshRefunds(int $settlementId): void
    {
        $items = DB::table('settlement_items')->join('order_items', 'order_items.id', '=', 'settlement_items.order_item_id')->where('settlement_id', $settlementId)
            ->get(['settlement_items.id', 'settlement_items.sales_amount', 'settlement_items.commission_rate', 'order_items.order_id', 'order_items.id as item_id']);

        foreach ($items as $item) {
            $line = self::line($settlementId, $item->item_id, (float) $item->sales_amount, $item->order_id, (float) $item->commission_rate);
            DB::table('settlement_items')->where('id', $item->id)->update(['refund_amount' => $line['refund_amount'], 'commission_amount' => $line['commission_amount'], 'settlement_amount' => $line['settlement_amount']]);
        }
        self::recalc($settlementId);
    }

    private static function line(int $settlementId, int $itemId, float $sales, int $orderId, float $rate): array
    {
        $orderTotal = (float) DB::table('order_items')->where('order_id', $orderId)->sum('item_amount');
        $refunded = (float) DB::table('refunds')->join('payments', 'payments.id', '=', 'refunds.payment_id')->where('payments.order_id', $orderId)->where('refunds.refund_status', 'COMPLETED')->sum('refunds.refund_amount');
        $share = $orderTotal > 0 ? min($sales, round($refunded * $sales / $orderTotal)) : 0.0;
        $commission = round(max(0, $sales - $share) * $rate / 100);

        return ['settlement_id' => $settlementId, 'order_item_id' => $itemId, 'sales_amount' => $sales, 'commission_rate' => $rate, 'commission_amount' => $commission, 'refund_amount' => $share, 'settlement_amount' => $sales - $share - $commission];
    }

    public static function recalc(int $settlementId): void
    {
        $sum = DB::table('settlement_items')->where('settlement_id', $settlementId)->selectRaw('coalesce(sum(sales_amount),0) s, coalesce(sum(commission_amount),0) c, coalesce(sum(refund_amount),0) r, coalesce(sum(settlement_amount),0) n')->first();
        DB::table('settlements')->where('id', $settlementId)->update(['total_sales_amount' => $sum->s, 'commission_amount' => $sum->c, 'refund_amount' => $sum->r, 'settlement_amount' => $sum->n, 'updated_at' => now()]);
    }
}
