<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductSku;
use App\Models\Store;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\OpenOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    private const SALE = ['ON_SALE' => '판매 중', 'SOLD_OUT' => '품절', 'STOPPED' => '판매 중지', 'DRAFT' => '임시저장'];

    private const APPROVAL = ['PENDING' => ['승인 대기', 'warn'], 'APPROVED' => ['노출', 'ok'], 'REJECTED' => ['판매 반려', 'bad'], 'HIDDEN' => ['숨김', 'bad']];

    private function base()
    {
        return DB::table('products')
            ->join('stores', 'stores.id', '=', 'products.store_id')
            ->join('sellers', 'sellers.id', '=', 'stores.seller_id')
            ->whereNull('products.deleted_at')
            ->select('products.*', 'stores.store_name', 'sellers.seller_name', 'sellers.id as seller_id')
            ->selectRaw('(select coalesce(sum(stock_quantity),0) from product_skus where product_skus.product_id = products.id and product_skus.deleted_at is null) as total_stock')
            ->selectRaw('(select image_url from product_images where product_images.product_id = products.id order by is_main desc, sort_order, id limit 1) as image');
    }

    public function index(Request $request)
    {
        $query = $this->base()->orderByDesc('products.id');
        if ($request->filled('q')) {
            $term = '%'.addcslashes(trim($request->query('q')), '%_\\').'%';
            $query->where(fn ($q) => $q->where('products.product_name', 'ilike', $term)->orWhere('sellers.seller_name', 'ilike', $term)->orWhere('stores.store_name', 'ilike', $term));
        }
        if ($request->filled('sale')) {
            $query->where('products.sale_status', $request->query('sale'));
        }
        if ($request->filled('approval')) {
            $query->where('products.approval_status', $request->query('approval'));
        }
        if ($request->filled('category')) {
            $query->where('products.category_id', (int) $request->query('category'));
        }

        $list = AdminPage::paginate($query, fn ($p) => [
            'id' => $p->id, 'image' => $p->image, 'name' => $p->product_name, 'nameHref' => "/admin/products/{$p->id}",
            'seller' => $p->seller_name, 'sellerHref' => "/admin/sellers/{$p->seller_id}", 'price' => $p->sale_price, 'stock' => number_format((int) $p->total_stock),
            'sale' => self::SALE[$p->sale_status] ?? $p->sale_status, 'approval' => $this->approvalBadge($p->approval_status), 'order' => $p->display_order,
            '_actions' => $this->actions($p),
        ]);

        return AdminPage::render('AdminList', [
            'section' => 'products', 'title' => '상품 관리',
            'subtitle' => '판매 중지·숨김·반려한 상품은 쇼핑몰에 보이지 않고, 판매자가 다시 저장해도 풀리지 않습니다. 노출 순서는 숫자가 클수록 앞에 나옵니다.',
            'filters' => [
                ['name' => 'q', 'label' => '검색', 'placeholder' => '상품명, 판매자, 스토어'],
                ['name' => 'sale', 'label' => '판매 상태', 'type' => 'select', 'options' => AdminPage::options(self::SALE)],
                ['name' => 'approval', 'label' => '노출 상태', 'type' => 'select', 'options' => AdminPage::options(collect(self::APPROVAL)->map(fn ($v) => $v[0])->all())],
                ['name' => 'category', 'label' => '카테고리', 'type' => 'select', 'options' => AdminPage::options(Category::query()->orderBy('display_order')->pluck('category_name', 'id')->all())],
            ],
            'query' => $request->only(['q', 'sale', 'approval', 'category']),
            'columns' => [
                ['key' => 'image', 'label' => '이미지', 'type' => 'image'], ['key' => 'name', 'label' => '상품', 'type' => 'link'], ['key' => 'seller', 'label' => '판매자', 'type' => 'link'],
                ['key' => 'price', 'label' => '판매가', 'type' => 'money'], ['key' => 'stock', 'label' => '재고'], ['key' => 'sale', 'label' => '판매 상태'],
                ['key' => 'approval', 'label' => '노출', 'type' => 'badge'], ['key' => 'order', 'label' => '순서'],
            ],
            'topActions' => [$this->bulkAction(), $this->createAction()],
        ] + $list);
    }

    public function show(int $product)
    {
        $p = $this->base()->where('products.id', $product)->first() ?? abort(404);
        $skus = DB::table('product_skus')->where('product_id', $product)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->get();
        $images = DB::table('product_images')->where('product_id', $product)->orderByDesc('is_main')->orderBy('sort_order')->get();
        $category = $p->category_id ? Category::query()->find($p->category_id)?->category_name : null;
        $reviews = DB::table('reviews')->where('product_id', $product)->whereNull('deleted_at')->selectRaw('count(*) as c, coalesce(avg(rating),0) as a')->first();
        $sold = (int) DB::table('order_items')->join('product_skus', 'product_skus.id', '=', 'order_items.product_sku_id')->where('product_skus.product_id', $product)->whereNotIn('order_items.item_status', ['CANCELED', 'RETURNED'])->sum('order_items.quantity');

        $sections = [
            ['title' => '상품 정보', 'kv' => [
                ['label' => '판매자', 'value' => $p->seller_name, 'href' => "/admin/sellers/{$p->seller_id}"], ['label' => '스토어', 'value' => $p->store_name],
                ['label' => '카테고리', 'value' => $category ?? '-'], ['label' => '판매 상태', 'value' => self::SALE[$p->sale_status] ?? $p->sale_status],
                ['label' => '노출 상태', 'value' => self::APPROVAL[$p->approval_status][0] ?? $p->approval_status], ['label' => '반려 사유', 'value' => $p->rejected_reason ?: '-'],
                ['label' => '정상가', 'value' => number_format((float) $p->regular_price).'원'], ['label' => '판매가', 'value' => number_format((float) $p->sale_price).'원'],
                ['label' => '노출 순서', 'value' => $p->display_order], ['label' => '리뷰', 'value' => "{$reviews->c}건 (평균 ".number_format((float) $reviews->a, 1).')'],
                ['label' => '판매 수량', 'value' => number_format($sold).'개'], ['label' => '등록일', 'value' => AdminPage::date($p->created_at)],
                ['label' => '쇼핑몰 보기', 'value' => '새 창으로 열기', 'href' => "/products/{$p->id}", 'external' => true],
            ]],
            ['title' => '옵션·재고', 'columns' => [['key' => 'name', 'label' => '옵션'], ['key' => 'price', 'label' => '판매가', 'type' => 'money'], ['key' => 'stock', 'label' => '재고'], ['key' => 'status', 'label' => '상태', 'type' => 'link']],
                'rows' => $skus->map(fn ($s) => ['id' => $s->id, 'name' => $s->option_name, 'price' => (float) $p->sale_price + (float) $s->additional_price, 'stock' => $s->stock_quantity, 'status' => self::SALE[$s->status] ?? $s->status, 'statusHref' => "/admin/inventory/{$s->id}"])->all()],
            ['title' => '이미지', 'kv' => $images->map(fn ($i) => ['label' => $i->is_main ? '대표' : '이미지', 'image' => $i->image_url])->all()],
        ];
        if ($p->description) {
            $sections[] = ['title' => '상세 설명 (HTML 제거 미리보기)', 'text' => Str::limit(trim(strip_tags(html_entity_decode((string) $p->description))), 1500)];
        }

        return AdminPage::render('AdminDetail', [
            'section' => 'products', 'title' => $p->product_name, 'back' => ['label' => '상품 목록', 'href' => '/admin/products'],
            'actions' => array_merge($this->actions($p), [[
                'label' => '이름·카테고리 수정', 'url' => "/admin/products/{$p->id}", 'reason' => true,
                'fields' => [
                    ['name' => 'product_name', 'label' => '상품명', 'value' => $p->product_name, 'required' => true],
                    ['name' => 'category_id', 'label' => '카테고리', 'type' => 'select', 'value' => (string) ($p->category_id ?? ''), 'options' => array_merge(AdminPage::options(Category::query()->orderBy('display_order')->pluck('category_name', 'id')->all(), false), [['value' => '', 'label' => '(없음)']])],
                ],
            ]]),
            'sections' => $sections,
        ]);
    }

    public function update(Request $request, Product $product)
    {
        $data = $request->validate(['product_name' => ['required', 'string', 'max:200'], 'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')]], ['product_name.required' => '상품명을 입력해 주세요.']);
        $before = $product->product_name;
        $product->update(['product_name' => $data['product_name'], 'category_id' => $data['category_id'] ?? null]);
        AdminLog::record('PRODUCT', '상품 정보 수정', $product, "$before → {$product->product_name}", AdminLog::reason());

        return response()->json(['message' => '수정했습니다.']);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer', Rule::exists('stores', 'id')],
            'product_name' => ['required', 'string', 'max:200'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'regular_price' => ['required', 'numeric', 'min:500', 'max:99999999'],
            'sale_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'stock_quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'option_name' => ['nullable', 'string', 'max:200'],
        ], [
            'regular_price.min' => '정상가는 500원 이상이어야 합니다.', 'product_name.required' => '상품명을 입력해 주세요.', 'store_id.required' => '스토어를 선택해 주세요.',
        ]);
        $sale = (float) $data['sale_price'];
        if ($sale > 0 && $sale < 100) {
            throw ValidationException::withMessages(['sale_price' => '할인가는 0원이거나 100원 이상이어야 합니다.']);
        }
        if ($sale > (float) $data['regular_price']) {
            throw ValidationException::withMessages(['sale_price' => '할인가는 정상가보다 클 수 없습니다.']);
        }

        $created = DB::transaction(function () use ($data, $sale) {
            $product = Product::query()->create([
                'store_id' => $data['store_id'], 'category_id' => $data['category_id'] ?? null, 'product_name' => $data['product_name'],
                'regular_price' => $data['regular_price'], 'sale_price' => $sale, 'sale_status' => $data['stock_quantity'] > 0 ? 'ON_SALE' : 'SOLD_OUT', 'approval_status' => 'APPROVED',
            ]);
            ProductSku::query()->create([
                'product_id' => $product->id, 'sku_code' => 'ADM-'.strtoupper(Str::random(10)), 'option_name' => ($data['option_name'] ?? null) ?: '기본',
                'additional_price' => 0, 'stock_quantity' => $data['stock_quantity'], 'status' => $data['stock_quantity'] > 0 ? 'ON_SALE' : 'SOLD_OUT',
            ]);

            return $product;
        });
        AdminLog::record('PRODUCT', '상품 등록(관리자)', $created, $created->product_name, AdminLog::reason());

        return response()->json(['redirect' => "/admin/products/{$created->id}"]);
    }

    public function approve(Product $product)
    {
        $product->update(['approval_status' => 'APPROVED', 'rejected_reason' => null]);
        AdminLog::record('PRODUCT', '상품 판매 승인', $product, $product->product_name, AdminLog::reason());

        return response()->json(['message' => '승인했습니다.']);
    }

    public function reject(Request $request, Product $product)
    {
        $data = $request->validate(['rejected_reason' => ['required', 'string', 'min:2', 'max:200']], ['rejected_reason.required' => '반려 사유를 입력해 주세요.']);
        $product->update(['approval_status' => 'REJECTED', 'rejected_reason' => $data['rejected_reason']]);
        AdminLog::record('PRODUCT', '상품 판매 반려', $product, $product->product_name.' / '.$data['rejected_reason'], AdminLog::reason());

        return response()->json(['message' => '반려했습니다. 쇼핑몰에서 사라집니다.']);
    }

    public function stop(Product $product)
    {
        $product->update(['sale_status' => 'STOPPED']);
        AdminLog::record('PRODUCT', '상품 판매 중지', $product, $product->product_name, AdminLog::reason());

        return response()->json(['message' => '판매를 중지했습니다.']);
    }

    public function resume(Product $product)
    {
        $hasStock = $product->skus()->where('stock_quantity', '>', 0)->exists();
        $product->update(['sale_status' => $hasStock ? 'ON_SALE' : 'SOLD_OUT']);
        AdminLog::record('PRODUCT', '상품 판매 재개', $product, $product->product_name, AdminLog::reason());

        return response()->json(['message' => $hasStock ? '판매를 다시 시작했습니다.' : '재고가 없어 품절 상태로 바뀌었습니다.']);
    }

    public function hide(Product $product)
    {
        $product->update(['approval_status' => 'HIDDEN']);
        AdminLog::record('PRODUCT', '상품 숨김', $product, $product->product_name, AdminLog::reason());

        return response()->json(['message' => '숨겼습니다.']);
    }

    public function unhide(Product $product)
    {
        $product->update(['approval_status' => 'APPROVED', 'rejected_reason' => null]);
        AdminLog::record('PRODUCT', '상품 숨김 해제', $product, $product->product_name, AdminLog::reason());

        return response()->json(['message' => '다시 보이게 했습니다.']);
    }

    public function order(Request $request, Product $product)
    {
        $data = $request->validate(['display_order' => ['required', 'integer', 'min:0', 'max:9999']], ['display_order.required' => '순서를 입력해 주세요.']);
        $product->update(['display_order' => $data['display_order']]);
        AdminLog::record('PRODUCT', '상품 노출 순서 변경', $product, $product->product_name.' → '.$data['display_order'], AdminLog::reason());

        return response()->json(['message' => '바꿨습니다.']);
    }

    public function destroy(Product $product)
    {
        $open = OpenOrders::forProduct($product);
        if ($open > 0) {
            throw ValidationException::withMessages(['product' => "처리가 끝나지 않은 주문이 {$open}건 있어 삭제할 수 없습니다. 판매 중지로 바꿔 주세요."]);
        }
        AdminLog::record('PRODUCT', '상품 삭제', $product, $product->product_name, AdminLog::reason());
        $product->delete();

        return response()->json(['redirect' => '/admin/products']);
    }

    public function bulk(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'string', 'max:2000'], 'change' => ['required', Rule::in(['stop', 'resume', 'hide', 'show', 'approve'])],
        ], ['ids.required' => '상품 번호를 입력해 주세요. (쉼표로 구분)']);
        $ids = collect(preg_split('/[\s,]+/', $data['ids']))->filter(fn ($v) => ctype_digit($v))->map(fn ($v) => (int) $v)->unique()->take(200)->all();
        if ($ids === []) {
            throw ValidationException::withMessages(['ids' => '올바른 상품 번호가 없습니다.']);
        }

        $products = Product::query()->whereIn('id', $ids)->get();
        foreach ($products as $product) {
            match ($data['change']) {
                'stop' => $product->update(['sale_status' => 'STOPPED']),
                'resume' => $product->update(['sale_status' => $product->skus()->where('stock_quantity', '>', 0)->exists() ? 'ON_SALE' : 'SOLD_OUT']),
                'hide' => $product->update(['approval_status' => 'HIDDEN']),
                'show', 'approve' => $product->update(['approval_status' => 'APPROVED', 'rejected_reason' => null]),
            };
        }
        AdminLog::record('PRODUCT', '상품 일괄 수정', ['Product', null], $data['change'].' / '.$products->count().'개: '.implode(',', $products->pluck('id')->all()), AdminLog::reason());

        return response()->json(['message' => $products->count().'개 상품을 바꿨습니다.']);
    }

    private function actions(object $p): array
    {
        $id = $p->id;
        $act = fn (string $label, string $path, ?string $confirm = null, bool $danger = false) => ['label' => $label, 'url' => "/admin/products/$id/$path", 'reason' => true, 'confirm' => $confirm, 'danger' => $danger];
        $a = [];
        if (in_array($p->approval_status, ['PENDING', 'REJECTED'], true)) {
            $a[] = $act('판매 승인', 'approve');
        }
        if ($p->approval_status !== 'REJECTED') {
            $a[] = ['label' => '판매 반려', 'url' => "/admin/products/$id/reject", 'reason' => true, 'danger' => true, 'fields' => [['name' => 'rejected_reason', 'label' => '반려 사유', 'type' => 'textarea', 'required' => true]]];
        }
        $a[] = $p->sale_status === 'STOPPED' ? $act('판매 재개', 'resume') : $act('판매 중지', 'stop', '쇼핑몰에서 구매할 수 없게 합니다.');
        $a[] = $p->approval_status === 'HIDDEN' ? $act('숨김 해제', 'show') : $act('숨김', 'hide', '쇼핑몰에서 보이지 않게 합니다.');
        $a[] = ['label' => '순서', 'url' => "/admin/products/$id/order", 'reason' => true, 'fields' => [['name' => 'display_order', 'label' => '노출 순서 (클수록 앞)', 'type' => 'number', 'value' => $p->display_order, 'required' => true]]];
        $a[] = $act('삭제', 'delete', '상품을 삭제합니다. 처리 중인 주문이 있으면 삭제되지 않습니다.', true);

        return $a;
    }

    private function approvalBadge(string $status): array
    {
        [$text, $tone] = self::APPROVAL[$status] ?? [$status, 'info'];

        return AdminPage::badge($text, $tone);
    }

    private function bulkAction(): array
    {
        return ['label' => '일괄 변경', 'url' => '/admin/products/bulk', 'reason' => true, 'fields' => [
            ['name' => 'ids', 'label' => '상품 번호 (쉼표로 구분, 최대 200개)', 'required' => true, 'placeholder' => '12, 15, 31'],
            ['name' => 'change', 'label' => '바꿀 내용', 'type' => 'select', 'value' => 'stop', 'options' => [['value' => 'stop', 'label' => '판매 중지'], ['value' => 'resume', 'label' => '판매 재개'], ['value' => 'hide', 'label' => '숨김'], ['value' => 'show', 'label' => '숨김 해제'], ['value' => 'approve', 'label' => '판매 승인']]],
        ]];
    }

    private function createAction(): array
    {
        $stores = Store::query()->join('sellers', 'sellers.id', '=', 'stores.seller_id')->orderBy('stores.id')->get(['stores.id', 'stores.store_name', 'sellers.seller_name'])
            ->map(fn ($s) => ['value' => (string) $s->id, 'label' => "{$s->store_name} ({$s->seller_name})"])->all();

        return ['label' => '상품 등록', 'url' => '/admin/products', 'reason' => true, 'fields' => [
            ['name' => 'store_id', 'label' => '판매 스토어', 'type' => 'select', 'options' => $stores],
            ['name' => 'product_name', 'label' => '상품명', 'required' => true],
            ['name' => 'category_id', 'label' => '카테고리', 'type' => 'select', 'options' => array_merge(AdminPage::options(Category::query()->orderBy('display_order')->pluck('category_name', 'id')->all(), false), [['value' => '', 'label' => '(없음)']])],
            ['name' => 'option_name', 'label' => '옵션 이름', 'value' => '기본'],
            ['name' => 'regular_price', 'label' => '정상가 (500원 이상)', 'type' => 'number', 'required' => true],
            ['name' => 'sale_price', 'label' => '판매가 (0원 또는 100원 이상)', 'type' => 'number', 'required' => true],
            ['name' => 'stock_quantity', 'label' => '재고', 'type' => 'number', 'value' => 0, 'required' => true],
        ]];
    }
}
