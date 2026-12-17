<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\PublicUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EventController extends Controller
{
    private const KINDS = ['EVENT' => '이벤트', 'EXHIBITION' => '기획전'];

    public function index(Request $request)
    {
        $kind = $request->query('tab') === 'EXHIBITION' ? 'EXHIBITION' : 'EVENT';
        $tabs = collect(self::KINDS)->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/events?tab=$key", 'active' => $kind === $key])->values()->all();

        $query = DB::table('events')->where('kind', $kind)->orderByDesc('id');
        $total = (clone $query)->count();
        $page = min(AdminPage::page(), max(1, (int) ceil($total / AdminPage::PER_PAGE)));

        $rows = $query->forPage($page, AdminPage::PER_PAGE)->get()->map(function ($e) {
            $state = $this->state($e);
            $actions = [['label' => '수정', 'url' => "/admin/events/{$e->id}", 'fields' => $this->fields($e, false)]];
            if ($state['text'] !== '종료') {
                $actions[] = ['label' => '종료', 'url' => "/admin/events/{$e->id}/end", 'reason' => true, 'confirm' => '지금 바로 종료합니다.'];
            }
            $actions[] = ['label' => $e->is_public ? '숨기기' : '공개하기', 'url' => "/admin/events/{$e->id}/toggle", 'reason' => true];
            $actions[] = ['label' => '삭제', 'url' => "/admin/events/{$e->id}/delete", 'danger' => true, 'confirm' => '삭제하면 되돌릴 수 없습니다.', 'reason' => true];

            return [
                'id' => $e->id, 'image' => $e->image_url, 'title' => $e->title, 'summary' => $e->summary ?: '-',
                'term' => ($e->starts_at ? AdminPage::date($e->starts_at) : '바로').' ~ '.($e->ends_at ? AdminPage::date($e->ends_at) : '종료일 없음'),
                'state' => $state, '_actions' => $actions,
            ];
        })->all();

        return AdminPage::render('AdminList', [
            'section' => 'events', 'title' => '이벤트·기획전 관리',
            'subtitle' => '진행 중인 항목은 쇼핑몰의 /events 페이지에 나옵니다.',
            'tabs' => $tabs,
            'columns' => [['key' => 'image', 'label' => '이미지', 'type' => 'image'], ['key' => 'title', 'label' => '제목'], ['key' => 'summary', 'label' => '요약', 'type' => 'long'], ['key' => 'term', 'label' => '기간'], ['key' => 'state', 'label' => '상태', 'type' => 'badge']],
            'rows' => $rows, 'total' => $total, 'page' => $page, 'lastPage' => max(1, (int) ceil($total / AdminPage::PER_PAGE)),
            'createAction' => ['label' => $kind === 'EXHIBITION' ? '기획전 등록' : '이벤트 등록', 'url' => '/admin/events', 'fields' => array_merge([['name' => 'kind', 'label' => '구분', 'type' => 'select', 'value' => $kind, 'options' => AdminPage::options(self::KINDS, false)]], $this->fields(null, true))],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, true);
        $id = DB::table('events')->insertGetId($this->payload($data, $request) + ['created_at' => now(), 'updated_at' => now()]);
        AdminLog::record('CONTENT', (self::KINDS[$data['kind']]).' 등록', ['Event', $id], $data['title'], AdminLog::reason());

        return response()->json(['message' => '등록했습니다.']);
    }

    public function update(Request $request, int $event)
    {
        $row = DB::table('events')->find($event) ?? abort(404);
        $data = $this->validated($request, false);
        DB::table('events')->where('id', $event)->update($this->payload($data, $request, $row->image_url) + ['updated_at' => now()]);
        if ($request->hasFile('image')) {
            PublicUpload::delete($row->image_url);
        }
        AdminLog::record('CONTENT', '이벤트·기획전 수정', ['Event', $event], $data['title'], AdminLog::reason());

        return response()->json(['message' => '수정했습니다.']);
    }

    public function end(int $event)
    {
        $row = DB::table('events')->find($event) ?? abort(404);
        if ($this->state($row)['text'] === '종료') {
            throw ValidationException::withMessages(['event' => '이미 종료되었습니다.']);
        }
        DB::table('events')->where('id', $event)->update(['ended_at' => now(), 'updated_at' => now()]);
        AdminLog::record('CONTENT', '이벤트·기획전 종료', ['Event', $event], $row->title, AdminLog::reason());

        return response()->json(['message' => '종료했습니다.']);
    }

    public function toggle(int $event)
    {
        $row = DB::table('events')->find($event) ?? abort(404);
        DB::table('events')->where('id', $event)->update(['is_public' => ! $row->is_public, 'updated_at' => now()]);
        AdminLog::record('CONTENT', $row->is_public ? '이벤트 숨김' : '이벤트 공개', ['Event', $event], $row->title, AdminLog::reason());

        return response()->json(['message' => '바꿨습니다.']);
    }

    public function destroy(int $event)
    {
        $row = DB::table('events')->find($event) ?? abort(404);
        DB::table('events')->where('id', $event)->delete();
        PublicUpload::delete($row->image_url);
        AdminLog::record('CONTENT', '이벤트·기획전 삭제', ['Event', $event], $row->title, AdminLog::reason());

        return response()->json(['message' => '삭제했습니다.']);
    }

    private function state(object $e): array
    {
        if ($e->ended_at || ($e->ends_at && now()->gt($e->ends_at))) {
            return AdminPage::badge('종료', 'info');
        }
        if (! $e->is_public) {
            return AdminPage::badge('비공개', 'bad');
        }
        if ($e->starts_at && now()->lt($e->starts_at)) {
            return AdminPage::badge('예정', 'warn');
        }

        return AdminPage::badge('진행 중', 'ok');
    }

    private function fields(?object $e, bool $creating): array
    {
        $dt = fn ($v) => $v ? Carbon::parse($v)->format('Y-m-d\TH:i') : '';

        return [
            ['name' => 'title', 'label' => '제목', 'value' => $e->title ?? '', 'required' => true],
            ['name' => 'summary', 'label' => '한 줄 요약', 'value' => $e->summary ?? ''],
            ['name' => 'content', 'label' => '내용', 'type' => 'textarea', 'value' => $e->content ?? ''],
            ['name' => 'image', 'label' => $creating ? '대표 이미지' : '대표 이미지 (바꿀 때만 선택)', 'type' => 'file'],
            ['name' => 'starts_at', 'label' => '시작', 'type' => 'datetime-local', 'value' => $dt($e->starts_at ?? null)],
            ['name' => 'ends_at', 'label' => '종료', 'type' => 'datetime-local', 'value' => $dt($e->ends_at ?? null)],
            ['name' => 'is_public', 'label' => '공개', 'type' => 'checkbox', 'value' => (bool) ($e->is_public ?? true)],
        ];
    }

    private function validated(Request $request, bool $creating): array
    {
        return $request->validate([
            'kind' => [$creating ? 'required' : 'nullable', 'in:EVENT,EXHIBITION'],
            'title' => ['required', 'string', 'max:200'],
            'summary' => ['nullable', 'string', 'max:300'],
            'content' => ['nullable', 'string', 'max:20000'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'is_public' => ['nullable', 'boolean'],
        ], ['title.required' => '제목을 입력해 주세요.', 'ends_at.after' => '종료는 시작보다 뒤여야 합니다.', 'image.image' => '이미지 파일만 올릴 수 있습니다.']);
    }

    private function payload(array $data, Request $request, ?string $oldImage = null): array
    {
        $payload = [
            'title' => $data['title'], 'summary' => $data['summary'] ?? null, 'content' => $data['content'] ?? null,
            'starts_at' => $data['starts_at'] ?? null, 'ends_at' => $data['ends_at'] ?? null, 'is_public' => (bool) ($data['is_public'] ?? false),
            'image_url' => $request->hasFile('image') ? PublicUpload::store($request->file('image'), 'content') : $oldImage,
        ];
        if (isset($data['kind'])) {
            $payload['kind'] = $data['kind'];
        }

        return $payload;
    }
}
