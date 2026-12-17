<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Carrier;
use App\Models\Order;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\OrderService;
use App\Support\StatusLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function __construct(private OrderService $service) {}

    public static function orderBadge(string $status): array
    {
        $tone = match ($status) {
            'PENDING_PAYMENT' => 'info', 'PAID' => 'warn', 'CANCELED' => 'bad', 'DELIVERED', 'CONFIRMED' => 'ok', default => 'info',
        };

        return AdminPage::badge(StatusLabel::name('order', $status), $tone);
    }

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), ['waiting', 'claim'], true) ? $request->query('tab') : 'all';
        $tabs = collect(['all' => '전체 주문', 'waiting' => '승인 대기(결제 완료)', 'claim' => '취소·반품·교환 요청 중'])
            ->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/orders?tab=$key", 'active' => $tab === $key])->values()->all();

        $query = DB::table('orders')->join('buyers', 'buyers.id', '=', 'orders.buyer_id')->where('orders.order_status', '!=', 'PENDING_PAYMENT')
            ->select('orders.*', 'buyers.buyer_name', 'buyers.login_id')
            ->selectRaw('(select sellers.seller_name from order_items oi join stores st on st.id = oi.store_id join sellers on sellers.id = st.seller_id where oi.order_id = orders.id limit 1) as seller_name')
            ->selectRaw("(select string_agg(product_name, ', ') from order_items where order_id = orders.id) as product_names")
            ->selectRaw('(select payment_status from payments where order_id = orders.id order by id desc limit 1) as payment_status')
            ->selectRaw("(select shipment_status from shipments where order_id = orders.id and shipment_type = 'OUTBOUND' limit 1) as shipment_status")
            ->orderByDesc('orders.ordered_at');

        if ($tab === 'waiting') {
            $query->where('orders.order_status', 'PAID');
        } elseif ($tab === 'claim') {
            $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('order_claims')->whereColumn('order_claims.order_id', 'orders.id')->whereIn('claim_status', ['REQUESTED', 'APPROVED', 'PICKING_UP']));
        }
        if ($request->filled('number')) {
            $query->where('orders.order_number', 'like', '%'.trim($request->query('number')).'%');
        }
        if ($request->filled('buyer')) {
            $term = '%'.addcslashes(trim($request->query('buyer')), '%_\\').'%';
            $query->where(fn ($q) => $q->where('buyers.buyer_name', 'ilike', $term)->orWhere('buyers.login_id', 'ilike', $term)->orWhere('buyers.email', 'ilike', $term)->orWhere('orders.recipient_name', 'ilike', $term));
        }
        if ($request->filled('seller')) {
            $term = '%'.addcslashes(trim($request->query('seller')), '%_\\').'%';
            $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('order_items')->join('stores', 'stores.id', '=', 'order_items.store_id')->join('sellers', 'sellers.id', '=', 'stores.seller_id')
                ->whereColumn('order_items.order_id', 'orders.id')->where('sellers.seller_name', 'ilike', $term));
        }
        if ($request->filled('status')) {
            $query->where('orders.order_status', $request->query('status'));
        }
        if ($request->filled('payment')) {
            $query->whereRaw('(select payment_status from payments where order_id = orders.id order by id desc limit 1) = ?', [$request->query('payment')]);
        }
        if ($request->filled('shipment')) {
            $query->whereRaw("(select shipment_status from shipments where order_id = orders.id and shipment_type = 'OUTBOUND' limit 1) = ?", [$request->query('shipment')]);
        }
        AdminPage::dateRange($query, 'orders.ordered_at', $request->query('from'), $request->query('to'));

        $list = AdminPage::paginate($query, fn ($o) => [
            'id' => $o->id, 'number' => $o->order_number, 'numberHref' => "/admin/orders/{$o->id}", 'products' => $o->product_names, 'buyer' => "{$o->buyer_name} ({$o->login_id})",
            'seller' => $o->seller_name, 'amount' => $o->final_payment_amount, 'status' => self::orderBadge($o->order_status),
            'payment' => StatusLabel::name('payment', $o->payment_status ?? 'PENDING'), 'shipment' => $o->shipment_status ? StatusLabel::name('shipment', $o->shipment_status) : '-',
            'ordered_at' => AdminPage::date($o->ordered_at),
        ]);

        $filters = [
            ['name' => 'number', 'label' => '주문번호'], ['name' => 'buyer', 'label' => '구매자', 'placeholder' => '이름, 아이디, 수령인'], ['name' => 'seller', 'label' => '판매자'],
            ['name' => 'status', 'label' => '주문 상태', 'type' => 'select', 'options' => AdminPage::options(collect(['PAID', 'ACCEPTED', 'PREPARING', 'SHIPPING', 'DELIVERED', 'CONFIRMED', 'CANCELED'])->mapWithKeys(fn ($c) => [$c => StatusLabel::name('order', $c)])->all())],
            ['name' => 'payment', 'label' => '결제 상태', 'type' => 'select', 'options' => AdminPage::options(collect(['PAID', 'FAILED', 'CANCELED', 'PENDING'])->mapWithKeys(fn ($c) => [$c => StatusLabel::name('payment', $c)])->all())],
            ['name' => 'shipment', 'label' => '배송 상태', 'type' => 'select', 'options' => AdminPage::options(['PREPARING' => '준비중', 'SHIPPING' => '배송중', 'DELIVERED' => '배송완료'])],
            ['name' => 'from', 'label' => '주문일 시작', 'type' => 'date'], ['name' => 'to', 'label' => '주문일 끝', 'type' => 'date'],
        ];

        return AdminPage::render('AdminList', [
            'section' => 'orders', 'title' => '주문 관리', 'tabs' => $tabs, 'filters' => $filters, 'query' => $request->only(['tab', 'number', 'buyer', 'seller', 'status', 'payment', 'shipment', 'from', 'to']),
            'columns' => [
                ['key' => 'number', 'label' => '주문번호', 'type' => 'link'], ['key' => 'products', 'label' => '상품', 'type' => 'long'], ['key' => 'buyer', 'label' => '구매자'], ['key' => 'seller', 'label' => '판매자'],
                ['key' => 'amount', 'label' => '결제금액', 'type' => 'money'], ['key' => 'status', 'label' => '주문', 'type' => 'badge'], ['key' => 'payment', 'label' => '결제'], ['key' => 'shipment', 'label' => '배송'], ['key' => 'ordered_at', 'label' => '주문일'],
            ],
            'exportUrl' => '/admin/orders/export?'.http_build_query($request->only(['tab', 'number', 'buyer', 'seller', 'status', 'payment', 'shipment', 'from', 'to'])),
        ] + $list);
    }

    public function show(Order $order)
    {
        $order->load(['items', 'payments.refunds', 'shipments.carrier', 'claims.items', 'buyer']);
        $seller = DB::table('order_items')->join('stores', 'stores.id', '=', 'order_items.store_id')->join('sellers', 'sellers.id', '=', 'stores.seller_id')->where('order_items.order_id', $order->id)->first(['sellers.id', 'sellers.seller_name', 'stores.store_name']);
        $payment = $order->payments->sortByDesc('id')->first();
        $refunded = (float) DB::table('refunds')->where('payment_id', $payment?->id)->where('refund_status', 'COMPLETED')->sum('refund_amount');
        $outbound = $order->shipments->firstWhere('shipment_type', 'OUTBOUND');

        return AdminPage::render('AdminDetail', [
            'section' => 'orders', 'title' => '주문 '.$order->order_number, 'back' => ['label' => '주문 목록', 'href' => '/admin/orders'],
            'actions' => $this->actions($order, $payment, $refunded, $outbound),
            'sections' => [
                ['title' => '주문 정보', 'kv' => [
                    ['label' => '주문 상태', 'value' => StatusLabel::name('order', $order->order_status)], ['label' => '주문일', 'value' => AdminPage::date($order->ordered_at)],
                    ['label' => '구매자', 'value' => "{$order->buyer?->buyer_name} ({$order->buyer?->login_id})", 'href' => $order->buyer ? "/admin/buyers/{$order->buyer_id}" : null],
                    ['label' => '판매자', 'value' => $seller ? "{$seller->seller_name} / {$seller->store_name}" : '-', 'href' => $seller ? "/admin/sellers/{$seller->id}" : null],
                    ['label' => '상품 금액', 'value' => number_format((float) $order->total_product_amount).'원'], ['label' => '배송비', 'value' => number_format((float) $order->shipping_fee).'원'],
                    ['label' => '결제 금액', 'value' => number_format((float) $order->final_payment_amount).'원'], ['label' => '취소일', 'value' => AdminPage::date($order->canceled_at) ?? '-'],
                    ['label' => '수령인', 'value' => "{$order->recipient_name} / {$order->recipient_phone}"], ['label' => '배송지', 'value' => "({$order->shipping_postal_code}) {$order->shipping_address_line1} {$order->shipping_address_line2}"],
                    ['label' => '배송 요청사항', 'value' => $order->delivery_request ?: '-'],
                ]],
                ['title' => '주문 상품', 'columns' => [['key' => 'name', 'label' => '상품'], ['key' => 'option', 'label' => '옵션'], ['key' => 'price', 'label' => '단가', 'type' => 'money'], ['key' => 'qty', 'label' => '수량'], ['key' => 'amount', 'label' => '금액', 'type' => 'money'], ['key' => 'status', 'label' => '상태']],
                    'rows' => $order->items->map(fn ($i) => ['id' => $i->id, 'name' => $i->product_name, 'option' => $i->option_name, 'price' => $i->unit_price, 'qty' => $i->quantity, 'amount' => $i->item_amount, 'status' => StatusLabel::name('item', $i->item_status)])->all()],
                ['title' => '결제·환불', 'columns' => [['key' => 'kind', 'label' => '구분'], ['key' => 'method', 'label' => '수단'], ['key' => 'amount', 'label' => '금액', 'type' => 'money'], ['key' => 'status', 'label' => '상태'], ['key' => 'tx', 'label' => '거래번호'], ['key' => 'at', 'label' => '일시'], ['key' => 'note', 'label' => '사유·메시지']],
                    'rows' => $this->paymentRows($order)],
                ['title' => '배송', 'columns' => [['key' => 'type', 'label' => '구분'], ['key' => 'carrier', 'label' => '택배사'], ['key' => 'tracking', 'label' => '운송장 번호'], ['key' => 'status', 'label' => '상태'], ['key' => 'dispatched', 'label' => '발송'], ['key' => 'delivered', 'label' => '도착'], ['key' => 'delay', 'label' => '지연 사유']],
                    'rows' => $order->shipments->map(fn ($s) => ['id' => $s->id, 'type' => ['OUTBOUND' => '출고', 'RETURN' => '반품 수거', 'EXCHANGE' => '교환 발송'][$s->shipment_type] ?? $s->shipment_type, 'carrier' => $s->carrier?->carrier_name, 'tracking' => $s->tracking_number, 'status' => StatusLabel::name('shipment', $s->shipment_status), 'dispatched' => AdminPage::date($s->dispatched_at), 'delivered' => AdminPage::date($s->delivered_at), 'delay' => $s->delay_reason])->all()],
                ['title' => '취소·반품·교환 요청', 'columns' => [['key' => 'number', 'label' => '번호', 'type' => 'link'], ['key' => 'type', 'label' => '유형'], ['key' => 'status', 'label' => '상태'], ['key' => 'reason', 'label' => '사유'], ['key' => 'at', 'label' => '요청일']],
                    'rows' => $order->claims->map(fn ($c) => ['id' => $c->id, 'number' => $c->claim_number, 'numberHref' => "/admin/claims/{$c->id}", 'type' => AdminPage::claimType($c->claim_type), 'status' => StatusLabel::name('claim', $c->claim_status), 'reason' => $c->reason_detail, 'at' => AdminPage::date($c->requested_at)])->all()],
                ['title' => '관리자 메모', 'actions' => [['label' => '메모 작성', 'url' => "/admin/orders/{$order->id}/memo", 'fields' => [['name' => 'memo', 'label' => '메모', 'type' => 'textarea', 'required' => true]]]],
                    'columns' => [['key' => 'at', 'label' => '일시'], ['key' => 'who', 'label' => '작성자'], ['key' => 'memo', 'label' => '메모']],
                    'rows' => DB::table('admin_memos')->leftJoin('admin_accounts', 'admin_accounts.id', '=', 'admin_memos.admin_account_id')->where('target_type', 'Order')->where('target_id', $order->id)->orderByDesc('admin_memos.id')->get(['admin_memos.*', 'admin_accounts.admin_name'])
                        ->map(fn ($m) => ['id' => $m->id, 'at' => AdminPage::date($m->created_at), 'who' => $m->admin_name, 'memo' => $m->memo])->all()],
                ['title' => '주문 이력', 'columns' => [['key' => 'at', 'label' => '일시'], ['key' => 'what', 'label' => '내용']], 'rows' => $this->timeline($order)],
            ],
        ]);
    }

    public function progress(Request $request, Order $order)
    {
        $data = $request->validate(['action' => ['required', 'in:approve,prepare,ready,ship,deliver'], 'carrier_id' => ['nullable', 'integer'], 'tracking_number' => ['nullable', 'string', 'max:50']], ['action.required' => '진행할 단계를 선택해 주세요.']);
        $this->service->adminProgress($order, $data['action'], isset($data['carrier_id']) ? (int) $data['carrier_id'] : null, $data['tracking_number'] ?? null);
        AdminLog::record('ORDER', '주문 상태 변경', $order, $order->order_number.' → '.$data['action'], AdminLog::reason());

        return response()->json(['message' => '주문을 진행시켰습니다.']);
    }

    public function cancel(Request $request, Order $order)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:2', 'max:300']], ['reason.required' => '취소 사유를 입력해 주세요.']);
        $this->service->adminCancel($order, $data['reason'], Auth::guard('admin')->id());
        AdminLog::record('REFUND', '주문 강제 취소·전액 환불', $order, $order->order_number.' / '.$data['reason'], AdminLog::reason());

        return response()->json(['message' => '취소하고 전액 환불했습니다.']);
    }

    public function refund(Request $request, Order $order)
    {
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:1', 'max:99999999'], 'reason' => ['required', 'string', 'min:2', 'max:300'], 'restock' => ['nullable', 'boolean']],
            ['amount.required' => '환불 금액을 입력해 주세요.', 'reason.required' => '환불 사유를 입력해 주세요.']);
        $this->service->adminRefund($order, (float) $data['amount'], $data['reason'], (bool) ($data['restock'] ?? false), Auth::guard('admin')->id());
        AdminLog::record('REFUND', '관리자 환불', $order, $order->order_number.' / '.number_format((float) $data['amount']).'원 / '.$data['reason'], AdminLog::reason());

        return response()->json(['message' => '환불했습니다.']);
    }

    public function memo(Request $request, Order $order)
    {
        $data = $request->validate(['memo' => ['required', 'string', 'max:2000']], ['memo.required' => '메모를 입력해 주세요.']);
        DB::table('admin_memos')->insert(['target_type' => 'Order', 'target_id' => $order->id, 'memo' => $data['memo'], 'admin_account_id' => Auth::guard('admin')->id(), 'created_at' => now()]);
        AdminLog::record('ORDER', '주문 메모 작성', $order, $order->order_number);

        return response()->json(['message' => '메모를 남겼습니다.']);
    }

    public function export(Request $request)
    {
        $rows = DB::table('orders')->join('buyers', 'buyers.id', '=', 'orders.buyer_id')->where('orders.order_status', '!=', 'PENDING_PAYMENT')->orderByDesc('orders.ordered_at')->limit(10000)
            ->get(['orders.order_number', 'buyers.buyer_name', 'orders.order_status', 'orders.final_payment_amount', 'orders.ordered_at'])
            ->map(fn ($o) => [$o->order_number, $o->buyer_name, StatusLabel::name('order', $o->order_status), $o->final_payment_amount, AdminPage::date($o->ordered_at)]);

        return AdminPage::csv('orders.csv', ['주문번호', '구매자', '상태', '결제금액', '주문일'], $rows);
    }

    private function actions(Order $order, $payment, float $refunded, $outbound): array
    {
        $actions = [];
        $code = $order->order_status;
        $next = match (true) {
            $code === 'PAID' => ['approve', '주문 승인'], $code === 'ACCEPTED' => ['prepare', '상품 준비'],
            $code === 'PREPARING' && ! $outbound => ['ready', '배송 준비'], $code === 'PREPARING' => ['ship', '상품 발송'], $code === 'SHIPPING' => ['deliver', '상품 도착 처리'],
            default => null,
        };
        if ($next) {
            $fields = [['name' => 'action', 'type' => 'hidden', 'value' => $next[0]]];
            if ($next[0] === 'ship') {
                $fields[] = ['name' => 'carrier_id', 'label' => '택배사', 'type' => 'select', 'options' => Carrier::query()->where('is_active', true)->orderBy('id')->get()->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->carrier_name])->all()];
                $fields[] = ['name' => 'tracking_number', 'label' => '운송장 번호', 'required' => true];
            }
            $actions[] = ['label' => $next[1].' (판매자 대신)', 'url' => "/admin/orders/{$order->id}/progress", 'reason' => true, 'fields' => $fields];
        }
        if (in_array($code, ['PAID', 'ACCEPTED', 'PREPARING'], true)) {
            $actions[] = ['label' => '강제 취소·전액 환불', 'url' => "/admin/orders/{$order->id}/cancel", 'reason' => true, 'danger' => true, 'fields' => [['name' => 'reason', 'label' => '취소 사유 (구매자에게 보입니다)', 'type' => 'textarea', 'required' => true]]];
        }
        if ($payment && $payment->payment_status === 'PAID') {
            $left = max(0, (float) $payment->payment_amount - $refunded);
            $actions[] = ['label' => '환불', 'url' => "/admin/orders/{$order->id}/refund", 'reason' => true, 'danger' => true, 'fields' => [
                ['name' => 'amount', 'label' => '환불 금액 (남은 가능 금액 '.number_format($left).'원)', 'type' => 'number', 'value' => (int) $left, 'required' => true],
                ['name' => 'reason', 'label' => '환불 사유', 'type' => 'textarea', 'required' => true],
                ['name' => 'restock', 'label' => '전액 환불이면 재고를 되돌립니다', 'type' => 'checkbox', 'value' => false],
            ]];
        }

        return $actions;
    }

    private function paymentRows(Order $order): array
    {
        $rows = [];
        foreach ($order->payments as $p) {
            $rows[] = ['id' => 'p'.$p->id, 'kind' => '결제', 'method' => $p->payment_method, 'amount' => $p->payment_amount, 'status' => StatusLabel::name('payment', $p->payment_status), 'tx' => $p->transaction_id, 'at' => AdminPage::date($p->paid_at ?? $p->failed_at ?? $p->created_at), 'note' => $p->failure_message];
            foreach ($p->refunds as $r) {
                $rows[] = ['id' => 'r'.$r->id, 'kind' => '환불', 'method' => '-', 'amount' => $r->refund_amount, 'status' => StatusLabel::name('refund', $r->refund_status), 'tx' => $r->pg_refund_transaction_id, 'at' => AdminPage::date($r->refunded_at ?? $r->created_at), 'note' => $r->failure_message ?: $r->reason];
            }
        }

        return $rows;
    }

    private function timeline(Order $order): array
    {
        $events = collect([['at' => $order->ordered_at, 'what' => '주문 접수']]);
        foreach ($order->payments as $p) {
            $p->paid_at && $events->push(['at' => $p->paid_at, 'what' => '결제 완료 '.number_format((float) $p->payment_amount).'원']);
            $p->failed_at && $events->push(['at' => $p->failed_at, 'what' => '결제 실패: '.$p->failure_message]);
            foreach ($p->refunds as $r) {
                $events->push(['at' => $r->refunded_at ?? $r->created_at, 'what' => '환불 '.StatusLabel::name('refund', $r->refund_status).' '.number_format((float) $r->refund_amount).'원']);
            }
        }
        foreach ($order->shipments as $s) {
            $s->dispatched_at && $events->push(['at' => $s->dispatched_at, 'what' => '발송 '.($s->tracking_number ?: '')]);
            $s->delivered_at && $events->push(['at' => $s->delivered_at, 'what' => '도착']);
        }
        foreach ($order->claims as $c) {
            $events->push(['at' => $c->requested_at, 'what' => AdminPage::claimType($c->claim_type).' 요청: '.$c->reason_detail]);
            $c->completed_at && $events->push(['at' => $c->completed_at, 'what' => AdminPage::claimType($c->claim_type).' 완료']);
        }
        $order->canceled_at && $events->push(['at' => $order->canceled_at, 'what' => '주문 취소']);
        DB::table('admin_activity_logs')->where('target_type', 'Order')->where('target_id', $order->id)->get()
            ->each(fn ($l) => $events->push(['at' => $l->created_at, 'what' => "관리자({$l->admin_name}) {$l->action}".($l->reason ? " — {$l->reason}" : '')]));

        return $events->sortBy('at')->values()->map(fn ($e, $i) => ['id' => $i, 'at' => AdminPage::date($e['at'], 'Y-m-d H:i:s'), 'what' => $e['what']])->all();
    }
}
