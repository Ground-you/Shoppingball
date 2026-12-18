<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderClaim;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\OrderService;
use App\Support\StatusLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ClaimController extends Controller
{
    /** 판매자가 이 기간 안에 처리하지 않으면 '기한 초과'로 표시한다. */
    private const DEADLINE_DAYS = 3;

    public function __construct(private OrderService $service) {}

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), ['open', 'overdue'], true) ? $request->query('tab') : 'all';
        $tabs = collect(['all' => '전체 요청', 'open' => '처리 중', 'overdue' => '처리 기한 초과'])
            ->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/claims?tab=$key", 'active' => $tab === $key])->values()->all();

        $query = DB::table('order_claims')->join('orders', 'orders.id', '=', 'order_claims.order_id')->join('buyers', 'buyers.id', '=', 'orders.buyer_id')
            ->select('order_claims.*', 'orders.order_number', 'buyers.buyer_name')
            ->selectRaw('(select sellers.seller_name from order_items oi join stores st on st.id = oi.store_id join sellers on sellers.id = st.seller_id where oi.order_id = orders.id limit 1) as seller_name')
            ->orderByDesc('order_claims.id');

        if ($tab === 'open') {
            $query->whereIn('order_claims.claim_status', ['REQUESTED', 'APPROVED', 'PICKING_UP']);
        } elseif ($tab === 'overdue') {
            $query->where('order_claims.claim_status', 'REQUESTED')->where('order_claims.requested_at', '<', now()->subDays(self::DEADLINE_DAYS));
        }
        if ($request->filled('type')) {
            $query->where('order_claims.claim_type', $request->query('type'));
        }
        if ($request->filled('status')) {
            $query->where('order_claims.claim_status', $request->query('status'));
        }
        if ($request->filled('q')) {
            $term = '%'.addcslashes(trim($request->query('q')), '%_\\').'%';
            $query->where(fn ($q) => $q->where('orders.order_number', 'like', $term)->orWhere('order_claims.claim_number', 'like', $term)->orWhere('buyers.buyer_name', 'ilike', $term));
        }

        $list = AdminPage::paginate($query, fn ($c) => [
            'id' => $c->id, 'number' => $c->claim_number, 'numberHref' => "/admin/claims/{$c->id}", 'type' => AdminPage::claimType($c->claim_type),
            'order' => $c->order_number, 'orderHref' => "/admin/orders/{$c->order_id}", 'buyer' => $c->buyer_name, 'seller' => $c->seller_name,
            'status' => $this->badge($c), 'responded' => $c->responded_at ? '처리함 ('.AdminPage::date($c->responded_at, 'm-d H:i').')' : '아직 안 함',
            'deadline' => $this->deadline($c), 'reason' => $c->reason_detail ?: '-', '_actions' => $this->actions($c),
        ]);

        return AdminPage::render('AdminList', [
            'section' => 'claims', 'title' => '취소·반품·교환 관리', 'tabs' => $tabs,
            'subtitle' => '판매자가 '.self::DEADLINE_DAYS.'일 안에 처리하지 않은 요청은 기한 초과로 표시됩니다. 관리자가 판매자를 대신해 승인·거절(중재)할 수 있습니다.',
            'filters' => [
                ['name' => 'q', 'label' => '검색', 'placeholder' => '요청번호, 주문번호, 구매자'],
                ['name' => 'type', 'label' => '유형', 'type' => 'select', 'options' => AdminPage::options(['CANCEL' => '취소', 'RETURN' => '반품·환불', 'EXCHANGE' => '교환'])],
                ['name' => 'status', 'label' => '상태', 'type' => 'select', 'options' => AdminPage::options(['REQUESTED' => '요청', 'APPROVED' => '승인', 'PICKING_UP' => '수거중', 'REJECTED' => '거절', 'COMPLETED' => '완료'])],
            ],
            'query' => $request->only(['tab', 'q', 'type', 'status']),
            'columns' => [
                ['key' => 'number', 'label' => '요청번호', 'type' => 'link'], ['key' => 'type', 'label' => '유형'], ['key' => 'order', 'label' => '주문', 'type' => 'link'], ['key' => 'buyer', 'label' => '구매자'], ['key' => 'seller', 'label' => '판매자'],
                ['key' => 'status', 'label' => '상태', 'type' => 'badge'], ['key' => 'responded', 'label' => '판매자 처리'], ['key' => 'deadline', 'label' => '처리 기한'], ['key' => 'reason', 'label' => '사유', 'type' => 'long'],
            ],
        ] + $list);
    }

    public function show(OrderClaim $claim)
    {
        $claim->load(['items.orderItem', 'order.buyer']);
        $order = $claim->order;
        $history = DB::table('admin_activity_logs')->where('target_type', 'OrderClaim')->where('target_id', $claim->id)->orderByDesc('id')->get();

        return AdminPage::render('AdminDetail', [
            'section' => 'claims', 'title' => AdminPage::claimType($claim->claim_type).' 요청 '.$claim->claim_number, 'back' => ['label' => '요청 목록', 'href' => '/admin/claims'],
            'actions' => $this->actions((object) $claim->getAttributes()),
            'sections' => [
                ['title' => '요청 내용', 'kv' => [
                    ['label' => '주문', 'value' => $order->order_number, 'href' => "/admin/orders/{$order->id}"], ['label' => '구매자', 'value' => $order->buyer?->buyer_name],
                    ['label' => '상태', 'value' => StatusLabel::name('claim', $claim->claim_status)], ['label' => '요청일', 'value' => AdminPage::date($claim->requested_at)],
                    ['label' => '사유 코드', 'value' => $claim->reason_code], ['label' => '구매자 사유', 'value' => $claim->reason_detail ?: '-'],
                    ['label' => '처리 기한', 'value' => $this->deadline((object) $claim->getAttributes())],
                    ['label' => '수거지', 'value' => $claim->pickup_address_line1 ? "({$claim->pickup_postal_code}) {$claim->pickup_address_line1} {$claim->pickup_address_line2}" : '-'],
                    ['label' => '구매자 증빙자료', 'value' => '이 쇼핑몰은 요청 시 증빙자료를 받지 않습니다. 사유 글과 주문 이력을 확인해 주세요.'],
                ]],
                ['title' => '판매자 답변', 'kv' => [
                    ['label' => '답변', 'value' => $claim->seller_response ?: '아직 답변 없음'], ['label' => '답변일', 'value' => AdminPage::date($claim->responded_at) ?? '-'],
                    ['label' => '거절 사유', 'value' => $claim->reject_reason ?: '-'], ['label' => '개입한 관리자', 'value' => $claim->handled_by_admin_id ? '있음' : '없음'],
                ]],
                ['title' => '요청 상품', 'columns' => [['key' => 'name', 'label' => '상품'], ['key' => 'option', 'label' => '옵션'], ['key' => 'qty', 'label' => '수량']],
                    'rows' => $claim->items->map(fn ($i) => ['id' => $i->id, 'name' => $i->orderItem?->product_name, 'option' => $i->orderItem?->option_name, 'qty' => $i->quantity])->all()],
                ['title' => '처리 결과 기록', 'actions' => [['label' => '결과 기록', 'url' => "/admin/claims/{$claim->id}/note", 'fields' => [['name' => 'memo', 'label' => '처리 결과·메모', 'type' => 'textarea', 'required' => true]]]],
                    'columns' => [['key' => 'at', 'label' => '일시'], ['key' => 'who', 'label' => '관리자'], ['key' => 'what', 'label' => '내용']],
                    'rows' => $history->map(fn ($h) => ['id' => $h->id, 'at' => AdminPage::date($h->created_at, 'Y-m-d H:i:s'), 'who' => $h->admin_name, 'what' => $h->action.($h->detail ? ' — '.$h->detail : '').($h->reason ? " (사유: {$h->reason})" : '')])->all()],
            ],
        ]);
    }

    public function decide(Request $request, OrderClaim $claim)
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject,receive,ship,complete'], 'reject_reason' => ['nullable', 'string', 'max:300'], 'tracking_number' => ['nullable', 'string', 'max:50'],
        ]);
        $order = Order::query()->findOrFail($claim->order_id);
        $this->service->adminDecideClaim($order, $claim, $data['decision'], $data['reject_reason'] ?? null, $data['tracking_number'] ?? null, Auth::guard('admin')->id());
        AdminLog::record('ORDER', '클레임 '.$this->decisionLabel($data['decision']), $claim, AdminPage::claimType($claim->claim_type).' / 주문 '.$order->order_number.($data['reject_reason'] ?? null ? ' / '.$data['reject_reason'] : ''), AdminLog::reason());

        return response()->json(['message' => '처리했습니다.']);
    }

    public function note(Request $request, OrderClaim $claim)
    {
        $data = $request->validate(['memo' => ['required', 'string', 'max:2000']], ['memo.required' => '내용을 입력해 주세요.']);
        AdminLog::record('ORDER', '처리 결과 기록', $claim, $data['memo']);

        return response()->json(['message' => '기록했습니다.']);
    }

    private function actions(object $c): array
    {
        $id = $c->id;
        $act = fn (string $label, string $decision, array $extra = [], bool $danger = false) => ['label' => $label, 'url' => "/admin/claims/$id/decide", 'reason' => true, 'danger' => $danger,
            'fields' => array_merge([['name' => 'decision', 'type' => 'hidden', 'value' => $decision]], $extra)];
        $a = [];

        if ($c->claim_status === 'REQUESTED') {
            $a[] = $act(match ($c->claim_type) {
                'CANCEL' => '취소 승인(환불)', 'RETURN' => '반품 승인', default => '교환 승인'
            }, 'approve');
            $a[] = $act('거절', 'reject', [['name' => 'reject_reason', 'label' => '거절 사유 (구매자에게 보입니다)', 'type' => 'textarea', 'required' => true]], true);
        }
        if ($c->claim_status === 'PICKING_UP') {
            $a[] = $act($c->claim_type === 'RETURN' ? '상품 확인(환불 처리)' : '상품 확인', 'receive');
        }
        if ($c->claim_status === 'APPROVED' && $c->claim_type === 'EXCHANGE') {
            $a[] = $act('교환 상품 발송', 'ship', [['name' => 'tracking_number', 'label' => '운송장 번호', 'required' => true]]);
            $a[] = $act('교환 완료', 'complete');
        }

        return $a;
    }

    private function deadline(object $c): string
    {
        if ($c->claim_status !== 'REQUESTED') {
            return '-';
        }
        $due = Carbon::parse($c->requested_at)->addDays(self::DEADLINE_DAYS);

        return AdminPage::date($due, 'm-d H:i').($due->isPast() ? ' (기한 초과)' : '');
    }

    private function badge(object $c): array
    {
        $tone = match ($c->claim_status) {
            'REQUESTED' => $c->requested_at && Carbon::parse($c->requested_at)->addDays(self::DEADLINE_DAYS)->isPast() ? 'bad' : 'warn', 'REJECTED' => 'bad', 'COMPLETED' => 'ok', default => 'info',
        };

        return AdminPage::badge(StatusLabel::name('claim', $c->claim_status), $tone);
    }

    private function decisionLabel(string $d): string
    {
        return ['approve' => '승인', 'reject' => '거절', 'receive' => '상품 확인', 'ship' => '교환 발송', 'complete' => '완료'][$d] ?? $d;
    }
}
