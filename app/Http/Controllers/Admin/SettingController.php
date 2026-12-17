<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\PublicUpload;
use App\Support\SettlementBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 쇼핑몰 기본 정보(shop_settings) */
class SettingController extends Controller
{
    public function index()
    {
        $s = $this->row();
        $kv = fn (string $label, $value) => ['label' => $label, 'value' => ($value === null || $value === '') ? '-' : (string) $value];

        return AdminPage::render('AdminDetail', [
            'section' => 'settings', 'title' => '쇼핑몰 설정',
            'actions' => [['label' => '설정 수정', 'url' => '/admin/settings', 'reason' => true, 'fields' => [
                ['name' => 'shop_name', 'label' => '쇼핑몰명', 'value' => $s->shop_name, 'required' => true],
                ['name' => 'logo', 'label' => '로고 이미지 (바꿀 때만 선택)', 'type' => 'file'],
                ['name' => 'business_registration_number', 'label' => '사업자등록번호', 'value' => $s->business_registration_number],
                ['name' => 'representative_name', 'label' => '대표자명', 'value' => $s->representative_name],
                ['name' => 'business_address', 'label' => '사업장 주소', 'value' => $s->business_address],
                ['name' => 'customer_service_phone', 'label' => '고객센터 전화', 'value' => $s->customer_service_phone],
                ['name' => 'customer_service_email', 'label' => '고객센터 이메일', 'value' => $s->customer_service_email],
                ['name' => 'customer_service_hours', 'label' => '고객센터 운영시간', 'value' => $s->customer_service_hours],
                ['name' => 'default_commission_rate', 'label' => '기본 수수료율(%) — 0이면 환경설정 값('.((float) config('shop.fee_rate') * 100).'%) 사용', 'type' => 'number', 'value' => (float) $s->default_commission_rate],
            ]]],
            'sections' => [['title' => '기본 정보', 'kv' => [
                $kv('쇼핑몰명', $s->shop_name), $kv('사업자등록번호', $s->business_registration_number), $kv('대표자명', $s->representative_name), $kv('사업장 주소', $s->business_address),
                $kv('고객센터 전화', $s->customer_service_phone), $kv('고객센터 이메일', $s->customer_service_email), $kv('운영시간', $s->customer_service_hours),
                ['label' => '기본 수수료율', 'value' => rtrim(rtrim(number_format(SettlementBuilder::defaultRate(), 2), '0'), '.').'% (판매자·카테고리별 설정이 있으면 그쪽이 우선)'],
                $kv('로고', $s->logo_url),
            ]]],
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'shop_name' => ['required', 'string', 'max:100'], 'business_registration_number' => ['nullable', 'string', 'max:20'], 'representative_name' => ['nullable', 'string', 'max:50'], 'business_address' => ['nullable', 'string', 'max:255'],
            'customer_service_phone' => ['nullable', 'string', 'max:30'], 'customer_service_email' => ['nullable', 'email', 'max:100'], 'customer_service_hours' => ['nullable', 'string', 'max:100'],
            'default_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'], 'logo' => ['nullable', 'image', 'max:3072'],
        ], ['shop_name.required' => '쇼핑몰명을 입력해 주세요.', 'customer_service_email.email' => '이메일 형식이 올바르지 않습니다.']);

        $s = $this->row();
        $payload = collect($data)->except('logo')->all();
        $payload['default_commission_rate'] = $data['default_commission_rate'] ?? 0;
        if ($request->hasFile('logo')) {
            $payload['logo_url'] = PublicUpload::store($request->file('logo'), 'content');
            if ($s->logo_url) {
                PublicUpload::delete($s->logo_url);
            }
        }
        DB::table('shop_settings')->where('id', $s->id)->update($payload + ['updated_at' => now()]);
        AdminLog::record('SETTING', '쇼핑몰 설정 변경', ['ShopSetting', $s->id], implode(', ', array_keys($payload)), AdminLog::reason());

        return response()->json(['message' => '저장했습니다.']);
    }

    private function row(): object
    {
        $row = DB::table('shop_settings')->orderBy('id')->first();
        if (! $row) {
            $id = DB::table('shop_settings')->insertGetId(['shop_name' => 'Shoppingball', 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('shop_settings')->find($id);
        }

        return $row;
    }
}
