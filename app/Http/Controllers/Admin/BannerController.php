<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\PublicUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BannerController extends Controller
{
    private const PLACEMENTS = ['MAIN' => '메인 배너', 'POPUP' => '팝업'];

    public function index(Request $request)
    {
        $placement = $request->query('tab') === 'POPUP' ? 'POPUP' : 'MAIN';
        $tabs = collect(self::PLACEMENTS)->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/banners?tab=$key", 'active' => $placement === $key])->values()->all();

        $query = DB::table('banners')->where('placement', $placement)->orderBy('display_order')->orderByDesc('id');
        $total = (clone $query)->count();
        $page = min(AdminPage::page(), max(1, (int) ceil($total / AdminPage::PER_PAGE)));

        $rows = $query->forPage($page, AdminPage::PER_PAGE)->get()->map(function ($b) {
            return [
                'id' => $b->id, 'image' => $b->image_url, 'title' => $b->title, 'link' => $b->link_url ?: '-',
                'term' => ($b->starts_at ? AdminPage::date($b->starts_at) : '바로').' ~ '.($b->ends_at ? AdminPage::date($b->ends_at) : '종료일 없음'),
                'order' => $b->display_order, 'state' => $this->state($b),
                '_actions' => [
                    ['label' => '수정', 'url' => "/admin/banners/{$b->id}", 'fields' => $this->fields($b, false)],
                    ['label' => $b->is_public ? '숨기기' : '공개하기', 'url' => "/admin/banners/{$b->id}/toggle", 'reason' => true],
                    ['label' => '삭제', 'url' => "/admin/banners/{$b->id}/delete", 'danger' => true, 'confirm' => '삭제하면 되돌릴 수 없습니다.', 'reason' => true],
                ],
            ];
        })->all();

        return AdminPage::render('AdminList', [
            'section' => 'banners', 'title' => '배너·팝업 관리',
            'subtitle' => '메인 배너는 홈 화면 큰 배너로, 팝업은 홈에 처음 들어올 때 뜹니다. 노출 기간과 순서를 정합니다. 메인 배너를 하나도 등록하지 않으면 기본 배너가 나옵니다.',
            'tabs' => $tabs,
            'columns' => [['key' => 'image', 'label' => '이미지', 'type' => 'image'], ['key' => 'title', 'label' => '제목'], ['key' => 'link', 'label' => '이동 주소'], ['key' => 'term', 'label' => '노출 기간'], ['key' => 'order', 'label' => '순서'], ['key' => 'state', 'label' => '상태', 'type' => 'badge']],
            'rows' => $rows, 'total' => $total, 'page' => $page, 'lastPage' => max(1, (int) ceil($total / AdminPage::PER_PAGE)),
            'createAction' => ['label' => $placement === 'POPUP' ? '팝업 등록' : '배너 등록', 'url' => '/admin/banners', 'fields' => array_merge([['name' => 'placement', 'label' => '위치', 'type' => 'select', 'value' => $placement, 'options' => AdminPage::options(self::PLACEMENTS, false)]], $this->fields(null, true))],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, true);
        $id = DB::table('banners')->insertGetId($this->payload($data, $request) + ['created_at' => now(), 'updated_at' => now()]);
        AdminLog::record('CONTENT', ($data['placement'] === 'POPUP' ? '팝업' : '메인 배너').' 등록', ['Banner', $id], $data['title'], AdminLog::reason());

        return response()->json(['message' => '등록했습니다.']);
    }

    public function update(Request $request, int $banner)
    {
        $row = DB::table('banners')->find($banner) ?? abort(404);
        $data = $this->validated($request, false);
        $payload = $this->payload($data, $request, $row->image_url) + ['updated_at' => now()];
        DB::table('banners')->where('id', $banner)->update($payload);
        if ($request->hasFile('image')) {
            PublicUpload::delete($row->image_url);
        }
        AdminLog::record('CONTENT', '배너 수정', ['Banner', $banner], $data['title'], AdminLog::reason());

        return response()->json(['message' => '수정했습니다.']);
    }

    public function toggle(int $banner)
    {
        $row = DB::table('banners')->find($banner) ?? abort(404);
        DB::table('banners')->where('id', $banner)->update(['is_public' => ! $row->is_public, 'updated_at' => now()]);
        AdminLog::record('CONTENT', $row->is_public ? '배너 숨김' : '배너 공개', ['Banner', $banner], $row->title, AdminLog::reason());

        return response()->json(['message' => '바꿨습니다.']);
    }

    public function destroy(int $banner)
    {
        $row = DB::table('banners')->find($banner) ?? abort(404);
        DB::table('banners')->where('id', $banner)->delete();
        PublicUpload::delete($row->image_url);
        AdminLog::record('CONTENT', '배너 삭제', ['Banner', $banner], $row->title, AdminLog::reason());

        return response()->json(['message' => '삭제했습니다.']);
    }

    private function state(object $b): array
    {
        if (! $b->is_public) {
            return AdminPage::badge('비공개', 'bad');
        }
        $now = now();
        if ($b->starts_at && $now->lt($b->starts_at)) {
            return AdminPage::badge('노출 예정', 'warn');
        }
        if ($b->ends_at && $now->gt($b->ends_at)) {
            return AdminPage::badge('기간 종료', 'info');
        }

        return AdminPage::badge('노출 중', 'ok');
    }

    private function fields(?object $b, bool $creating): array
    {
        $dt = fn ($v) => $v ? Carbon::parse($v)->format('Y-m-d\TH:i') : '';

        return [
            ['name' => 'title', 'label' => '제목', 'value' => $b->title ?? '', 'required' => true],
            ['name' => 'image', 'label' => $creating ? '이미지' : '이미지 (바꿀 때만 선택)', 'type' => 'file'],
            ['name' => 'link_url', 'label' => '눌렀을 때 이동할 주소', 'value' => $b->link_url ?? '', 'placeholder' => '/products 또는 https://...'],
            ['name' => 'starts_at', 'label' => '노출 시작', 'type' => 'datetime-local', 'value' => $dt($b->starts_at ?? null)],
            ['name' => 'ends_at', 'label' => '노출 종료', 'type' => 'datetime-local', 'value' => $dt($b->ends_at ?? null)],
            ['name' => 'display_order', 'label' => '순서 (작을수록 먼저)', 'type' => 'number', 'value' => $b->display_order ?? 0],
            ['name' => 'is_public', 'label' => '공개', 'type' => 'checkbox', 'value' => (bool) ($b->is_public ?? true)],
        ];
    }

    private function validated(Request $request, bool $creating): array
    {
        return $request->validate([
            'placement' => [$creating ? 'required' : 'nullable', 'in:MAIN,POPUP'],
            'title' => ['required', 'string', 'max:200'],
            'image' => [$creating ? 'required' : 'nullable', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
            'link_url' => ['nullable', 'string', 'max:500', 'regex:/^(\/|https?:\/\/)/'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_public' => ['nullable', 'boolean'],
        ], [
            'title.required' => '제목을 입력해 주세요.', 'image.required' => '이미지를 올려 주세요.', 'image.image' => '이미지 파일만 올릴 수 있습니다.',
            'image.max' => '이미지는 5MB 이하만 올릴 수 있습니다.', 'link_url.regex' => '이동 주소는 / 또는 http(s):// 로 시작해야 합니다.',
            'ends_at.after' => '노출 종료는 시작보다 뒤여야 합니다.',
        ]);
    }

    private function payload(array $data, Request $request, ?string $oldImage = null): array
    {
        $payload = [
            'title' => $data['title'], 'link_url' => $data['link_url'] ?? null, 'starts_at' => $data['starts_at'] ?? null, 'ends_at' => $data['ends_at'] ?? null,
            'display_order' => (int) ($data['display_order'] ?? 0), 'is_public' => (bool) ($data['is_public'] ?? false),
            'image_url' => $request->hasFile('image') ? PublicUpload::store($request->file('image'), 'content') : $oldImage,
        ];
        if (isset($data['placement'])) {
            $payload['placement'] = $data['placement'];
        }

        return $payload;
    }
}
