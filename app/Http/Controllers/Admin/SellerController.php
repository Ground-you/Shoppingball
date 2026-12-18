<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Seller;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\OpenOrders;
use App\Support\StatusLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SellerController extends Controller
{
    private const STATUS = [
        'PENDING' => ['심사 중', 'warn'], 'APPROVED' => ['승인', 'ok'], 'REJECTED' => ['반려', 'bad'], 'SUSPENDED' => ['정지', 'bad'], 'WITHDRAWN' => ['해지', 'info'],
    ];

    public function index(Request $request)
    {
        $tab = $request->query('tab', 'all');
        $tabs = collect(['all' => '전체 판매자', 'PENDING' => '입점 신청', 'notices' => '보낸 공지'])
            ->map(fn ($label, $key) => ['label' => $label.($key === 'PENDING' ? ' ('.Seller::query()->where('status', 'PENDING')->count().')' : ''), 'href' => "/admin/sellers?tab=$key", 'active' => $tab === $key])->values()->all();

        if ($tab === 'notices') {
            return $this->notices($tabs);
        }

        $keyword = trim($request->string('q')->toString());
        $query = Seller::query()->withCount('stores')->latest('id');
        if ($tab === 'PENDING') {
            $query->where('status', 'PENDING');
        } elseif ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($keyword !== '') {
            $term = '%'.addcslashes($keyword, '%_\\').'%';
            $query->where(fn ($q) => $q->where('seller_name', 'ilike', $term)->orWhere('business_registration_number', 'like', $term)
                ->orWhere('representative_name', 'ilike', $term)->orWhere('contact_phone', 'like', $term));
        }

        $list = AdminPage::paginate($query, fn (Seller $seller) => [
            'id' => $seller->id,
            'seller_name' => $seller->seller_name, 'seller_nameHref' => "/admin/sellers/{$seller->id}",
            'business_registration_number' => $seller->business_registration_number,
            'representative_name' => $seller->representative_name,
            'contact_phone' => $seller->contact_phone,
            'status' => $this->badge($seller->status),
            'created_at' => AdminPage::date($seller->created_at, 'Y-m-d'),
            '_actions' => $this->actions($seller),
        ]);

        return AdminPage::render('AdminList', [
            'section' => 'sellers',
            'title' => $tab === 'PENDING' ? '입점 신청' : '판매자 목록',
            'subtitle' => '입점 심사와 판매자 계정 상태를 관리합니다. 판매자 이름을 누르면 사업자 정보, 상품, 주문, 정산 내역을 볼 수 있습니다.',
            'tabs' => $tabs,
            'filters' => array_values(array_filter([
                ['name' => 'q', 'label' => '검색', 'placeholder' => '판매자명, 사업자번호, 대표자, 연락처'],
                $tab === 'PENDING' ? null : ['name' => 'status', 'label' => '상태', 'type' => 'select', 'options' => AdminPage::options(collect(self::STATUS)->map(fn ($v) => $v[0])->all())],
            ])),
            'query' => $request->only(['tab', 'q', 'status']),
            'columns' => [
                ['key' => 'seller_name', 'label' => '판매자', 'type' => 'link'], ['key' => 'business_registration_number', 'label' => '사업자번호'],
                ['key' => 'representative_name', 'label' => '대표자'], ['key' => 'contact_phone', 'label' => '연락처'],
                ['key' => 'status', 'label' => '상태', 'type' => 'badge'], ['key' => 'created_at', 'label' => '신청일'],
            ],
            'topActions' => [$this->noticeAction(null)],
        ] + $list);
    }

    public function show(Seller $seller)
    {
        $storeIds = $seller->stores()->pluck('id')->all();
        $members = $seller->members()->get();
        $stores = $seller->stores()->get();

        $products = DB::table('products')->whereIn('store_id', $storeIds)->whereNull('deleted_at')->orderByDesc('id')->limit(20)->get();
        $orders = DB::table('orders')->whereIn('id', DB::table('order_items')->whereIn('store_id', $storeIds)->select('order_id'))
            ->where('order_status', '!=', 'PENDING_PAYMENT')->orderByDesc('ordered_at')->limit(20)->get();
        $settlements = DB::table('settlements')->where('seller_id', $seller->id)->orderByDesc('id')->limit(20)->get();
        $notices = DB::table('seller_notices')->where(fn ($q) => $q->where('seller_id', $seller->id)->orWhereNull('seller_id'))->orderByDesc('id')->limit(10)->get();

        $account = null;
        if ($seller->settlement_account_number_enc) {
            try {
                $number = Crypt::decryptString($seller->settlement_account_number_enc);
                $account = str_repeat('*', max(0, strlen($number) - 4)).substr($number, -4);
            } catch (\Throwable) {
                $account = '(확인할 수 없음)';
            }
        }

        $labels = StatusLabel::class;

        return AdminPage::render('AdminDetail', [
            'section' => 'sellers',
            'title' => $seller->seller_name,
            'back' => ['label' => '판매자 목록', 'href' => '/admin/sellers'],
            'actions' => $this->actions($seller, true),
            'sections' => [
                ['title' => '기본·사업자 정보', 'kv' => [
                    ['label' => '상태', 'value' => self::STATUS[$seller->status][0] ?? $seller->status],
                    ['label' => '사업자등록번호', 'value' => $seller->business_registration_number],
                    ['label' => '대표자', 'value' => $seller->representative_name], ['label' => '담당자', 'value' => $seller->manager_name],
                    ['label' => '연락처', 'value' => $seller->contact_phone], ['label' => '사업장 주소', 'value' => $seller->business_address],
                    ['label' => '사업자등록증', 'value' => $seller->business_license_file_url ?: '제출된 파일 없음'] + ($seller->business_license_file_url && str_starts_with((string) $seller->business_license_file_url, '/') ? ['href' => $seller->business_license_file_url, 'external' => true] : []),
                    ['label' => '신청일', 'value' => AdminPage::date($seller->created_at)],
                    ['label' => '심사일', 'value' => AdminPage::date($seller->reviewed_at) ?? '아직 심사 전'],
                    ['label' => '반려 사유', 'value' => $seller->reject_reason ?: '-'],
                    ['label' => '정산 계좌', 'value' => $seller->settlement_bank_name ? "{$seller->settlement_bank_name} {$account} ({$seller->settlement_account_holder})" : '-'],
                ]],
                ['title' => '판매자 계정', 'columns' => [['key' => 'name', 'label' => '이름'], ['key' => 'email', 'label' => '이메일'], ['key' => 'role', 'label' => '역할'], ['key' => 'status', 'label' => '상태'], ['key' => 'last', 'label' => '마지막 로그인']],
                    'rows' => $members->map(fn ($m) => ['id' => $m->id, 'name' => $m->member_name, 'email' => $m->login_email, 'role' => $m->member_role === 'OWNER' ? '대표' : '직원', 'status' => $m->status === 'ACTIVE' ? '사용 중' : '잠김', 'last' => AdminPage::date($m->last_login_at)])->all()],
                ['title' => '스토어', 'columns' => [['key' => 'name', 'label' => '스토어'], ['key' => 'status', 'label' => '운영 상태']],
                    'rows' => $stores->map(fn ($s) => ['id' => $s->id, 'name' => $s->store_name, 'status' => ['OPEN' => '영업 중', 'CLOSED' => '휴업', 'SUSPENDED' => '운영 정지'][$s->operation_status] ?? $s->operation_status])->all()],
                ['title' => '판매 상품 (최근 20개)', 'columns' => [['key' => 'name', 'label' => '상품', 'type' => 'link'], ['key' => 'price', 'label' => '판매가', 'type' => 'money'], ['key' => 'sale', 'label' => '판매 상태'], ['key' => 'approval', 'label' => '승인']],
                    'rows' => $products->map(fn ($p) => ['id' => $p->id, 'name' => $p->product_name, 'nameHref' => "/admin/products/{$p->id}", 'price' => $p->sale_price, 'sale' => ['ON_SALE' => '판매 중', 'SOLD_OUT' => '품절', 'STOPPED' => '판매 중지', 'DRAFT' => '임시저장'][$p->sale_status] ?? $p->sale_status, 'approval' => ['PENDING' => '승인 대기', 'APPROVED' => '승인', 'REJECTED' => '반려'][$p->approval_status] ?? $p->approval_status])->all()],
                ['title' => '주문 (최근 20건)', 'columns' => [['key' => 'number', 'label' => '주문번호', 'type' => 'link'], ['key' => 'amount', 'label' => '결제금액', 'type' => 'money'], ['key' => 'status', 'label' => '상태'], ['key' => 'at', 'label' => '주문일']],
                    'rows' => $orders->map(fn ($o) => ['id' => $o->id, 'number' => $o->order_number, 'numberHref' => "/admin/orders/{$o->id}", 'amount' => $o->final_payment_amount, 'status' => $labels::name('order', $o->order_status), 'at' => AdminPage::date($o->ordered_at)])->all()],
                ['title' => '정산 내역', 'columns' => [['key' => 'period', 'label' => '기간'], ['key' => 'sales', 'label' => '판매금액', 'type' => 'money'], ['key' => 'commission', 'label' => '수수료', 'type' => 'money'], ['key' => 'amount', 'label' => '정산금액', 'type' => 'money'], ['key' => 'status', 'label' => '상태']],
                    'rows' => $settlements->map(fn ($s) => ['id' => $s->id, 'period' => AdminPage::date($s->period_start_at, 'Y-m-d').' ~ '.AdminPage::date($s->period_end_at, 'Y-m-d'), 'sales' => $s->total_sales_amount, 'commission' => $s->commission_amount, 'amount' => $s->settlement_amount, 'status' => ['PENDING' => '정산 대기', 'APPROVED' => '승인', 'PAID' => '지급 완료', 'ON_HOLD' => '보류'][$s->settlement_status] ?? $s->settlement_status])->all()],
                ['title' => '이 판매자가 받은 공지', 'actions' => [$this->noticeAction($seller->id)], 'columns' => [['key' => 'title', 'label' => '제목'], ['key' => 'target', 'label' => '대상'], ['key' => 'at', 'label' => '보낸 일시']],
                    'rows' => $notices->map(fn ($n) => ['id' => $n->id, 'title' => $n->title, 'target' => $n->seller_id ? '이 판매자' : '전체 판매자', 'at' => AdminPage::date($n->created_at)])->all()],
            ],
        ]);
    }

    public function approve(Seller $seller)
    {
        $this->expect($seller, ['PENDING', 'REJECTED'], '심사 중이거나 반려된 판매자만 승인할 수 있습니다.');
        $seller->update(['status' => 'APPROVED', 'reviewed_by_admin_id' => Auth::guard('admin')->id(), 'reviewed_at' => now(), 'reject_reason' => null]);
        AdminLog::record('SELLER', '입점 승인', $seller, $seller->seller_name, AdminLog::reason());

        return response()->json(['message' => '승인했습니다.']);
    }

    public function reject(Request $request, Seller $seller)
    {
        $data = $request->validate(['reject_reason' => ['required', 'string', 'min:2', 'max:200']], ['reject_reason.required' => '반려 사유를 입력해 주세요.']);
        $this->expect($seller, ['PENDING'], '심사 중인 판매자만 반려할 수 있습니다.');
        $seller->update(['status' => 'REJECTED', 'reviewed_by_admin_id' => Auth::guard('admin')->id(), 'reviewed_at' => now(), 'reject_reason' => $data['reject_reason']]);
        AdminLog::record('SELLER', '입점 반려', $seller, $seller->seller_name.' / '.$data['reject_reason'], AdminLog::reason());

        return response()->json(['message' => '반려했습니다.']);
    }

    public function suspend(Seller $seller)
    {
        $this->expect($seller, ['APPROVED'], '승인된 판매자만 정지할 수 있습니다.');
        DB::transaction(function () use ($seller) {
            $seller->update(['status' => 'SUSPENDED']);
            $seller->stores()->update(['operation_status' => 'SUSPENDED']);
        });
        AdminLog::record('SELLER', '판매자 계정 정지', $seller, $seller->seller_name, AdminLog::reason());

        return response()->json(['message' => '정지했습니다. 로그인과 상품 노출이 막힙니다.']);
    }

    public function restore(Seller $seller)
    {
        $this->expect($seller, ['SUSPENDED'], '정지된 판매자만 해제할 수 있습니다.');
        DB::transaction(function () use ($seller) {
            $seller->update(['status' => 'APPROVED']);
            $seller->stores()->where('operation_status', 'SUSPENDED')->update(['operation_status' => 'OPEN']);
        });
        AdminLog::record('SELLER', '판매자 정지 해제', $seller, $seller->seller_name, AdminLog::reason());

        return response()->json(['message' => '정지를 풀었습니다.']);
    }

    public function stopSales(Seller $seller)
    {
        $this->expect($seller, ['APPROVED'], '승인된 판매자만 판매를 중지할 수 있습니다.');
        $seller->stores()->update(['operation_status' => 'SUSPENDED']);
        AdminLog::record('SELLER', '판매자 판매 중지', $seller, $seller->seller_name, AdminLog::reason());

        return response()->json(['message' => '판매를 중지했습니다. 상품이 쇼핑몰에 보이지 않습니다.']);
    }

    public function resumeSales(Seller $seller)
    {
        $this->expect($seller, ['APPROVED'], '승인된 판매자만 판매를 다시 열 수 있습니다.');
        $seller->stores()->where('operation_status', 'SUSPENDED')->update(['operation_status' => 'OPEN']);
        AdminLog::record('SELLER', '판매자 판매 재개', $seller, $seller->seller_name, AdminLog::reason());

        return response()->json(['message' => '판매를 다시 열었습니다.']);
    }

    public function terminate(Seller $seller)
    {
        $this->expect($seller, ['APPROVED', 'SUSPENDED'], '이미 해지되었거나 심사 중인 판매자입니다.');
        $open = OpenOrders::forStore($seller->stores()->pluck('id')->all());
        if ($open > 0) {
            throw ValidationException::withMessages(['seller' => "처리가 끝나지 않은 주문이 {$open}건 있어 해지할 수 없습니다. 주문을 모두 처리한 뒤 다시 시도해 주세요."]);
        }
        DB::transaction(function () use ($seller) {
            $seller->update(['status' => 'WITHDRAWN']);
            $seller->stores()->update(['operation_status' => 'CLOSED']);
            $seller->members()->update(['status' => 'LOCKED']);
        });
        AdminLog::record('SELLER', '판매자 계정 해지', $seller, $seller->seller_name, AdminLog::reason());

        return response()->json(['message' => '해지했습니다.']);
    }

    public function sendNotice(Request $request)
    {
        $data = $request->validate([
            'seller_id' => ['nullable', 'integer', 'exists:sellers,id'],
            'title' => ['required', 'string', 'max:200'],
            'content' => ['required', 'string', 'max:5000'],
        ], ['title.required' => '제목을 입력해 주세요.', 'content.required' => '내용을 입력해 주세요.']);

        DB::table('seller_notices')->insert([
            'seller_id' => $data['seller_id'] ?? null, 'title' => $data['title'], 'content' => $data['content'],
            'admin_account_id' => Auth::guard('admin')->id(), 'created_at' => now(),
        ]);
        AdminLog::record('SELLER', '판매자 공지 발송', ['Seller', $data['seller_id'] ?? null], $data['title'], AdminLog::reason());

        return response()->json(['message' => '공지를 보냈습니다.']);
    }

    private function notices(array $tabs)
    {
        $query = DB::table('seller_notices')->leftJoin('sellers', 'sellers.id', '=', 'seller_notices.seller_id')
            ->leftJoin('admin_accounts', 'admin_accounts.id', '=', 'seller_notices.admin_account_id')
            ->select('seller_notices.*', 'sellers.seller_name', 'admin_accounts.admin_name')->orderByDesc('seller_notices.id');
        $total = (clone $query)->count();
        $page = min(AdminPage::page(), max(1, (int) ceil($total / AdminPage::PER_PAGE)));
        $rows = $query->forPage($page, AdminPage::PER_PAGE)->get()->map(fn ($n) => [
            'id' => $n->id, 'title' => $n->title, 'content' => $n->content, 'target' => $n->seller_name ?? '전체 판매자',
            'admin' => $n->admin_name ?? '-', 'created_at' => AdminPage::date($n->created_at),
        ])->all();

        return AdminPage::render('AdminList', [
            'section' => 'sellers', 'title' => '보낸 공지', 'tabs' => $tabs, 'topActions' => [$this->noticeAction(null)],
            'columns' => [['key' => 'title', 'label' => '제목'], ['key' => 'content', 'label' => '내용', 'type' => 'long'], ['key' => 'target', 'label' => '대상'], ['key' => 'admin', 'label' => '보낸 관리자'], ['key' => 'created_at', 'label' => '보낸 일시']],
            'rows' => $rows, 'total' => $total, 'page' => $page, 'lastPage' => max(1, (int) ceil($total / AdminPage::PER_PAGE)),
        ]);
    }

    private function noticeAction(?int $sellerId): array
    {
        return [
            'label' => $sellerId ? '이 판매자에게 공지' : '판매자에게 공지 보내기', 'url' => '/admin/sellers/notice', 'reason' => false,
            'fields' => [
                ['name' => 'seller_id', 'label' => '대상 (비우면 모든 판매자)', 'type' => $sellerId ? 'hidden' : 'number', 'value' => $sellerId ?? '', 'placeholder' => '판매자 번호'],
                ['name' => 'title', 'label' => '제목', 'required' => true], ['name' => 'content', 'label' => '내용', 'type' => 'textarea', 'required' => true],
            ],
        ];
    }

    private function actions(Seller $seller, bool $detail = false): array
    {
        $id = $seller->id;
        $a = [];
        $reasonAction = fn (string $label, string $path, string $confirm, bool $danger = false) => ['label' => $label, 'url' => "/admin/sellers/$id/$path", 'reason' => true, 'confirm' => $confirm, 'danger' => $danger];

        if (in_array($seller->status, ['PENDING', 'REJECTED'], true)) {
            $a[] = $reasonAction('승인', 'approve', '입점을 승인합니다.');
        }
        if ($seller->status === 'PENDING') {
            $a[] = ['label' => '반려', 'url' => "/admin/sellers/$id/reject", 'reason' => true, 'danger' => true, 'fields' => [['name' => 'reject_reason', 'label' => '반려 사유 (판매자에게 보입니다)', 'type' => 'textarea', 'required' => true]]];
        }
        if ($seller->status === 'APPROVED') {
            $a[] = $reasonAction('판매 중지', 'stop-sales', '상품이 쇼핑몰에 보이지 않게 합니다. 로그인은 그대로 됩니다.');
            $a[] = $reasonAction('계정 정지', 'suspend', '로그인과 상품 노출을 모두 막습니다.', true);
        }
        if ($seller->status === 'SUSPENDED') {
            $a[] = $reasonAction('정지 해제', 'restore', '정지를 풀고 판매를 다시 엽니다.');
        }
        if (in_array($seller->status, ['APPROVED', 'SUSPENDED'], true)) {
            $a[] = $reasonAction('계정 해지', 'terminate', '판매자 계정을 해지합니다. 되돌릴 수 없습니다.', true);
        }
        if ($detail && $seller->status === 'APPROVED' && $seller->stores()->where('operation_status', 'SUSPENDED')->exists()) {
            $a[] = $reasonAction('판매 재개', 'resume-sales', '중지했던 판매를 다시 엽니다.');
        }

        return $a;
    }

    private function expect(Seller $seller, array $statuses, string $message): void
    {
        if (! in_array($seller->status, $statuses, true)) {
            throw ValidationException::withMessages(['seller' => $message]);
        }
    }

    private function badge(string $status): array
    {
        [$text, $tone] = self::STATUS[$status] ?? [$status, 'info'];

        return AdminPage::badge($text, $tone);
    }
}
