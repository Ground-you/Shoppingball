<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductSku;
use App\Models\Review;
use App\Support\ProductView;
use App\Support\SellerContext;
use App\Support\SellerPage;
use Illuminate\Support\Facades\DB;

class StatsController extends Controller
{
    public function index()
    {
        abort_unless(SellerContext::member()->member_role === 'OWNER', 403);
        $store = SellerContext::store();
        $orders = Order::query()
            ->where('order_status', '!=', 'PENDING_PAYMENT')
            ->whereHas('items', fn ($query) => $query->where('store_id', $store->id))
            ->get(['id', 'order_status', 'final_payment_amount', 'ordered_at']);

        $sold = OrderItem::query()->where('store_id', $store->id);
        $orderCount = $orders->count();
        $canceled = $orders->where('order_status', 'CANCELED')->count();
        $returned = (clone $sold)->where('item_status', 'RETURNED')->count();
        $itemCount = (clone $sold)->count();

        $top = OrderItem::query()
            ->select('product_name', DB::raw('SUM(quantity) as qty'), DB::raw('SUM(item_amount) as amount'))
            ->where('store_id', $store->id)
            ->groupBy('product_name')
            ->orderByDesc('qty')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'name' => $row->product_name,
                'quantity' => (int) $row->qty,
                'amount' => ProductView::money($row->amount),
            ]);

        $daily = Order::query()
            ->where('order_status', '!=', 'PENDING_PAYMENT')
            ->where('order_status', '!=', 'CANCELED')
            ->whereHas('items', fn ($query) => $query->where('store_id', $store->id))
            ->where('ordered_at', '>=', now()->subDays(6)->startOfDay())
            ->get(['final_payment_amount', 'ordered_at'])
            ->groupBy(fn (Order $order) => $order->ordered_at?->format('m-d'))
            ->map(fn ($group, $day) => ['day' => $day, 'amount' => ProductView::money($group->sum('final_payment_amount'))])
            ->values();

        return SellerPage::render('SellerStats', [
            'section' => 'stats',
            'summary' => [
                'sales' => ProductView::money($orders->where('order_status', '!=', 'CANCELED')->sum('final_payment_amount')),
                'orders' => $orderCount,
                'products' => Product::query()->where('store_id', $store->id)->where('sale_status', '!=', 'DRAFT')->count(),
                'cancelRate' => $orderCount ? (int) round($canceled / $orderCount * 100) : 0,
                'returnRate' => $itemCount ? (int) round($returned / $itemCount * 100) : 0,
                'rating' => round((float) Review::query()->whereIn('product_id', Product::query()->where('store_id', $store->id)->pluck('id'))->avg('rating'), 1),
                'lowStock' => ProductSku::query()->whereHas('product', fn ($query) => $query->where('store_id', $store->id))->where('stock_quantity', '<=', 5)->where('status', '!=', 'STOPPED')->count(),
            ],
            'top' => $top,
            'daily' => $daily,
        ]);
    }
}
