<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Refund;
use App\Support\ProductView;
use App\Support\SellerContext;
use App\Support\SellerPage;
use Illuminate\Http\Request;

class SettlementController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(SellerContext::member()->member_role === 'OWNER', 403);
        $store = SellerContext::store();
        $month = $request->query('month', now()->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', (string) $month)) {
            $month = now()->format('Y-m');
        }

        $orders = Order::query()
            ->with(['payments.refunds', 'items'])
            ->where('order_status', '!=', 'PENDING_PAYMENT')
            ->whereHas('items', fn ($query) => $query->where('store_id', $store->id))
            ->where('ordered_at', '>=', $month.'-01')
            ->where('ordered_at', '<', now()->parse($month.'-01')->addMonth())
            ->orderByDesc('ordered_at')
            ->get();

        $rate = (float) config('shop.fee_rate');
        $rows = $orders->map(function (Order $order) use ($rate) {
            $sales = ProductView::money($order->items->sum(fn ($item) => (float) $item->item_amount));
            $refund = ProductView::money($order->payments->sum(fn ($payment) => $payment->refunds->sum(fn (Refund $refund) => (float) $refund->refund_amount)));
            $fee = (int) round($sales * $rate);

            return [
                'number' => $order->order_number,
                'at' => $order->ordered_at?->format('Y-m-d'),
                'sales' => $sales,
                'shipping' => ProductView::money($order->shipping_fee),
                'refund' => $refund,
                'fee' => $fee,
                'net' => $sales + ProductView::money($order->shipping_fee) - $refund - $fee,
                'canceled' => $order->order_status === 'CANCELED',
            ];
        })->values();

        if ($request->query('download') === 'csv') {
            $lines = ["주문번호,날짜,판매,배송비,환불,수수료,정산"];
            foreach ($rows as $row) {
                $lines[] = implode(',', [$row['number'], $row['at'], $row['sales'], $row['shipping'], $row['refund'], $row['fee'], $row['net']]);
            }

            return response(implode("\n", $lines), 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="settlement-'.$month.'.csv"',
            ]);
        }

        return SellerPage::render('SellerSettlement', [
            'section' => 'settlement',
            'month' => $month,
            'feeRate' => (int) round($rate * 100),
            'rows' => $rows,
            'totals' => [
                'sales' => $rows->sum('sales'),
                'shipping' => $rows->sum('shipping'),
                'refund' => $rows->sum('refund'),
                'fee' => $rows->sum('fee'),
                'net' => $rows->sum('net'),
            ],
            'bank' => SellerContext::seller()->settlement_bank_name,
            'holder' => SellerContext::seller()->settlement_account_holder,
        ]);
    }
}
