<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminLog;
use App\Support\AdminPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CouponController extends Controller
{
    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), ['all_shop', 'seller', 'active', 'stopped', 'usages'], true) ? $request->query('tab') : 'all';
        if ($tab === 'usages') {
            return $this->usages($request, $this->tabs($tab));
        }

        $query = DB::table('coupons')->leftJoin('sellers', 'sellers.id', '=', 'coupons.seller_id')->select('coupons.*', 'sellers.seller_name')->orderByDesc('coupons.id');
        match ($tab) {
            'all_shop' => $query->whereNull('coupons.seller_id'),
            'seller' => $query->whereNotNull('coupons.seller_id'),
            'active' => $query->where('coupons.status', 'ACTIVE'),
            'stopped' => $query->where('coupons.status', 'STOPPED'),
            default => null,
        };
        if ($request->filled('q')) {
            $term = '%'.addcslashes(trim($request->query('q')), '%_\\').'%';
            $query->where(fn ($q) => $q->where('coupons.code', 'ilike', $term)->orWhere('coupons.name', 'ilike', $term));
        }

        $list = AdminPage::paginate($query, function ($c) {
            $state = $this->state($c);
            $actions = [['label' => '수정', 'url' => "/admin/coupons/{$c->id}", 'fields' => $this->fields($c, false)]];
            $actions[] = $c->status === 'ACTIVE'
                ? ['label' => '발급 중지', 'url' => "/admin/coupons/{$c->id}/stop", 'reason' => true, 'confirm' => '이미 받은 사람도 더는 쓸 수 없게 됩니다.']
                : ['label' => '다시 시작', 'url' => "/admin/coupons/{$c->id}/resume", 'reason' => true];
            if ($c->used_count === 0) {
                $actions[] = ['label' => '삭제', 'url' => "/admin/coupons/{$c->id}/delete", 'danger' => true, 'confirm' => '사용 내역이 없는 쿠폰만 삭제할 수 있습니다.', 'reason' => true];
            }

            return [
                'id' => $c->id, 'code' => $c->code, 'name' => $c->name, 'scope' => $c->seller_name ? "판매자: {$c->seller_name}" : '전체 상품',
                'discount' => $c->discount_type === 'RATE' ? rtrim(rtrim($c->discount_value, '0'), '.').'%'.($c->max_discount_amount ? ' (최대 '.number_format((float) $c->max_discount_amount).'원)' : '') : number_format((float) $c->discount_value).'원',
                'min' => $c->min_order_amount, 'quantity' => $c->total_quantity === null ? "{$c->used_count} / 무제한" : "{$c->used_count} / {$c->total_quantity}",
                'term' => ($c->starts_at ? AdminPage::date($c->starts_at) : '바로').' ~ '.($c->ends_at ? AdminPage::date($c->ends_at) : '종료일 없음'), 'state' => $state, '_actions' => $actions,
            ];
        });

        return AdminPage::render('AdminList', [
            'section' => 'coupons', 'title' => '쿠폰·할인 코드', 'tabs' => $this->tabs($tab),
            'subtitle' => '여기서 만든 쿠폰의 발급·기간·수량·최소 주문 금액·최대 할인 규칙을 관리합니다. 주문서에 코드 입력란을 붙이는 작업은 결제 화면 쪽 변경이 필요해 아직 연결되지 않았습니다.',
            'filters' => [['name' => 'q', 'label' => '검색', 'placeholder' => '코드 또는 쿠폰명']], 'query' => $request->only(['tab', 'q']),
            'columns' => [['key' => 'code', 'label' => '할인 코드'], ['key' => 'name', 'label' => '쿠폰명'], ['key' => 'scope', 'label' => '적용 범위'], ['key' => 'discount', 'label' => '할인'], ['key' => 'min', 'label' => '최소 주문', 'type' => 'money'],
                ['key' => 'quantity', 'label' => '사용 / 수량'], ['key' => 'term', 'label' => '기간'], ['key' => 'state', 'label' => '상태', 'type' => 'badge']],
            'createAction' => ['label' => '쿠폰 만들기', 'url' => '/admin/coupons', 'fields' => $this->fields(null, true)],
        ] + $list);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        $id = DB::table('coupons')->insertGetId($data + ['status' => 'ACTIVE', 'created_by_admin_id' => Auth::guard('admin')->id(), 'created_at' => now(), 'updated_at' => now()]);
        AdminLog::record('COUPON', '쿠폰 생성', ['Coupon', $id], $data['code'].' / '.$data['name'], AdminLog::reason());

        return response()->json(['message' => '쿠폰을 만들었습니다.']);
    }

    public function update(Request $request, int $coupon)
    {
        $row = $this->find($coupon);
        $data = $this->validated($request, $row);
        if ($data['total_quantity'] !== null && $data['total_quantity'] < $row->used_count) {
            throw ValidationException::withMessages(['total_quantity' => "이미 {$row->used_count}개가 사용되어 그보다 적게 줄일 수 없습니다."]);
        }
        unset($data['code']);
        DB::table('coupons')->where('id', $coupon)->update($data + ['updated_at' => now()]);
        AdminLog::record('COUPON', '쿠폰 수정', ['Coupon', $coupon], $row->code, AdminLog::reason());

        return response()->json(['message' => '수정했습니다.']);
    }

    public function stop(int $coupon)
    {
        return $this->setStatus($coupon, 'STOPPED', '쿠폰 발급 중지');
    }

    public function resume(int $coupon)
    {
        return $this->setStatus($coupon, 'ACTIVE', '쿠폰 재개');
    }

    public function destroy(int $coupon)
    {
        $row = $this->find($coupon);
        if ($row->used_count > 0 || DB::table('coupon_usages')->where('coupon_id', $coupon)->exists()) {
            throw ValidationException::withMessages(['coupon' => '사용 내역이 있는 쿠폰은 삭제할 수 없습니다. 발급 중지를 이용해 주세요.']);
        }
        DB::table('coupons')->where('id', $coupon)->delete();
        AdminLog::record('COUPON', '쿠폰 삭제', ['Coupon', $coupon], $row->code, AdminLog::reason());

        return response()->json(['message' => '삭제했습니다.']);
    }

    private function usages(Request $request, array $tabs)
    {
        $query = DB::table('coupon_usages')->join('coupons', 'coupons.id', '=', 'coupon_usages.coupon_id')->leftJoin('orders', 'orders.id', '=', 'coupon_usages.order_id')->leftJoin('buyers', 'buyers.id', '=', 'coupon_usages.buyer_id')
            ->select('coupon_usages.*', 'coupons.code', 'coupons.name', 'orders.order_number', 'buyers.buyer_name')->orderByDesc('coupon_usages.id');
        if ($request->filled('q')) {
            $query->where('coupons.code', 'ilike', '%'.addcslashes(trim($request->query('q')), '%_\\').'%');
        }
        $list = AdminPage::paginate($query, fn ($u) => ['id' => $u->id, 'code' => $u->code, 'name' => $u->name, 'order' => $u->order_number ?: '-', 'orderHref' => $u->order_id ? "/admin/orders/{$u->order_id}" : null, 'buyer' => $u->buyer_name ?: '-', 'amount' => $u->discount_amount, 'at' => AdminPage::date($u->used_at)]);

        return AdminPage::render('AdminList', [
            'section' => 'coupons', 'title' => '쿠폰 사용 내역', 'tabs' => $tabs, 'filters' => [['name' => 'q', 'label' => '할인 코드']], 'query' => $request->only(['tab', 'q']),
            'columns' => [['key' => 'code', 'label' => '코드'], ['key' => 'name', 'label' => '쿠폰명'], ['key' => 'order', 'label' => '주문', 'type' => 'link'], ['key' => 'buyer', 'label' => '구매자'], ['key' => 'amount', 'label' => '할인 금액', 'type' => 'money'], ['key' => 'at', 'label' => '사용일']],
        ] + $list);
    }

    private function tabs(string $tab): array
    {
        return collect(['all' => '전체 쿠폰', 'all_shop' => '쇼핑몰 쿠폰', 'seller' => '판매자 쿠폰', 'active' => '발급 중', 'stopped' => '중지됨', 'usages' => '사용 내역'])
            ->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/coupons?tab=$key", 'active' => $tab === $key])->values()->all();
    }

    private function state(object $c): array
    {
        if ($c->status === 'STOPPED') {
            return AdminPage::badge('중지', 'bad');
        }
        if ($c->ends_at && $c->ends_at < now()) {
            return AdminPage::badge('기간 종료', 'info');
        }
        if ($c->starts_at && $c->starts_at > now()) {
            return AdminPage::badge('시작 전', 'warn');
        }
        if ($c->total_quantity !== null && $c->used_count >= $c->total_quantity) {
            return AdminPage::badge('소진', 'info');
        }

        return AdminPage::badge('발급 중', 'ok');
    }

    private function fields(?object $c, bool $creating): array
    {
        $sellers = array_merge([['value' => '', 'label' => '전체 상품 (쇼핑몰 쿠폰)']], DB::table('sellers')->where('status', 'APPROVED')->orderBy('seller_name')->get(['id', 'seller_name'])->map(fn ($s) => ['value' => (string) $s->id, 'label' => $s->seller_name])->all());
        $fmt = fn ($v) => $v ? date('Y-m-d\TH:i', strtotime((string) $v)) : '';

        return [
            ['name' => 'code', 'label' => '할인 코드 (영문·숫자, 수정 불가)', 'value' => $c?->code, 'required' => $creating, 'placeholder' => 'WELCOME10'],
            ['name' => 'name', 'label' => '쿠폰명', 'value' => $c?->name, 'required' => true],
            ['name' => 'seller_id', 'label' => '적용 범위', 'type' => 'select', 'value' => (string) ($c?->seller_id ?? ''), 'options' => $sellers],
            ['name' => 'discount_type', 'label' => '할인 방식', 'type' => 'select', 'value' => $c?->discount_type ?? 'RATE', 'options' => [['value' => 'RATE', 'label' => '정률(%)'], ['value' => 'AMOUNT', 'label' => '정액(원)']]],
            ['name' => 'discount_value', 'label' => '할인 값 (정률이면 1~100, 정액이면 원)', 'type' => 'number', 'value' => $c ? (float) $c->discount_value : null, 'required' => true],
            ['name' => 'min_order_amount', 'label' => '최소 주문 금액(원)', 'type' => 'number', 'value' => $c ? (int) $c->min_order_amount : 0],
            ['name' => 'max_discount_amount', 'label' => '최대 할인 금액(원, 정률일 때)', 'type' => 'number', 'value' => $c?->max_discount_amount ? (int) $c->max_discount_amount : null],
            ['name' => 'total_quantity', 'label' => '발급 수량 (비우면 무제한)', 'type' => 'number', 'value' => $c?->total_quantity],
            ['name' => 'starts_at', 'label' => '시작일시 (비우면 바로)', 'type' => 'datetime-local', 'value' => $fmt($c?->starts_at)],
            ['name' => 'ends_at', 'label' => '종료일시 (비우면 없음)', 'type' => 'datetime-local', 'value' => $fmt($c?->ends_at)],
        ];
    }

    private function validated(Request $request, ?object $existing): array
    {
        $rules = [
            'code' => [$existing ? 'nullable' : 'required', 'regex:/^[A-Za-z0-9_-]{3,30}$/', 'unique:coupons,code'],
            'name' => ['required', 'string', 'max:100'], 'seller_id' => ['nullable', 'integer', 'exists:sellers,id'],
            'discount_type' => ['required', 'in:RATE,AMOUNT'], 'discount_value' => ['required', 'numeric', 'min:1', 'max:99999999'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'], 'max_discount_amount' => ['nullable', 'numeric', 'min:1', 'max:99999999'],
            'total_quantity' => ['nullable', 'integer', 'min:1', 'max:99999999'], 'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after:starts_at'],
        ];
        $messages = ['code.required' => '할인 코드를 입력해 주세요.', 'code.regex' => '할인 코드는 영문·숫자·-·_ 3~30자로 입력해 주세요.', 'code.unique' => '이미 쓰는 할인 코드입니다.', 'name.required' => '쿠폰명을 입력해 주세요.',
            'discount_value.required' => '할인 값을 입력해 주세요.', 'ends_at.after' => '종료일시는 시작일시보다 뒤여야 합니다.'];
        if ($existing) {
            $rules['code'] = ['nullable'];
        }
        if ($request->filled('code')) {
            $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        }
        $data = $request->validate($rules, $messages);

        if ($data['discount_type'] === 'RATE' && (float) $data['discount_value'] > 100) {
            throw ValidationException::withMessages(['discount_value' => '정률 할인은 100%를 넘을 수 없습니다.']);
        }
        if ($data['discount_type'] === 'AMOUNT') {
            $data['max_discount_amount'] = null;
        }
        if ($data['discount_type'] === 'AMOUNT' && (float) ($data['min_order_amount'] ?? 0) > 0 && (float) $data['discount_value'] > (float) $data['min_order_amount']) {
            throw ValidationException::withMessages(['discount_value' => '정액 할인이 최소 주문 금액보다 클 수 없습니다.']);
        }

        return [
            'code' => strtoupper($data['code'] ?? $existing?->code), 'name' => $data['name'], 'seller_id' => $data['seller_id'] ?? null, 'discount_type' => $data['discount_type'], 'discount_value' => $data['discount_value'],
            'min_order_amount' => $data['min_order_amount'] ?? 0, 'max_discount_amount' => $data['max_discount_amount'] ?? null, 'total_quantity' => $data['total_quantity'] ?? null,
            'starts_at' => $data['starts_at'] ?? null, 'ends_at' => $data['ends_at'] ?? null,
        ];
    }

    private function find(int $id): object
    {
        $row = DB::table('coupons')->where('id', $id)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function setStatus(int $id, string $status, string $label)
    {
        $row = $this->find($id);
        DB::table('coupons')->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
        AdminLog::record('COUPON', $label, ['Coupon', $id], $row->code, AdminLog::reason());

        return response()->json(['message' => $label.' 처리했습니다.']);
    }
}
