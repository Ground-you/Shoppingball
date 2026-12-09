<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductSku;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 아직 끝나지 않은 주문(결제는 했지만 배송이 완료되지 않았거나, 취소·교환·환불 요청이 처리 중인 주문).
 * 이런 주문이 남아 있는 동안은 판매자가 상품이나 계정을 삭제할 수 없다. (구매자 돈을 받고 사라지는 것을 막기 위해)
 */
class OpenOrders
{
    /** 발송·도착 전 단계 */
    private const BEFORE_DELIVERY = ['PAID', 'ACCEPTED', 'PREPARING', 'SHIPPING'];

    private const OPEN_CLAIMS = ['REQUESTED', 'APPROVED', 'PICKING_UP'];

    public static function forProduct(Product $product): int
    {
        $skuIds = ProductSku::withTrashed()->where('product_id', $product->id)->pluck('id')->all();

        if ($skuIds === []) {
            return 0;
        }

        return self::count(fn (Builder $query) => $query->whereIn('order_items.product_sku_id', $skuIds));
    }

    /** 이 옵션이 들어 있는 처리 중인 주문 수 */
    public static function forSku(int $skuId): int
    {
        return self::count(fn (Builder $query) => $query->where('order_items.product_sku_id', $skuId));
    }

    /** @param  int|array<int, int>  $storeIds */
    public static function forStore(int|array $storeIds): int
    {
        return self::count(fn (Builder $query) => $query->whereIn('order_items.store_id', (array) $storeIds));
    }

    private static function count(callable $scope): int
    {
        $query = DB::table('orders')
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->whereNotIn('order_items.item_status', ['CANCELED', 'RETURNED'])
            ->where(function (Builder $query) {
                $query->whereIn('orders.order_status', self::BEFORE_DELIVERY)
                    ->orWhere(function (Builder $query) {
                        // 배송이 끝났어도 취소·교환·환불 요청이 처리 중이면 아직 끝난 주문이 아니다.
                        $query->where('orders.order_status', '!=', 'CANCELED')
                            ->where('orders.order_status', '!=', 'PENDING_PAYMENT')
                            ->whereExists(function (Builder $claims) {
                                $claims->selectRaw('1')
                                    ->from('order_claims')
                                    ->whereColumn('order_claims.order_id', 'orders.id')
                                    ->whereIn('order_claims.claim_status', self::OPEN_CLAIMS);
                            });
                    });
            });

        $scope($query);

        return (int) $query->distinct()->count('orders.id');
    }
}
