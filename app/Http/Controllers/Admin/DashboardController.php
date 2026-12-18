<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminPage;
use App\Support\StatusLabel;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        $today = now()->startOfDay();
        $sold = fn () => DB::table('orders')->whereNotIn('order_status', ['PENDING_PAYMENT', 'CANCELED']);
        $card = fn (string $label, $value, ?string $href = null, string $format = 'number', bool $alert = false, ?string $note = null) => ['label' => $label, 'value' => $value, 'href' => $href, 'format' => $format, 'alert' => $alert, 'note' => $note];

        $waiting = DB::table('orders')->where('order_status', 'PAID')->count();
        $claims = DB::table('order_claims')->where('claim_status', 'REQUESTED')->count();
        $delayed = DB::table('shipments')->join('orders', 'orders.id', '=', 'shipments.order_id')->where('shipments.shipment_status', 'PREPARING')->where('orders.ordered_at', '<', now()->subDays(3))->count();
        $lowStock = DB::table('product_skus')->whereNull('deleted_at')->where('status', 'ON_SALE')->where('stock_quantity', '<=', 5)->count();
        $openInquiries = DB::table('inquiries')->where('status', 'OPEN')->count();
        $openReports = DB::table('reports')->where('status', 'OPEN')->count();
        $pendingSettlements = DB::table('settlements')->whereIn('settlement_status', ['PENDING', 'APPROVED'])->count();
        $pendingSellers = DB::table('sellers')->where('status', 'PENDING')->count();

        $daily = $sold()->where('ordered_at', '>=', now()->subDays(13)->startOfDay())->selectRaw("to_char(ordered_at, 'MM-DD') as d, sum(final_payment_amount) as s")->groupBy('d')->pluck('s', 'd');
        $series = collect(range(13, 0))->map(fn ($i) => now()->subDays($i)->format('m-d'))->map(fn ($d) => ['label' => $d, 'value' => (float) ($daily[$d] ?? 0)])->all();

        $top = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->whereNotIn('orders.order_status', ['PENDING_PAYMENT', 'CANCELED'])->where('orders.ordered_at', '>=', now()->subDays(30))
            ->groupBy('order_items.product_name')->selectRaw('order_items.product_name as label, sum(order_items.quantity) as value')->orderByDesc('value')->limit(5)->get()->map(fn ($r) => ['label' => $r->label, 'value' => (int) $r->value])->all();

        $status = DB::table('orders')->where('order_status', '!=', 'PENDING_PAYMENT')->groupBy('order_status')->selectRaw('order_status as s, count(*) as c')->get()
            ->map(fn ($r) => ['label' => StatusLabel::name('order', $r->s), 'value' => (int) $r->c])->all();

        $recent = DB::table('orders')->join('buyers', 'buyers.id', '=', 'orders.buyer_id')->where('orders.order_status', 'PAID')->orderBy('orders.ordered_at')->limit(8)->get(['orders.*', 'buyers.buyer_name']);

        return AdminPage::render('AdminDashboard', [
            'section' => 'dashboard', 'title' => '대시보드', 'subtitle' => now()->format('Y년 n월 j일').' 기준 현황입니다.',
            'cards' => [
                $card('오늘 매출', (float) $sold()->where('ordered_at', '>=', $today)->sum('final_payment_amount'), '/admin/orders', 'money'),
                $card('오늘 주문', $sold()->where('ordered_at', '>=', $today)->count(), '/admin/orders'),
                $card('처리 대기 주문', $waiting, '/admin/orders?tab=waiting', 'number', $waiting > 0, '결제 완료 후 승인 전'),
                $card('취소·반품·교환 요청', $claims, '/admin/claims?tab=open', 'number', $claims > 0),
                $card('출고 지연', $delayed, '/admin/shipments?tab=delayed', 'number', $delayed > 0, '결제 후 3일 넘게 미발송'),
                $card('재고 부족 상품', $lowStock, '/admin/inventory?tab=low', 'number', $lowStock > 0, '5개 이하'),
                $card('답변 대기 문의', $openInquiries, '/admin/inquiries?tab=OPEN', 'number', $openInquiries > 0),
                $card('접수된 신고', $openReports, '/admin/reports?tab=OPEN', 'number', $openReports > 0),
                $card('정산 대기·승인', $pendingSettlements, '/admin/settlements', 'number'),
                $card('입점 심사 대기', $pendingSellers, '/admin/sellers?tab=PENDING', 'number', $pendingSellers > 0),
                $card('오늘 가입', DB::table('buyers')->where('created_at', '>=', $today)->count(), '/admin/buyers'),
                $card('전체 구매자', DB::table('buyers')->whereNull('deleted_at')->where('status', 'ACTIVE')->count(), '/admin/buyers'),
            ],
            'charts' => [
                ['title' => '최근 14일 매출', 'format' => 'money', 'items' => $series],
                ['title' => '인기 상품 TOP 5 (최근 30일 판매 수량)', 'format' => 'number', 'items' => $top],
                ['title' => '주문 상태 분포', 'format' => 'number', 'items' => $status],
            ],
            'tables' => [[
                'title' => '오래 기다린 승인 대기 주문', 'columns' => [['key' => 'number', 'label' => '주문번호', 'type' => 'link'], ['key' => 'buyer', 'label' => '구매자'], ['key' => 'amount', 'label' => '금액', 'type' => 'money'], ['key' => 'at', 'label' => '주문일']],
                'rows' => $recent->map(fn ($o) => ['number' => $o->order_number, 'numberHref' => "/admin/orders/{$o->id}", 'buyer' => $o->buyer_name, 'amount' => $o->final_payment_amount, 'at' => AdminPage::date($o->ordered_at)])->all(),
            ]],
        ]);
    }
}
