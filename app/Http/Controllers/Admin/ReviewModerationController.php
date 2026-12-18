<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\PublicUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReviewModerationController extends Controller
{
    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), ['reported', 'hidden', 'unanswered'], true) ? $request->query('tab') : 'all';
        $tabs = collect(['all' => '전체 리뷰', 'reported' => '신고된 리뷰', 'hidden' => '숨김 처리됨', 'unanswered' => '판매자 미답변'])
            ->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/reviews?tab=$key", 'active' => $tab === $key])->values()->all();

        $query = DB::table('reviews')->whereNull('reviews.deleted_at')
            ->join('products', 'products.id', '=', 'reviews.product_id')->join('stores', 'stores.id', '=', 'products.store_id')->join('sellers', 'sellers.id', '=', 'stores.seller_id')->join('buyers', 'buyers.id', '=', 'reviews.buyer_id')
            ->select('reviews.*', 'products.product_name', 'sellers.seller_name', 'sellers.id as seller_id', 'buyers.buyer_name', 'buyers.login_id')
            ->selectRaw("(select count(*) from reports where reports.target_type = 'REVIEW' and reports.target_id = reviews.id and reports.status = 'OPEN') as open_reports")
            ->orderByDesc('reviews.id');

        match ($tab) {
            'reported' => $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('reports')->where('target_type', 'REVIEW')->whereColumn('reports.target_id', 'reviews.id')->where('reports.status', 'OPEN')),
            'hidden' => $query->whereNotNull('reviews.hidden_at'),
            'unanswered' => $query->whereNull('reviews.seller_reply'),
            default => null,
        };
        if ($request->filled('q')) {
            $term = '%'.addcslashes(trim($request->query('q')), '%_\\').'%';
            $query->where(fn ($q) => $q->where('reviews.content', 'ilike', $term)->orWhere('buyers.buyer_name', 'ilike', $term)->orWhere('buyers.login_id', 'ilike', $term));
        }
        if ($request->filled('product')) {
            $query->where('products.product_name', 'ilike', '%'.addcslashes(trim($request->query('product')), '%_\\').'%');
        }
        if ($request->filled('seller')) {
            $query->where('sellers.seller_name', 'ilike', '%'.addcslashes(trim($request->query('seller')), '%_\\').'%');
        }
        if ($request->filled('rating')) {
            $query->where('reviews.rating', (int) $request->query('rating'));
        }

        $list = AdminPage::paginate($query, function ($r) {
            $actions = [['label' => '답변 남기기', 'url' => "/admin/reviews/{$r->id}/reply", 'fields' => [['name' => 'reply', 'label' => '답변 (비우면 삭제)', 'type' => 'textarea', 'value' => $r->seller_reply]]]];
            $actions[] = $r->hidden_at
                ? ['label' => '다시 공개', 'url' => "/admin/reviews/{$r->id}/show", 'reason' => true]
                : ['label' => '숨기기', 'url' => "/admin/reviews/{$r->id}/hide", 'reason' => true, 'fields' => [['name' => 'hidden_reason', 'label' => '숨김 사유', 'type' => 'textarea', 'required' => true]]];
            $actions[] = ['label' => '삭제', 'url' => "/admin/reviews/{$r->id}/delete", 'danger' => true, 'reason' => true, 'confirm' => '리뷰와 사진이 완전히 지워지고 구매자는 다시 쓸 수 있게 됩니다.'];

            return [
                'id' => $r->id, 'product' => $r->product_name, 'seller' => $r->seller_name, 'sellerHref' => "/admin/sellers/{$r->seller_id}", 'buyer' => "{$r->buyer_name} ({$r->login_id})", 'rating' => str_repeat('★', (int) $r->rating),
                'content' => $r->content ?: '-', 'reply' => $r->seller_reply ?: '-',
                'state' => $r->hidden_at ? AdminPage::badge('숨김', 'bad') : ($r->open_reports ? AdminPage::badge("신고 {$r->open_reports}건", 'warn') : AdminPage::badge('공개', 'ok')),
                'at' => AdminPage::date($r->created_at, 'Y-m-d'), '_actions' => $actions,
            ];
        });

        return AdminPage::render('AdminList', [
            'section' => 'reviews', 'title' => '리뷰 관리', 'tabs' => $tabs, 'subtitle' => '숨긴 리뷰는 쇼핑몰에서 안 보이고 평균 별점·리뷰 수에서도 빠집니다.',
            'filters' => [['name' => 'q', 'label' => '내용·작성자'], ['name' => 'product', 'label' => '상품'], ['name' => 'seller', 'label' => '판매자'], ['name' => 'rating', 'label' => '별점', 'type' => 'select', 'options' => AdminPage::options([5 => '5점', 4 => '4점', 3 => '3점', 2 => '2점', 1 => '1점'])]],
            'query' => $request->only(['tab', 'q', 'product', 'seller', 'rating']),
            'columns' => [['key' => 'product', 'label' => '상품'], ['key' => 'seller', 'label' => '판매자', 'type' => 'link'], ['key' => 'buyer', 'label' => '작성자'], ['key' => 'rating', 'label' => '별점'], ['key' => 'content', 'label' => '내용', 'type' => 'long'],
                ['key' => 'reply', 'label' => '판매자 답변', 'type' => 'long'], ['key' => 'state', 'label' => '상태', 'type' => 'badge'], ['key' => 'at', 'label' => '작성일']],
        ] + $list);
    }

    public function hide(Request $request, int $review)
    {
        $data = $request->validate(['hidden_reason' => ['required', 'string', 'max:300']], ['hidden_reason.required' => '숨김 사유를 입력해 주세요.']);
        $row = $this->find($review);
        DB::table('reviews')->where('id', $review)->update(['hidden_at' => now(), 'hidden_reason' => $data['hidden_reason'], 'updated_at' => now()]);
        $this->refresh($row->product_id);
        AdminLog::record('COMMUNITY', '리뷰 숨김', ['Review', $review], $data['hidden_reason'], AdminLog::reason());

        return response()->json(['message' => '리뷰를 숨겼습니다.']);
    }

    public function show(int $review)
    {
        $row = $this->find($review);
        DB::table('reviews')->where('id', $review)->update(['hidden_at' => null, 'hidden_reason' => null, 'updated_at' => now()]);
        $this->refresh($row->product_id);
        AdminLog::record('COMMUNITY', '리뷰 다시 공개', ['Review', $review], null, AdminLog::reason());

        return response()->json(['message' => '다시 공개했습니다.']);
    }

    public function destroy(int $review)
    {
        $row = $this->find($review);
        $photos = json_decode((string) $row->photos, true) ?: [];
        DB::table('reviews')->where('id', $review)->delete();
        $this->refresh($row->product_id);
        foreach ($photos as $url) {
            PublicUpload::delete($url);
        }
        AdminLog::record('COMMUNITY', '리뷰 삭제', ['Review', $review], mb_substr((string) $row->content, 0, 80), AdminLog::reason());

        return response()->json(['message' => '리뷰를 삭제했습니다.']);
    }

    public function reply(Request $request, int $review)
    {
        $data = $request->validate(['reply' => ['nullable', 'string', 'max:1000']]);
        $this->find($review);
        $reply = trim((string) ($data['reply'] ?? ''));
        DB::table('reviews')->where('id', $review)->update(['seller_reply' => $reply !== '' ? $reply : null, 'replied_at' => $reply !== '' ? now() : null, 'updated_at' => now()]);
        AdminLog::record('COMMUNITY', $reply !== '' ? '리뷰 답변(관리자)' : '리뷰 답변 삭제', ['Review', $review], mb_substr($reply, 0, 80));

        return response()->json(['message' => '저장했습니다.']);
    }

    private function find(int $id): object
    {
        $row = DB::table('reviews')->where('id', $id)->whereNull('deleted_at')->first();
        if (! $row) {
            throw ValidationException::withMessages(['review' => '리뷰를 찾을 수 없습니다.']);
        }

        return $row;
    }

    /** 숨김·삭제한 뒤 상품의 평균 별점과 리뷰 수를 다시 센다. (숨긴 리뷰는 제외) */
    private function refresh(int $productId): void
    {
        $stats = DB::table('reviews')->where('product_id', $productId)->whereNull('deleted_at')->whereNull('hidden_at')->selectRaw('count(*) as c, coalesce(avg(rating),0) as a')->first();
        DB::table('products')->where('id', $productId)->update(['rating' => round((float) $stats->a, 1), 'review_count' => (int) $stats->c]);
    }
}
