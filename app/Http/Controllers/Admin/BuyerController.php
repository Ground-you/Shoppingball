<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Buyer;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\StatusLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BuyerController extends Controller
{
    private const STATUSES = ['ACTIVE' => ['정상', 'ok'], 'SUSPENDED' => ['정지', 'bad'], 'DORMANT' => ['휴면', 'warn'], 'WITHDRAWN' => ['탈퇴', 'info']];

    public function index(Request $request)
    {
        $tab = array_key_exists((string) $request->query('tab'), self::STATUSES) ? $request->query('tab') : 'all';
        $tabs = collect(['all' => '전체 회원'] + collect(self::STATUSES)->map(fn ($v) => $v[0])->all())
            ->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/buyers?tab=$key", 'active' => $tab === $key])->values()->all();

        $query = DB::table('buyers')->whereNull('deleted_at')
            ->selectRaw('buyers.*, (select count(*) from orders where orders.buyer_id = buyers.id and orders.order_status not in (\'PENDING_PAYMENT\')) as order_count')
            ->orderByDesc('id');
        if ($tab !== 'all') {
            $query->where('status', $tab);
        }
        if ($request->filled('q')) {
            $term = '%'.addcslashes(trim($request->query('q')), '%_\\').'%';
            $query->where(fn ($q) => $q->where('buyer_name', 'ilike', $term)->orWhere('login_id', 'ilike', $term)->orWhere('email', 'ilike', $term)->orWhere('phone', 'like', $term)->orWhere('nickname', 'ilike', $term));
        }
        AdminPage::dateRange($query, 'created_at', $request->query('from'), $request->query('to'));

        $list = AdminPage::paginate($query, fn ($b) => [
            'id' => $b->id, 'name' => $b->buyer_name, 'nameHref' => "/admin/buyers/{$b->id}", 'login' => $b->login_id, 'email' => $b->email, 'phone' => $b->phone ?: '-', 'orders' => $b->order_count,
            'status' => AdminPage::badge(self::STATUSES[$b->status][0] ?? $b->status, self::STATUSES[$b->status][1] ?? 'info'), 'joined' => AdminPage::date($b->created_at, 'Y-m-d'), 'last' => AdminPage::date($b->last_login_at) ?? '-',
        ]);

        return AdminPage::render('AdminList', [
            'section' => 'buyers', 'title' => '구매자 관리', 'tabs' => $tabs,
            'filters' => [['name' => 'q', 'label' => '검색', 'placeholder' => '이름, 아이디, 이메일, 전화, 닉네임'], ['name' => 'from', 'label' => '가입일 시작', 'type' => 'date'], ['name' => 'to', 'label' => '가입일 끝', 'type' => 'date']],
            'query' => $request->only(['tab', 'q', 'from', 'to']),
            'columns' => [['key' => 'name', 'label' => '이름', 'type' => 'link'], ['key' => 'login', 'label' => '아이디'], ['key' => 'email', 'label' => '이메일'], ['key' => 'phone', 'label' => '전화'], ['key' => 'orders', 'label' => '주문 수'],
                ['key' => 'status', 'label' => '상태', 'type' => 'badge'], ['key' => 'joined', 'label' => '가입일'], ['key' => 'last', 'label' => '마지막 접속']],
            'exportUrl' => '/admin/buyers/export',
        ] + $list);
    }

    public function show(int $buyer)
    {
        $b = Buyer::query()->findOrFail($buyer);
        $orders = DB::table('orders')->where('buyer_id', $b->id)->where('order_status', '!=', 'PENDING_PAYMENT')->orderByDesc('ordered_at')->limit(20)->get();
        $inquiries = DB::table('inquiries')->where('buyer_id', $b->id)->orderByDesc('id')->limit(20)->get();
        $reviews = DB::table('reviews')->join('products', 'products.id', '=', 'reviews.product_id')->where('reviews.buyer_id', $b->id)->orderByDesc('reviews.id')->limit(20)->get(['reviews.*', 'products.product_name']);
        $memos = DB::table('admin_memos')->leftJoin('admin_accounts', 'admin_accounts.id', '=', 'admin_memos.admin_account_id')->where('target_type', 'Buyer')->where('target_id', $b->id)->orderByDesc('admin_memos.id')->get(['admin_memos.*', 'admin_accounts.admin_name']);
        $logs = DB::table('admin_activity_logs')->where('target_type', 'Buyer')->where('target_id', $b->id)->orderByDesc('id')->limit(30)->get();
        $spent = (float) DB::table('orders')->where('buyer_id', $b->id)->whereNotIn('order_status', ['PENDING_PAYMENT', 'CANCELED'])->sum('final_payment_amount');

        return AdminPage::render('AdminDetail', [
            'section' => 'buyers', 'title' => $b->buyer_name.' ('.$b->login_id.')', 'back' => ['label' => '구매자 목록', 'href' => '/admin/buyers'],
            'actions' => $this->actions($b),
            'sections' => [
                ['title' => '회원 정보', 'kv' => [
                    ['label' => '상태', 'value' => self::STATUSES[$b->status][0] ?? $b->status], ['label' => '이메일', 'value' => $b->email], ['label' => '전화', 'value' => $b->phone ?: '-'], ['label' => '닉네임', 'value' => $b->nickname ?: '-'],
                    ['label' => '가입일', 'value' => AdminPage::date($b->created_at)], ['label' => '마지막 접속', 'value' => AdminPage::date($b->last_login_at) ?? '-'], ['label' => '마케팅 수신', 'value' => $b->marketing_consent ? '동의' : '미동의'],
                    ['label' => '누적 결제액', 'value' => number_format($spent).'원'], ['label' => '정지·휴면 사유', 'value' => $b->status_reason ?: '-'],
                ]],
                ['title' => '주문 내역 (최근 20건)', 'columns' => [['key' => 'number', 'label' => '주문번호', 'type' => 'link'], ['key' => 'amount', 'label' => '금액', 'type' => 'money'], ['key' => 'status', 'label' => '상태'], ['key' => 'at', 'label' => '주문일']],
                    'rows' => $orders->map(fn ($o) => ['id' => $o->id, 'number' => $o->order_number, 'numberHref' => "/admin/orders/{$o->id}", 'amount' => $o->final_payment_amount, 'status' => StatusLabel::name('order', $o->order_status), 'at' => AdminPage::date($o->ordered_at)])->all()],
                ['title' => '문의 내역', 'columns' => [['key' => 'title', 'label' => '제목', 'type' => 'link'], ['key' => 'status', 'label' => '상태'], ['key' => 'at', 'label' => '접수일']],
                    'rows' => $inquiries->map(fn ($i) => ['id' => $i->id, 'title' => $i->title, 'titleHref' => '/admin/inquiries?q='.urlencode($i->title), 'status' => InquiryController::STATUSES[$i->status] ?? $i->status, 'at' => AdminPage::date($i->created_at)])->all()],
                ['title' => '리뷰 내역', 'columns' => [['key' => 'product', 'label' => '상품'], ['key' => 'rating', 'label' => '별점'], ['key' => 'content', 'label' => '내용', 'type' => 'long'], ['key' => 'state', 'label' => '상태']],
                    'rows' => $reviews->map(fn ($r) => ['id' => $r->id, 'product' => $r->product_name, 'rating' => str_repeat('★', (int) $r->rating), 'content' => $r->content, 'state' => $r->hidden_at ? '숨김' : '공개'])->all()],
                ['title' => '메모', 'actions' => [['label' => '메모 작성', 'url' => "/admin/buyers/{$b->id}/memo", 'fields' => [['name' => 'memo', 'label' => '메모', 'type' => 'textarea', 'required' => true]]]],
                    'columns' => [['key' => 'at', 'label' => '일시'], ['key' => 'who', 'label' => '작성자'], ['key' => 'memo', 'label' => '메모']],
                    'rows' => $memos->map(fn ($m) => ['id' => $m->id, 'at' => AdminPage::date($m->created_at), 'who' => $m->admin_name, 'memo' => $m->memo])->all()],
                ['title' => '관리자 활동 기록', 'columns' => [['key' => 'at', 'label' => '일시'], ['key' => 'who', 'label' => '관리자'], ['key' => 'what', 'label' => '내용']],
                    'rows' => $logs->map(fn ($l) => ['id' => $l->id, 'at' => AdminPage::date($l->created_at, 'Y-m-d H:i:s'), 'who' => $l->admin_name, 'what' => $l->action.($l->detail ? " — {$l->detail}" : '').($l->reason ? " (사유: {$l->reason})" : '')])->all()],
            ],
        ]);
    }

    public function suspend(Request $request, int $buyer)
    {
        $data = $request->validate(['status_reason' => ['required', 'string', 'max:300']], ['status_reason.required' => '정지 사유를 입력해 주세요.']);

        return $this->setStatus($buyer, ['ACTIVE', 'DORMANT'], 'SUSPENDED', '구매자 정지', $data['status_reason']);
    }

    public function dormant(Request $request, int $buyer)
    {
        return $this->setStatus($buyer, ['ACTIVE'], 'DORMANT', '구매자 휴면 전환', $request->input('status_reason'));
    }

    public function restore(int $buyer)
    {
        return $this->setStatus($buyer, ['SUSPENDED', 'DORMANT'], 'ACTIVE', '구매자 정지·휴면 해제', null);
    }

    public function withdraw(int $buyer)
    {
        $b = Buyer::query()->findOrFail($buyer);
        if ($b->status === 'WITHDRAWN') {
            throw ValidationException::withMessages(['buyer' => '이미 탈퇴한 회원입니다.']);
        }
        $open = DB::table('orders')->where('buyer_id', $b->id)->whereIn('order_status', ['PAID', 'ACCEPTED', 'PREPARING', 'SHIPPING'])->exists()
            || DB::table('order_claims')->join('orders', 'orders.id', '=', 'order_claims.order_id')->where('orders.buyer_id', $b->id)->whereIn('claim_status', ['REQUESTED', 'APPROVED', 'PICKING_UP'])->exists();
        if ($open) {
            throw ValidationException::withMessages(['buyer' => '처리 중인 주문이나 반품·교환 요청이 있어 탈퇴시킬 수 없습니다. 정지로 먼저 막아 주세요.']);
        }

        $label = $b->login_id;
        $hasHistory = DB::table('orders')->where('buyer_id', $b->id)->exists() || DB::table('reviews')->where('buyer_id', $b->id)->exists();
        if ($hasHistory) {
            $b->forceFill(['status' => 'WITHDRAWN', 'login_id' => 'withdrawn_'.$b->id, 'email' => 'withdrawn_'.$b->id.'@deleted.local', 'buyer_name' => '탈퇴회원', 'nickname' => null, 'phone' => null, 'password_hash' => Str::password(32)])->save();
            $b->delete();
        } else {
            $b->forceDelete();
        }
        AdminLog::record('MEMBER', '구매자 강제 탈퇴', ['Buyer', $buyer], $label, AdminLog::reason());

        return response()->json(['message' => '탈퇴 처리했습니다.']);
    }

    public function notice(Request $request, int $buyer)
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:100'], 'body' => ['required', 'string', 'max:2000']], ['title.required' => '제목을 입력해 주세요.', 'body.required' => '내용을 입력해 주세요.']);
        abort_unless(Buyer::query()->whereKey($buyer)->exists(), 404);
        DB::table('buyer_notices')->insert($data + ['buyer_id' => $buyer, 'admin_account_id' => Auth::guard('admin')->id(), 'created_at' => now()]);
        AdminLog::record('MEMBER', '구매자 알림 발송', ['Buyer', $buyer], $data['title']);

        return response()->json(['message' => '알림을 남겼습니다.']);
    }

    public function memo(Request $request, int $buyer)
    {
        $data = $request->validate(['memo' => ['required', 'string', 'max:2000']], ['memo.required' => '메모를 입력해 주세요.']);
        abort_unless(Buyer::query()->whereKey($buyer)->exists(), 404);
        DB::table('admin_memos')->insert(['target_type' => 'Buyer', 'target_id' => $buyer, 'memo' => $data['memo'], 'admin_account_id' => Auth::guard('admin')->id(), 'created_at' => now()]);
        AdminLog::record('MEMBER', '구매자 메모 작성', ['Buyer', $buyer]);

        return response()->json(['message' => '메모를 남겼습니다.']);
    }

    public function export()
    {
        $rows = DB::table('buyers')->whereNull('deleted_at')->orderByDesc('id')->limit(10000)->get(['id', 'buyer_name', 'login_id', 'email', 'phone', 'status', 'created_at'])
            ->map(fn ($b) => [$b->id, $b->buyer_name, $b->login_id, $b->email, $b->phone, self::STATUSES[$b->status][0] ?? $b->status, AdminPage::date($b->created_at, 'Y-m-d')]);

        return AdminPage::csv('buyers.csv', ['번호', '이름', '아이디', '이메일', '전화', '상태', '가입일'], $rows);
    }

    private function actions(Buyer $b): array
    {
        $id = $b->id;
        $a = [];
        if ($b->status === 'ACTIVE') {
            $a[] = ['label' => '휴면 전환', 'url' => "/admin/buyers/$id/dormant", 'reason' => true, 'fields' => [['name' => 'status_reason', 'label' => '사유', 'type' => 'textarea']]];
        }
        if (in_array($b->status, ['ACTIVE', 'DORMANT'], true)) {
            $a[] = ['label' => '이용 정지', 'url' => "/admin/buyers/$id/suspend", 'danger' => true, 'reason' => true, 'fields' => [['name' => 'status_reason', 'label' => '정지 사유', 'type' => 'textarea', 'required' => true]]];
        }
        if (in_array($b->status, ['SUSPENDED', 'DORMANT'], true)) {
            $a[] = ['label' => '정지·휴면 해제', 'url' => "/admin/buyers/$id/restore", 'reason' => true];
        }
        if ($b->status !== 'WITHDRAWN') {
            $a[] = ['label' => '알림 보내기', 'url' => "/admin/buyers/$id/notice", 'fields' => [['name' => 'title', 'label' => '제목', 'required' => true], ['name' => 'body', 'label' => '내용', 'type' => 'textarea', 'required' => true]]];
            $a[] = ['label' => '강제 탈퇴', 'url' => "/admin/buyers/$id/withdraw", 'danger' => true, 'reason' => true, 'confirm' => '개인정보가 지워지고 되돌릴 수 없습니다.'];
        }

        return $a;
    }

    private function setStatus(int $id, array $from, string $to, string $label, ?string $reasonText)
    {
        $b = Buyer::query()->findOrFail($id);
        if (! in_array($b->status, $from, true)) {
            throw ValidationException::withMessages(['buyer' => '현재 상태에서는 할 수 없는 작업입니다.']);
        }
        $b->forceFill(['status' => $to, 'status_reason' => $to === 'ACTIVE' ? null : $reasonText])->save();
        AdminLog::record('MEMBER', $label, $b, $reasonText, AdminLog::reason());

        return response()->json(['message' => $label.' 처리했습니다.']);
    }
}
