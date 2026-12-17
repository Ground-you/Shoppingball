<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Refund;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\OrderService;
use App\Support\StatusLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    public function __construct(private OrderService $service) {}

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), ['failed', 'refunds', 'refund_failed'], true) ? $request->query('tab') : 'all';
        $tabs = collect(['all' => '결제 내역', 'failed' => '결제 실패·오류', 'refunds' => '환불 내역', 'refund_failed' => '환불 실패'])
            ->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/payments?tab=$key", 'active' => $tab === $key])->values()->all();

        return in_array($tab, ['refunds', 'refund_failed'], true) ? $this->refunds($request, $tabs, $tab) : $this->payments($request, $tabs, $tab);
    }

    private function payments(Request $request, array $tabs, string $tab)
    {
        $query = DB::table('payments')->join('orders', 'orders.id', '=', 'payments.order_id')->join('buyers', 'buyers.id', '=', 'orders.buyer_id')
            ->select('payments.*', 'orders.order_number', 'orders.order_status', 'buyers.buyer_name')->orderByDesc('payments.id');
        if ($tab === 'failed') {
            $query->where(fn ($q) => $q->where('payments.payment_status', 'FAILED')->orWhereNotNull('payments.failure_message'));
        }
        if ($request->filled('status')) {
            $query->where('payments.payment_status', $request->query('status'));
        }
        if ($request->filled('q')) {
            $term = '%'.trim($request->query('q')).'%';
            $query->where(fn ($q) => $q->where('orders.order_number', 'like', $term)->orWhere('payments.transaction_id', 'like', $term)->orWhere('buyers.buyer_name', 'like', $term));
        }
        AdminPage::dateRange($query, 'payments.created_at', $request->query('from'), $request->query('to'));

        $list = AdminPage::paginate($query, function ($p) {
            return [
                'id' => $p->id, 'order' => $p->order_number, 'orderHref' => "/admin/orders/{$p->order_id}", 'buyer' => $p->buyer_name, 'method' => $p->payment_method, 'amount' => $p->payment_amount,
                'status' => AdminPage::badge(StatusLabel::name('payment', $p->payment_status), match ($p->payment_status) {
                    'PAID' => 'ok', 'FAILED' => 'bad', 'CANCELED' => 'info', default => 'warn'
                }),
                'tx' => $p->transaction_id ?: '-', 'at' => AdminPage::date($p->paid_at ?? $p->failed_at ?? $p->created_at), 'message' => $p->failure_message ?: '-',
            ];
        });

        return AdminPage::render('AdminList', [
            'section' => 'payments', 'title' => '결제·환불 관리', 'tabs' => $tabs,
            'subtitle' => '환불은 주문 상세에서 금액을 정해 처리합니다. 결제 분쟁은 신고·분쟁 메뉴에서 다룹니다.',
            'filters' => [['name' => 'q', 'label' => '검색', 'placeholder' => '주문번호, 거래번호, 구매자'], ['name' => 'status', 'label' => '결제 상태', 'type' => 'select', 'options' => AdminPage::options(['PAID' => '결제완료', 'FAILED' => '결제실패', 'CANCELED' => '결제취소', 'PENDING' => '결제대기'])],
                ['name' => 'from', 'label' => '시작일', 'type' => 'date'], ['name' => 'to', 'label' => '종료일', 'type' => 'date']],
            'query' => $request->only(['tab', 'q', 'status', 'from', 'to']),
            'columns' => [['key' => 'order', 'label' => '주문', 'type' => 'link'], ['key' => 'buyer', 'label' => '구매자'], ['key' => 'method', 'label' => '결제 수단'], ['key' => 'amount', 'label' => '금액', 'type' => 'money'], ['key' => 'status', 'label' => '상태', 'type' => 'badge'], ['key' => 'tx', 'label' => '거래번호'], ['key' => 'at', 'label' => '일시'], ['key' => 'message', 'label' => '오류 메시지', 'type' => 'long']],
            'exportUrl' => '/admin/payments/export',
        ] + $list);
    }

    private function refunds(Request $request, array $tabs, string $tab)
    {
        $query = DB::table('refunds')->join('payments', 'payments.id', '=', 'refunds.payment_id')->join('orders', 'orders.id', '=', 'payments.order_id')
            ->select('refunds.*', 'orders.order_number', 'orders.id as order_id')->orderByDesc('refunds.id');
        if ($tab === 'refund_failed') {
            $query->where('refunds.refund_status', 'FAILED')->where(fn ($q) => $q->whereNull('refunds.failure_message')->orWhere('refunds.failure_message', 'not like', '(재시도%'));
        }

        $list = AdminPage::paginate($query, fn ($r) => [
            'id' => $r->id, 'order' => $r->order_number, 'orderHref' => "/admin/orders/{$r->order_id}", 'amount' => $r->refund_amount,
            'status' => AdminPage::badge(StatusLabel::name('refund', $r->refund_status), match ($r->refund_status) {
                'COMPLETED' => 'ok', 'FAILED' => 'bad', default => 'warn'
            }),
            'reason' => $r->reason ?: '-', 'message' => $r->failure_message ?: '-', 'at' => AdminPage::date($r->refunded_at ?? $r->created_at), 'tx' => $r->pg_refund_transaction_id ?: '-',
            '_actions' => $r->refund_status === 'FAILED' && ! str_starts_with((string) $r->failure_message, '(재시도') ? [['label' => '다시 시도', 'url' => "/admin/refunds/{$r->id}/retry", 'reason' => true, 'confirm' => '같은 금액으로 환불을 다시 요청합니다.']] : [],
        ]);

        return AdminPage::render('AdminList', [
            'section' => 'payments', 'title' => $tab === 'refund_failed' ? '환불 실패' : '환불 내역', 'tabs' => $tabs,
            'columns' => [['key' => 'order', 'label' => '주문', 'type' => 'link'], ['key' => 'amount', 'label' => '환불 금액', 'type' => 'money'], ['key' => 'status', 'label' => '상태', 'type' => 'badge'], ['key' => 'reason', 'label' => '사유', 'type' => 'long'], ['key' => 'message', 'label' => '실패 메시지', 'type' => 'long'], ['key' => 'tx', 'label' => '환불 거래번호'], ['key' => 'at', 'label' => '일시']],
        ] + $list);
    }

    public function retry(Refund $refund)
    {
        if ($refund->refund_status !== 'FAILED' || str_starts_with((string) $refund->failure_message, '(재시도')) {
            throw ValidationException::withMessages(['refund' => '실패한 환불만 다시 시도할 수 있습니다.']);
        }
        $order = Order::query()->findOrFail(DB::table('payments')->where('id', $refund->payment_id)->value('order_id'));
        $this->service->adminRefund($order, (float) $refund->refund_amount, $refund->reason ?: '환불 재시도', false, Auth::guard('admin')->id());
        $refund->update(['failure_message' => mb_substr('(재시도 완료) '.$refund->failure_message, 0, 250)]);
        AdminLog::record('REFUND', '환불 재시도', $refund, $order->order_number, AdminLog::reason());

        return response()->json(['message' => '환불을 다시 요청해 완료했습니다.']);
    }

    public function export()
    {
        $rows = DB::table('payments')->join('orders', 'orders.id', '=', 'payments.order_id')->orderByDesc('payments.id')->limit(10000)
            ->get(['orders.order_number', 'payments.payment_method', 'payments.payment_amount', 'payments.payment_status', 'payments.transaction_id', 'payments.paid_at'])
            ->map(fn ($p) => [$p->order_number, $p->payment_method, $p->payment_amount, StatusLabel::name('payment', $p->payment_status), $p->transaction_id, AdminPage::date($p->paid_at)]);

        return AdminPage::csv('payments.csv', ['주문번호', '결제 수단', '금액', '상태', '거래번호', '결제일'], $rows);
    }
}
