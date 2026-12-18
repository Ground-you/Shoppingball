<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminLog;
use App\Support\AdminPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 택배사와 쇼핑몰 공통 정책 값 */
class PolicyController extends Controller
{
    /** key => [라벨, 입력 형태, 기본값] */
    private const POLICIES = [
        'default_shipping_fee' => ['기본 배송비(원)', 'number', '3000'], 'free_shipping_threshold' => ['무료배송 기준 금액(원)', 'number', '50000'],
        'return_period_days' => ['반품 가능 기간(일)', 'number', '7'], 'exchange_period_days' => ['교환 가능 기간(일)', 'number', '7'],
        'cancel_policy' => ['취소 정책 안내', 'textarea', '결제 후 판매자가 발송하기 전까지 취소할 수 있습니다.'], 'point_valid_months' => ['적립금 유효기간(개월)', 'number', '12'],
        'notify_order' => ['주문 알림 사용', 'checkbox', '1'], 'notify_shipping' => ['배송 알림 사용', 'checkbox', '1'], 'notify_claim' => ['클레임 알림 사용', 'checkbox', '1'],
    ];

    public function index(Request $request)
    {
        $tab = $request->query('tab') === 'carriers' ? 'carriers' : 'policies';
        $tabs = collect(['policies' => '기본 정책', 'carriers' => '택배사'])->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/policies?tab=$key", 'active' => $tab === $key])->values()->all();

        return $tab === 'carriers' ? $this->carriers($tabs) : $this->policies($tabs);
    }

    public function save(Request $request)
    {
        $rules = [];
        foreach (self::POLICIES as $key => [$label, $type]) {
            $rules[$key] = $type === 'number' ? ['nullable', 'integer', 'min:0', 'max:99999999'] : ($type === 'checkbox' ? ['nullable', 'boolean'] : ['nullable', 'string', 'max:2000']);
        }
        $data = $request->validate($rules, ['*.integer' => '숫자로 입력해 주세요.', '*.min' => '0 이상으로 입력해 주세요.']);
        foreach (self::POLICIES as $key => [$label, $type]) {
            $value = $type === 'checkbox' ? ((bool) ($data[$key] ?? false) ? '1' : '0') : (string) ($data[$key] ?? '');
            DB::table('shop_policies')->updateOrInsert(['policy_key' => $key], ['policy_value' => $value, 'updated_by_admin_id' => Auth::guard('admin')->id(), 'updated_at' => now(), 'created_at' => now()]);
        }
        AdminLog::record('SETTING', '쇼핑몰 정책 변경', ['ShopPolicy', 0], null, AdminLog::reason());

        return response()->json(['message' => '정책을 저장했습니다.']);
    }

    public function storeCarrier(Request $request)
    {
        $data = $this->carrierData($request, null);
        $id = DB::table('carriers')->insertGetId($data + ['is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        AdminLog::record('SETTING', '택배사 등록', ['Carrier', $id], $data['carrier_name'], AdminLog::reason());

        return response()->json(['message' => '등록했습니다.']);
    }

    public function updateCarrier(Request $request, int $carrier)
    {
        $row = $this->carrier($carrier);
        $data = $this->carrierData($request, $row);
        DB::table('carriers')->where('id', $carrier)->update($data + ['updated_at' => now()]);
        AdminLog::record('SETTING', '택배사 수정', ['Carrier', $carrier], $data['carrier_name'], AdminLog::reason());

        return response()->json(['message' => '수정했습니다.']);
    }

    public function toggleCarrier(int $carrier)
    {
        $row = $this->carrier($carrier);
        DB::table('carriers')->where('id', $carrier)->update(['is_active' => ! $row->is_active, 'updated_at' => now()]);
        AdminLog::record('SETTING', $row->is_active ? '택배사 사용 중지' : '택배사 사용 재개', ['Carrier', $carrier], $row->carrier_name, AdminLog::reason());

        return response()->json(['message' => '변경했습니다.']);
    }

    public function destroyCarrier(int $carrier)
    {
        $row = $this->carrier($carrier);
        if (DB::table('shipments')->where('carrier_id', $carrier)->exists()) {
            throw ValidationException::withMessages(['carrier' => '이미 배송에 쓰인 택배사는 삭제할 수 없습니다. 사용 중지로 바꿔 주세요.']);
        }
        DB::table('carriers')->where('id', $carrier)->delete();
        AdminLog::record('SETTING', '택배사 삭제', ['Carrier', $carrier], $row->carrier_name, AdminLog::reason());

        return response()->json(['message' => '삭제했습니다.']);
    }

    private function policies(array $tabs)
    {
        $saved = DB::table('shop_policies')->pluck('policy_value', 'policy_key');
        $get = fn ($key) => $saved[$key] ?? self::POLICIES[$key][2];
        $fields = [];
        foreach (self::POLICIES as $key => [$label, $type]) {
            $fields[] = ['name' => $key, 'label' => $label, 'type' => $type, 'value' => $type === 'checkbox' ? $get($key) === '1' : $get($key)];
        }

        return AdminPage::render('AdminDetail', [
            'section' => 'policies', 'title' => '정책 설정', 'tabs' => $tabs,
            'actions' => [['label' => '정책 수정', 'url' => '/admin/policies', 'reason' => true, 'fields' => $fields]],
            'sections' => [
                ['title' => '쇼핑몰 공통 정책', 'kv' => collect(self::POLICIES)->map(fn ($def, $key) => ['label' => $def[0], 'value' => $def[1] === 'checkbox' ? ($get($key) === '1' ? '사용' : '사용 안 함') : ($get($key) === '' ? '-' : $get($key))])->values()->all()],
                ['title' => '안내', 'kv' => [
                    ['label' => '적용 범위', 'value' => '여기 값은 운영 기준을 기록해 두는 용도입니다. 판매자별 배송비·반품 기간은 판매자가 정책 화면에서, 수수료율은 정산·수수료 메뉴에서, 약관은 콘텐츠 메뉴에서 관리합니다.'],
                ]],
            ],
        ]);
    }

    private function carriers(array $tabs)
    {
        $query = DB::table('carriers')->orderBy('id');
        $list = AdminPage::paginate($query, function ($c) {
            $actions = [['label' => '수정', 'url' => "/admin/policies/carriers/{$c->id}", 'reason' => true, 'fields' => $this->carrierFields($c)],
                ['label' => $c->is_active ? '사용 중지' : '사용 재개', 'url' => "/admin/policies/carriers/{$c->id}/toggle", 'reason' => true],
                ['label' => '삭제', 'url' => "/admin/policies/carriers/{$c->id}/delete", 'danger' => true, 'reason' => true, 'confirm' => '배송에 쓰인 적이 없는 택배사만 삭제됩니다.']];

            return ['id' => $c->id, 'code' => $c->carrier_code, 'name' => $c->carrier_name, 'url' => $c->tracking_url_template ?: '-', 'state' => AdminPage::badge($c->is_active ? '사용 중' : '중지', $c->is_active ? 'ok' : 'bad'), '_actions' => $actions];
        });

        return AdminPage::render('AdminList', [
            'section' => 'policies', 'title' => '택배사 관리', 'tabs' => $tabs, 'subtitle' => '사용 중인 택배사만 판매자 발송 화면에 나옵니다. 배송조회 주소의 {tracking_number} 자리에 운송장 번호가 들어갑니다.',
            'columns' => [['key' => 'code', 'label' => '코드'], ['key' => 'name', 'label' => '택배사'], ['key' => 'url', 'label' => '배송조회 주소', 'type' => 'long'], ['key' => 'state', 'label' => '상태', 'type' => 'badge']],
            'query' => ['tab' => 'carriers'], 'createAction' => ['label' => '택배사 등록', 'url' => '/admin/policies/carriers', 'fields' => $this->carrierFields(null)],
        ] + $list);
    }

    private function carrierFields(?object $c): array
    {
        return [['name' => 'carrier_code', 'label' => '코드 (영문, 예: CJ)', 'value' => $c?->carrier_code, 'required' => true], ['name' => 'carrier_name', 'label' => '택배사명', 'value' => $c?->carrier_name, 'required' => true],
            ['name' => 'tracking_url_template', 'label' => '배송조회 주소', 'value' => $c?->tracking_url_template, 'placeholder' => 'https://example.com/track?no={tracking_number}']];
    }

    private function carrierData(Request $request, ?object $existing): array
    {
        $unique = 'unique:carriers,carrier_code'.($existing ? ",{$existing->id}" : '');

        return $request->validate(['carrier_code' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/', $unique], 'carrier_name' => ['required', 'string', 'max:50'], 'tracking_url_template' => ['nullable', 'regex:#^https?://\S+$#', 'max:500']],
            ['carrier_code.required' => '코드를 입력해 주세요.', 'carrier_code.regex' => '코드는 영문·숫자·-·_ 만 쓸 수 있습니다.', 'carrier_code.unique' => '이미 있는 코드입니다.', 'carrier_name.required' => '택배사명을 입력해 주세요.', 'tracking_url_template.regex' => '배송조회 주소는 https:// 로 시작하는 주소여야 합니다.']);
    }

    private function carrier(int $id): object
    {
        $row = DB::table('carriers')->where('id', $id)->first();
        abort_unless($row, 404);

        return $row;
    }
}
