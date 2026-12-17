<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\PublicUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** 공지사항, FAQ, 약관, 이미지 보관함 */
class ContentController extends Controller
{
    public const TERM_TYPES = ['TERMS' => '이용약관', 'PRIVACY' => '개인정보처리방침', 'SELLER' => '판매자 이용약관', 'MARKETING' => '마케팅 수신 동의'];

    private const TABS = ['notices' => '공지사항', 'faqs' => 'FAQ', 'terms' => '약관', 'images' => '이미지 관리'];

    public function index(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::TABS) ? $request->query('tab') : 'notices';
        $tabs = collect(self::TABS)->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/contents?tab=$key", 'active' => $tab === $key])->values()->all();

        return match ($tab) {
            'faqs' => $this->faqs($tabs),
            'terms' => $this->terms($tabs),
            'images' => $this->images($tabs),
            default => $this->notices($tabs),
        };
    }

    // ---- 공지사항 ----
    private function notices(array $tabs)
    {
        $query = DB::table('notices')->whereNull('deleted_at')->orderByDesc('id');
        $list = $this->page($query, fn ($n) => [
            'id' => $n->id, 'title' => $n->title, 'content' => $n->content, 'published_at' => AdminPage::date($n->published_at) ?? '-',
            'state' => AdminPage::badge($n->is_public ? '공개' : '비공개', $n->is_public ? 'ok' : 'bad'),
            '_actions' => [
                ['label' => '수정', 'url' => "/admin/contents/notices/{$n->id}", 'reason' => true, 'fields' => $this->noticeFields($n)],
                ['label' => $n->is_public ? '숨기기' : '공개하기', 'url' => "/admin/contents/notices/{$n->id}/toggle", 'reason' => true],
                ['label' => '삭제', 'url' => "/admin/contents/notices/{$n->id}/delete", 'danger' => true, 'confirm' => '공지를 삭제합니다.', 'reason' => true],
            ],
        ]);

        return AdminPage::render('AdminList', [
            'section' => 'contents', 'title' => '공지사항', 'subtitle' => '공개한 공지는 쇼핑몰의 /notices 페이지에 나옵니다.', 'tabs' => $tabs,
            'columns' => [['key' => 'title', 'label' => '제목'], ['key' => 'content', 'label' => '내용', 'type' => 'long'], ['key' => 'published_at', 'label' => '게시일'], ['key' => 'state', 'label' => '상태', 'type' => 'badge']],
            'createAction' => ['label' => '공지 작성', 'url' => '/admin/contents/notices', 'reason' => true, 'fields' => $this->noticeFields(null)],
        ] + $list);
    }

    private function noticeFields(?object $n): array
    {
        return [
            ['name' => 'title', 'label' => '제목', 'value' => $n->title ?? '', 'required' => true],
            ['name' => 'content', 'label' => '내용', 'type' => 'textarea', 'value' => $n->content ?? '', 'required' => true],
            ['name' => 'is_public', 'label' => '공개', 'type' => 'checkbox', 'value' => (bool) ($n->is_public ?? true)],
        ];
    }

    public function storeNotice(Request $request)
    {
        $data = $this->noticeData($request);
        $id = DB::table('notices')->insertGetId($data + ['published_at' => $data['is_public'] ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
        AdminLog::record('CONTENT', '공지 작성', ['Notice', $id], $data['title'], AdminLog::reason());

        return response()->json(['message' => '작성했습니다.']);
    }

    public function updateNotice(Request $request, int $notice)
    {
        $row = DB::table('notices')->whereNull('deleted_at')->find($notice) ?? abort(404);
        $data = $this->noticeData($request);
        DB::table('notices')->where('id', $notice)->update($data + ['published_at' => $data['is_public'] ? ($row->published_at ?? now()) : $row->published_at, 'updated_at' => now()]);
        AdminLog::record('CONTENT', '공지 수정', ['Notice', $notice], $data['title'], AdminLog::reason());

        return response()->json(['message' => '수정했습니다.']);
    }

    public function toggleNotice(int $notice)
    {
        $row = DB::table('notices')->whereNull('deleted_at')->find($notice) ?? abort(404);
        DB::table('notices')->where('id', $notice)->update(['is_public' => ! $row->is_public, 'published_at' => $row->published_at ?? now(), 'updated_at' => now()]);
        AdminLog::record('CONTENT', $row->is_public ? '공지 숨김' : '공지 공개', ['Notice', $notice], $row->title, AdminLog::reason());

        return response()->json(['message' => '바꿨습니다.']);
    }

    public function destroyNotice(int $notice)
    {
        $row = DB::table('notices')->whereNull('deleted_at')->find($notice) ?? abort(404);
        DB::table('notices')->where('id', $notice)->update(['deleted_at' => now()]);
        AdminLog::record('CONTENT', '공지 삭제', ['Notice', $notice], $row->title, AdminLog::reason());

        return response()->json(['message' => '삭제했습니다.']);
    }

    private function noticeData(Request $request): array
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:200'], 'content' => ['required', 'string', 'max:20000'], 'is_public' => ['nullable', 'boolean']],
            ['title.required' => '제목을 입력해 주세요.', 'content.required' => '내용을 입력해 주세요.']);

        return ['title' => $data['title'], 'content' => $data['content'], 'is_public' => (bool) ($data['is_public'] ?? false)];
    }

    // ---- FAQ ----
    private function faqs(array $tabs)
    {
        $query = DB::table('faqs')->whereNull('deleted_at')->orderBy('display_order')->orderBy('id');
        $list = $this->page($query, fn ($f) => [
            'id' => $f->id, 'question' => $f->question, 'answer' => $f->answer, 'order' => $f->display_order,
            'state' => AdminPage::badge($f->is_public ? '공개' : '비공개', $f->is_public ? 'ok' : 'bad'),
            '_actions' => [
                ['label' => '수정', 'url' => "/admin/contents/faqs/{$f->id}", 'reason' => true, 'fields' => $this->faqFields($f)],
                ['label' => $f->is_public ? '숨기기' : '공개하기', 'url' => "/admin/contents/faqs/{$f->id}/toggle", 'reason' => true],
                ['label' => '삭제', 'url' => "/admin/contents/faqs/{$f->id}/delete", 'danger' => true, 'confirm' => '삭제합니다.', 'reason' => true],
            ],
        ]);

        return AdminPage::render('AdminList', [
            'section' => 'contents', 'title' => '자주 묻는 질문(FAQ)', 'subtitle' => '공개한 질문은 쇼핑몰의 /faq 페이지에 순서대로 나옵니다.', 'tabs' => $tabs,
            'columns' => [['key' => 'question', 'label' => '질문', 'type' => 'long'], ['key' => 'answer', 'label' => '답변', 'type' => 'long'], ['key' => 'order', 'label' => '순서'], ['key' => 'state', 'label' => '상태', 'type' => 'badge']],
            'createAction' => ['label' => 'FAQ 등록', 'url' => '/admin/contents/faqs', 'reason' => true, 'fields' => $this->faqFields(null)],
        ] + $list);
    }

    private function faqFields(?object $f): array
    {
        return [
            ['name' => 'question', 'label' => '질문', 'type' => 'textarea', 'value' => $f->question ?? '', 'required' => true],
            ['name' => 'answer', 'label' => '답변', 'type' => 'textarea', 'value' => $f->answer ?? '', 'required' => true],
            ['name' => 'display_order', 'label' => '순서', 'type' => 'number', 'value' => $f->display_order ?? 0],
            ['name' => 'is_public', 'label' => '공개', 'type' => 'checkbox', 'value' => (bool) ($f->is_public ?? true)],
        ];
    }

    public function storeFaq(Request $request)
    {
        $data = $this->faqData($request);
        $id = DB::table('faqs')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
        AdminLog::record('CONTENT', 'FAQ 등록', ['Faq', $id], $data['question'], AdminLog::reason());

        return response()->json(['message' => '등록했습니다.']);
    }

    public function updateFaq(Request $request, int $faq)
    {
        DB::table('faqs')->whereNull('deleted_at')->find($faq) ?? abort(404);
        $data = $this->faqData($request);
        DB::table('faqs')->where('id', $faq)->update($data + ['updated_at' => now()]);
        AdminLog::record('CONTENT', 'FAQ 수정', ['Faq', $faq], $data['question'], AdminLog::reason());

        return response()->json(['message' => '수정했습니다.']);
    }

    public function toggleFaq(int $faq)
    {
        $row = DB::table('faqs')->whereNull('deleted_at')->find($faq) ?? abort(404);
        DB::table('faqs')->where('id', $faq)->update(['is_public' => ! $row->is_public, 'updated_at' => now()]);
        AdminLog::record('CONTENT', $row->is_public ? 'FAQ 숨김' : 'FAQ 공개', ['Faq', $faq], $row->question, AdminLog::reason());

        return response()->json(['message' => '바꿨습니다.']);
    }

    public function destroyFaq(int $faq)
    {
        $row = DB::table('faqs')->whereNull('deleted_at')->find($faq) ?? abort(404);
        DB::table('faqs')->where('id', $faq)->update(['deleted_at' => now()]);
        AdminLog::record('CONTENT', 'FAQ 삭제', ['Faq', $faq], $row->question, AdminLog::reason());

        return response()->json(['message' => '삭제했습니다.']);
    }

    private function faqData(Request $request): array
    {
        $data = $request->validate(['question' => ['required', 'string', 'max:2000'], 'answer' => ['required', 'string', 'max:10000'], 'display_order' => ['nullable', 'integer', 'min:0', 'max:9999'], 'is_public' => ['nullable', 'boolean']],
            ['question.required' => '질문을 입력해 주세요.', 'answer.required' => '답변을 입력해 주세요.']);

        return ['question' => $data['question'], 'answer' => $data['answer'], 'display_order' => (int) ($data['display_order'] ?? 0), 'is_public' => (bool) ($data['is_public'] ?? false)];
    }

    // ---- 약관 ----
    private function terms(array $tabs)
    {
        $query = DB::table('terms')->orderBy('term_type')->orderByDesc('effective_at');
        $list = $this->page($query, function ($t) {
            $effective = Carbon::parse($t->effective_at);

            return [
                'id' => $t->id, 'type' => self::TERM_TYPES[$t->term_type] ?? $t->term_type, 'version' => $t->version, 'title' => $t->title,
                'required' => $t->is_required ? '필수' : '선택', 'effective_at' => AdminPage::date($t->effective_at),
                'state' => $effective->isFuture() ? AdminPage::badge('시행 예정', 'warn') : AdminPage::badge('시행', 'ok'),
                '_actions' => [
                    ['label' => '수정', 'url' => "/admin/contents/terms/{$t->id}", 'reason' => true, 'fields' => $this->termFields($t, false)],
                    ['label' => '삭제', 'url' => "/admin/contents/terms/{$t->id}/delete", 'danger' => true, 'confirm' => '시행 전인 약관만 삭제할 수 있습니다.', 'reason' => true],
                ],
            ];
        });

        return AdminPage::render('AdminList', [
            'section' => 'contents', 'title' => '약관', 'tabs' => $tabs,
            'subtitle' => '같은 종류의 약관 중 가장 최근에 시행된 버전이 쇼핑몰(/terms, /privacy)에 나옵니다. 새 버전을 등록하면 시행일에 바뀝니다.',
            'columns' => [['key' => 'type', 'label' => '종류'], ['key' => 'version', 'label' => '버전'], ['key' => 'title', 'label' => '제목'], ['key' => 'required', 'label' => '필수'], ['key' => 'effective_at', 'label' => '시행일'], ['key' => 'state', 'label' => '상태', 'type' => 'badge']],
            'createAction' => ['label' => '약관 등록', 'url' => '/admin/contents/terms', 'reason' => true, 'fields' => $this->termFields(null, true)],
        ] + $list);
    }

    private function termFields(?object $t, bool $creating): array
    {
        $fields = [];
        if ($creating) {
            $fields[] = ['name' => 'term_type', 'label' => '종류', 'type' => 'select', 'value' => 'TERMS', 'options' => AdminPage::options(self::TERM_TYPES, false)];
            $fields[] = ['name' => 'version', 'label' => '버전', 'required' => true, 'placeholder' => '예: 1.1'];
        }

        return array_merge($fields, [
            ['name' => 'title', 'label' => '제목', 'value' => $t->title ?? '', 'required' => true],
            ['name' => 'content', 'label' => '내용', 'type' => 'textarea', 'value' => $t->content ?? '', 'required' => true],
            ['name' => 'is_required', 'label' => '필수 동의', 'type' => 'checkbox', 'value' => (bool) ($t->is_required ?? true)],
            ['name' => 'effective_at', 'label' => '시행일', 'type' => 'datetime-local', 'value' => $t ? Carbon::parse($t->effective_at)->format('Y-m-d\TH:i') : now()->format('Y-m-d\TH:i'), 'required' => true],
        ]);
    }

    public function storeTerm(Request $request)
    {
        $data = $request->validate([
            'term_type' => ['required', Rule::in(array_keys(self::TERM_TYPES))],
            'version' => ['required', 'string', 'max:20', Rule::unique('terms', 'version')->where('term_type', $request->input('term_type'))],
            'title' => ['required', 'string', 'max:200'], 'content' => ['required', 'string', 'max:100000'],
            'is_required' => ['nullable', 'boolean'], 'effective_at' => ['required', 'date'],
        ], ['version.unique' => '이 종류에 같은 버전이 이미 있습니다.', 'version.required' => '버전을 입력해 주세요.', 'title.required' => '제목을 입력해 주세요.', 'content.required' => '내용을 입력해 주세요.']);

        $id = DB::table('terms')->insertGetId([
            'term_type' => $data['term_type'], 'version' => $data['version'], 'title' => $data['title'], 'content' => $data['content'],
            'is_required' => (bool) ($data['is_required'] ?? false), 'announced_at' => now(), 'effective_at' => $data['effective_at'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        AdminLog::record('CONTENT', '약관 등록', ['Term', $id], "{$data['term_type']} v{$data['version']}", AdminLog::reason());

        return response()->json(['message' => '등록했습니다.']);
    }

    public function updateTerm(Request $request, int $term)
    {
        DB::table('terms')->find($term) ?? abort(404);
        $data = $request->validate(['title' => ['required', 'string', 'max:200'], 'content' => ['required', 'string', 'max:100000'], 'is_required' => ['nullable', 'boolean'], 'effective_at' => ['required', 'date']]);
        DB::table('terms')->where('id', $term)->update(['title' => $data['title'], 'content' => $data['content'], 'is_required' => (bool) ($data['is_required'] ?? false), 'effective_at' => $data['effective_at'], 'updated_at' => now()]);
        AdminLog::record('CONTENT', '약관 수정', ['Term', $term], $data['title'], AdminLog::reason());

        return response()->json(['message' => '수정했습니다.']);
    }

    public function destroyTerm(int $term)
    {
        $row = DB::table('terms')->find($term) ?? abort(404);
        if (Carbon::parse($row->effective_at)->isPast()) {
            throw ValidationException::withMessages(['term' => '이미 시행된 약관은 삭제할 수 없습니다. 새 버전을 등록해 주세요.']);
        }
        DB::table('terms')->where('id', $term)->delete();
        AdminLog::record('CONTENT', '약관 삭제', ['Term', $term], $row->title, AdminLog::reason());

        return response()->json(['message' => '삭제했습니다.']);
    }

    // ---- 이미지 관리 ----
    private function images(array $tabs)
    {
        $query = DB::table('content_images')->orderByDesc('id');
        $list = $this->page($query, fn ($i) => [
            'id' => $i->id, 'image' => $i->image_url, 'name' => $i->name ?: '-', 'url' => $i->image_url, 'created_at' => AdminPage::date($i->created_at),
            '_actions' => [['label' => '삭제', 'url' => "/admin/contents/images/{$i->id}/delete", 'danger' => true, 'confirm' => '이미지를 삭제합니다.', 'reason' => true]],
        ]);

        return AdminPage::render('AdminList', [
            'section' => 'contents', 'title' => '이미지 관리', 'tabs' => $tabs,
            'subtitle' => '공지·이벤트 등에 쓸 이미지를 올려 두고 주소를 복사해 씁니다. 배너나 이벤트에 쓰는 이미지는 삭제할 수 없습니다.',
            'columns' => [['key' => 'image', 'label' => '미리보기', 'type' => 'image'], ['key' => 'name', 'label' => '이름'], ['key' => 'url', 'label' => '주소'], ['key' => 'created_at', 'label' => '올린 일시']],
            'createAction' => ['label' => '이미지 올리기', 'url' => '/admin/contents/images', 'fields' => [['name' => 'image', 'label' => '이미지', 'type' => 'file'], ['name' => 'name', 'label' => '이름 (선택)']]],
        ] + $list);
    }

    public function storeImage(Request $request)
    {
        $data = $request->validate(['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'], 'name' => ['nullable', 'string', 'max:200']],
            ['image.required' => '이미지를 선택해 주세요.', 'image.image' => '이미지 파일만 올릴 수 있습니다.', 'image.max' => '이미지는 5MB 이하만 올릴 수 있습니다.']);
        $url = PublicUpload::store($request->file('image'), 'content');
        $id = DB::table('content_images')->insertGetId(['image_url' => $url, 'name' => $data['name'] ?? $request->file('image')->getClientOriginalName(), 'created_at' => now()]);
        AdminLog::record('CONTENT', '이미지 올리기', ['ContentImage', $id], $url, AdminLog::reason());

        return response()->json(['message' => '올렸습니다.']);
    }

    public function destroyImage(int $image)
    {
        $row = DB::table('content_images')->find($image) ?? abort(404);
        if (DB::table('banners')->where('image_url', $row->image_url)->exists() || DB::table('events')->where('image_url', $row->image_url)->exists()) {
            throw ValidationException::withMessages(['image' => '배너나 이벤트에서 쓰고 있는 이미지라 삭제할 수 없습니다.']);
        }
        DB::table('content_images')->where('id', $image)->delete();
        PublicUpload::delete($row->image_url);
        AdminLog::record('CONTENT', '이미지 삭제', ['ContentImage', $image], $row->image_url, AdminLog::reason());

        return response()->json(['message' => '삭제했습니다.']);
    }

    private function page($query, callable $mapper): array
    {
        $total = (clone $query)->count();
        $page = min(AdminPage::page(), max(1, (int) ceil($total / AdminPage::PER_PAGE)));

        return [
            'rows' => $query->forPage($page, AdminPage::PER_PAGE)->get()->map($mapper)->values()->all(),
            'total' => $total, 'page' => $page, 'lastPage' => max(1, (int) ceil($total / AdminPage::PER_PAGE)),
        ];
    }
}
