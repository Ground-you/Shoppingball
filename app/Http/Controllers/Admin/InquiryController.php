<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminLog;
use App\Support\AdminPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InquiryController extends Controller
{
    public const STATUSES = ['OPEN' => '접수', 'ANSWERED' => '답변 완료', 'CLOSED' => '종료'];

    private const CATEGORIES = ['ORDER' => '주문·결제', 'DELIVERY' => '배송', 'REFUND' => '취소·반품·교환', 'PRODUCT' => '상품', 'ACCOUNT' => '계정', 'ETC' => '기타'];

    private const CHANNELS = ['SITE' => '사이트', 'PHONE' => '전화', 'EMAIL' => '이메일', 'ADMIN' => '관리자 등록'];

    public function index(Request $request)
    {
        $tab = array_key_exists((string) $request->query('tab'), self::STATUSES) ? $request->query('tab') : 'all';
        $tabs = collect(['all' => '전체 문의'] + self::STATUSES)->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/inquiries?tab=$key", 'active' => $tab === $key])->values()->all();

        $query = DB::table('inquiries')->leftJoin('buyers', 'buyers.id', '=', 'inquiries.buyer_id')->leftJoin('sellers', 'sellers.id', '=', 'inquiries.seller_id')->leftJoin('orders', 'orders.id', '=', 'inquiries.order_id')
            ->select('inquiries.*', 'buyers.buyer_name', 'sellers.seller_name', 'orders.order_number')->orderByDesc('inquiries.id');
        if ($tab !== 'all') {
            $query->where('inquiries.status', $tab);
        }
        if ($request->filled('category')) {
            $query->where('inquiries.category', $request->query('category'));
        }
        if ($request->filled('q')) {
            $term = '%'.addcslashes(trim($request->query('q')), '%_\\').'%';
            $query->where(fn ($q) => $q->where('inquiries.title', 'ilike', $term)->orWhere('inquiries.content', 'ilike', $term)->orWhere('buyers.buyer_name', 'ilike', $term));
        }

        $list = AdminPage::paginate($query, function ($i) {
            $actions = [['label' => $i->status === 'OPEN' ? '답변하기' : '답변 수정', 'url' => "/admin/inquiries/{$i->id}/answer", 'reason' => false, 'fields' => [['name' => 'answer', 'label' => '답변', 'type' => 'textarea', 'required' => true, 'value' => $i->answer]]]];
            if ($i->status !== 'CLOSED') {
                $actions[] = ['label' => '종료', 'url' => "/admin/inquiries/{$i->id}/close", 'confirm' => '더 이상 답변하지 않고 종료합니다.'];
            }

            return [
                'id' => $i->id, 'title' => $i->title, 'category' => self::CATEGORIES[$i->category] ?? $i->category, 'channel' => self::CHANNELS[$i->channel] ?? $i->channel,
                'buyer' => $i->buyer_name ?: '-', 'buyerHref' => $i->buyer_id ? "/admin/buyers/{$i->buyer_id}" : null, 'seller' => $i->seller_name ?: '-', 'order' => $i->order_number ?: '-', 'orderHref' => $i->order_id ? "/admin/orders/{$i->order_id}" : null,
                'content' => $i->content, 'answer' => $i->answer ?: '-', 'status' => AdminPage::badge(self::STATUSES[$i->status] ?? $i->status, ['OPEN' => 'warn', 'ANSWERED' => 'ok'][$i->status] ?? 'info'), 'at' => AdminPage::date($i->created_at), '_actions' => $actions,
            ];
        });

        return AdminPage::render('AdminList', [
            'section' => 'inquiries', 'title' => '문의 관리', 'tabs' => $tabs,
            'subtitle' => '전화·이메일로 받은 문의를 직접 등록해 답변 기록을 남길 수 있습니다. (구매자가 사이트에서 직접 문의를 남기는 화면은 아직 없습니다.)',
            'filters' => [['name' => 'q', 'label' => '검색', 'placeholder' => '제목·내용·구매자'], ['name' => 'category', 'label' => '유형', 'type' => 'select', 'options' => AdminPage::options(self::CATEGORIES)]],
            'query' => $request->only(['tab', 'q', 'category']),
            'columns' => [['key' => 'title', 'label' => '제목'], ['key' => 'category', 'label' => '유형'], ['key' => 'channel', 'label' => '경로'], ['key' => 'buyer', 'label' => '구매자', 'type' => 'link'], ['key' => 'order', 'label' => '주문', 'type' => 'link'],
                ['key' => 'content', 'label' => '내용', 'type' => 'long'], ['key' => 'answer', 'label' => '답변', 'type' => 'long'], ['key' => 'status', 'label' => '상태', 'type' => 'badge'], ['key' => 'at', 'label' => '접수일']],
            'createAction' => ['label' => '문의 등록', 'url' => '/admin/inquiries', 'fields' => [
                ['name' => 'buyer_login_id', 'label' => '구매자 아이디 (모르면 비움)'], ['name' => 'order_number', 'label' => '주문번호 (선택)'],
                ['name' => 'category', 'label' => '유형', 'type' => 'select', 'options' => AdminPage::options(self::CATEGORIES, false)], ['name' => 'channel', 'label' => '접수 경로', 'type' => 'select', 'value' => 'PHONE', 'options' => AdminPage::options(self::CHANNELS, false)],
                ['name' => 'title', 'label' => '제목', 'required' => true], ['name' => 'content', 'label' => '내용', 'type' => 'textarea', 'required' => true]]],
        ] + $list);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'buyer_login_id' => ['nullable', 'string', 'max:50'], 'order_number' => ['nullable', 'string', 'max:30'], 'category' => ['required', 'in:'.implode(',', array_keys(self::CATEGORIES))],
            'channel' => ['required', 'in:'.implode(',', array_keys(self::CHANNELS))], 'title' => ['required', 'string', 'max:200'], 'content' => ['required', 'string', 'max:3000'],
        ], ['title.required' => '제목을 입력해 주세요.', 'content.required' => '내용을 입력해 주세요.']);

        $buyerId = null;
        if (! empty($data['buyer_login_id'])) {
            $buyerId = DB::table('buyers')->where('login_id', $data['buyer_login_id'])->value('id');
            if (! $buyerId) {
                throw ValidationException::withMessages(['buyer_login_id' => '해당 아이디의 구매자가 없습니다.']);
            }
        }
        $orderId = null;
        if (! empty($data['order_number'])) {
            $orderId = DB::table('orders')->where('order_number', $data['order_number'])->value('id');
            if (! $orderId) {
                throw ValidationException::withMessages(['order_number' => '해당 주문번호가 없습니다.']);
            }
        }
        $id = DB::table('inquiries')->insertGetId(['buyer_id' => $buyerId, 'order_id' => $orderId, 'category' => $data['category'], 'channel' => $data['channel'], 'title' => $data['title'], 'content' => $data['content'], 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        AdminLog::record('COMMUNITY', '문의 등록', ['Inquiry', $id], $data['title']);

        return response()->json(['message' => '문의를 등록했습니다.']);
    }

    public function answer(Request $request, int $inquiry)
    {
        $data = $request->validate(['answer' => ['required', 'string', 'max:3000']], ['answer.required' => '답변을 입력해 주세요.']);
        $row = $this->find($inquiry);
        if ($row->status === 'CLOSED') {
            throw ValidationException::withMessages(['inquiry' => '종료된 문의에는 답변할 수 없습니다.']);
        }
        DB::table('inquiries')->where('id', $inquiry)->update(['answer' => $data['answer'], 'status' => 'ANSWERED', 'answered_by_admin_id' => Auth::guard('admin')->id(), 'answered_at' => now(), 'updated_at' => now()]);
        AdminLog::record('COMMUNITY', '문의 답변', ['Inquiry', $inquiry], $row->title);

        return response()->json(['message' => '답변을 저장했습니다.']);
    }

    public function close(int $inquiry)
    {
        $row = $this->find($inquiry);
        DB::table('inquiries')->where('id', $inquiry)->update(['status' => 'CLOSED', 'updated_at' => now()]);
        AdminLog::record('COMMUNITY', '문의 종료', ['Inquiry', $inquiry], $row->title);

        return response()->json(['message' => '종료했습니다.']);
    }

    private function find(int $id): object
    {
        $row = DB::table('inquiries')->where('id', $id)->first();
        abort_unless($row, 404);

        return $row;
    }
}
