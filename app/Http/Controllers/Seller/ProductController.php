<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductSku;
use App\Support\OpenOrders;
use App\Support\ProductHtml;
use App\Support\ProductView;
use App\Support\PublicUpload;
use App\Support\SellerContext;
use App\Support\SellerPage;
use App\Support\StatusLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    /** 정상가(원가)의 최소 금액. 할인 판매가는 0원까지 입력할 수 있다. */
    private const MIN_REGULAR_PRICE = 500;

    /** 토스 카드 결제는 100원 이상만 가능하므로, 0원(결제 없이 주문)이 아니면 이 금액 이상이어야 한다. */
    private const MIN_PAID_SALE_PRICE = 100;

    public function index()
    {
        $store = SellerContext::store();
        $products = Product::query()
            ->with(['images', 'skus', 'category'])
            ->where('store_id', $store->id)
            ->latest()
            ->get()
            ->map(function (Product $product) use ($store) {
                $image = $product->images->firstWhere('is_main', true) ?? $product->images->first();

                return [
                    'id' => $product->id,
                    'name' => $product->product_name,
                    'image' => $image?->image_url,
                    'regularPrice' => ProductView::money($product->regular_price),
                    'salePrice' => ProductView::money($product->sale_price),
                    'status' => $product->sale_status,
                    'statusName' => StatusLabel::name('sale', $product->sale_status),
                    // 구매자에게 실제로 보이는 상품인지 (상세 페이지 조건과 동일)
                    'live' => $product->sale_status === 'ON_SALE'
                        && $product->approval_status === 'APPROVED'
                        && $store->operation_status === 'OPEN',
                    'stock' => $product->skus->sum('stock_quantity'),
                    'category' => $product->category?->category_name,
                ];
            })
            ->values()
            ->all();

        return SellerPage::render('SellerProducts', [
            'section' => 'products',
            'products' => $products,
        ]);
    }

    public function create()
    {
        return SellerPage::render('SellerProductForm', $this->formProps(null));
    }

    public function store(Request $request)
    {
        $product = $this->persist($request, null);

        return response()->json([
            'redirect' => route('seller.products.index'),
            'id' => $product->id,
        ]);
    }

    public function edit(Product $product)
    {
        return SellerPage::render('SellerProductForm', $this->formProps($this->own($product)));
    }

    public function update(Request $request, Product $product)
    {
        $this->persist($request, $this->own($product));

        return response()->json([
            'message' => '상품을 저장했습니다.',
            'redirect' => route('seller.products.index'),
        ]);
    }

    public function autosave(Request $request)
    {
        return $this->autosaveResponse($this->persist($request, null, true));
    }

    public function autosaveExisting(Request $request, Product $product)
    {
        $product = $this->own($product);
        abort_unless($product->sale_status === 'DRAFT', 422, '이미 등록된 상품은 임시저장할 수 없습니다. 수정 내용은 "저장" 버튼으로 반영해 주세요.');

        return $this->autosaveResponse($this->persist($request, $product, true));
    }

    public function detailImage(Request $request)
    {
        $data = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
        ], [
            'image.required' => '상세 설명에 넣을 이미지를 선택해 주세요.',
            'image.image' => '상세 설명에는 이미지 파일만 넣을 수 있습니다.',
            'image.max' => '이미지는 5MB 이하만 올릴 수 있습니다.',
        ]);

        return response()->json([
            'url' => PublicUpload::store($data['image'], 'products'),
        ]);
    }

    public function destroy(Product $product)
    {
        $product = $this->own($product);
        $open = OpenOrders::forProduct($product);

        if ($open > 0) {
            return response()->json([
                'message' => "아직 처리가 끝나지 않은 주문이 {$open}건 있어 삭제할 수 없습니다. 주문을 모두 처리한 뒤 삭제하거나, 판매 중지로 바꿔 주세요.",
            ], 422);
        }

        $product->delete();

        return response()->json(['message' => '상품을 삭제했습니다.']);
    }

    public function bulk(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'sale_status' => ['required', Rule::in(['ON_SALE', 'STOPPED'])],
        ], [
            'ids.required' => '상품을 선택해 주세요.',
            'sale_status.required' => '변경할 판매 상태를 선택해 주세요.',
        ]);

        $store = SellerContext::store();

        $selected = Product::query()
            ->where('store_id', $store->id)
            ->whereIn('id', $data['ids']);
        $drafts = (clone $selected)->where('sale_status', 'DRAFT')->count();

        // 관리자가 반려·숨김 처리한 상품은 판매자가 상태를 바꿔도 승인 상태가 되돌려지지 않는다.
        (clone $selected)
            ->where('sale_status', '!=', 'DRAFT')
            ->whereNotIn('approval_status', ['REJECTED', 'HIDDEN'])
            ->update([
                'sale_status' => $data['sale_status'],
                'approval_status' => 'APPROVED',
                'rejected_reason' => null,
            ]);
        (clone $selected)
            ->where('sale_status', '!=', 'DRAFT')
            ->whereIn('approval_status', ['REJECTED', 'HIDDEN'])
            ->update(['sale_status' => $data['sale_status']]);

        return response()->json([
            'message' => $drafts
                ? '임시저장 상품은 상품 화면에서 저장해야 공개됩니다. 그 외 선택 상품의 상태를 변경했습니다.'
                : '선택한 상품의 판매 상태를 변경했습니다.',
        ]);
    }

    public function preview(Product $product)
    {
        $product = $this->own($product)->load(['images', 'skus', 'store.seller']);
        $store = $product->store;
        $policy = $store->policies()->orderByDesc('version_no')->first();
        $buyer = Auth::guard('buyer')->user();

        return view('app', [
            'page' => [
                'component' => 'ProductDetail',
                'preview' => true,
                'shortcuts' => ['오늘도착', '신선마켓', '골드딜', '기획전', '해외직구', '브랜드특가'],
                'buyer' => $buyer ? [
                    'loginId' => $buyer->login_id,
                    'name' => $buyer->buyer_name,
                    'nickname' => $buyer->nickname,
                ] : null,
                'product' => ProductView::detail($product),
                'store' => [
                    'name' => $store->store_name,
                    'logo' => $store->logo_url,
                    'banner' => $store->banner_image_url,
                    'introduction' => $store->introduction,
                    'shippingNotice' => $policy?->shipping_policy_notice,
                    'exchangeNotice' => $policy?->exchange_return_policy_notice,
                ],
            ],
        ]);
    }

    private function persist(Request $request, ?Product $product, bool $draft = false): Product
    {
        $this->decodeSkus($request);
        $creating = $product === null;
        $data = $draft ? $this->validateDraft($request) : $this->validateProduct($request);
        $prices = $this->listingPrices($data['skus']);
        $createdUrls = [];
        $removedUrls = [];

        try {
            $saved = DB::transaction(function () use ($request, $product, $data, $creating, $draft, $prices, &$createdUrls, &$removedUrls) {
                $store = SellerContext::store();
                $brandId = $this->brandId($data['brand_name'] ?? null);
                $adminLocked = ! $creating && in_array($product->approval_status, ['REJECTED', 'HIDDEN'], true);
                $payload = [
                    'store_id' => $store->id,
                    'category_id' => $data['category_id'] ?? null,
                    'brand_id' => $brandId,
                    'product_name' => $data['product_name'],
                    'description' => ProductHtml::clean($data['description'] ?? null),
                    'regular_price' => $prices['regular'],
                    'sale_price' => $prices['sale'],
                    'discount_starts_at' => $data['discount_starts_at'] ?? null,
                    'discount_ends_at' => $data['discount_ends_at'] ?? null,
                    'sale_status' => $draft ? 'DRAFT' : $data['sale_status'],
                    'approval_status' => $adminLocked ? $product->approval_status : 'APPROVED',
                    'rejected_reason' => $adminLocked ? $product->rejected_reason : null,
                ];

                if ($creating) {
                    $product = Product::query()->create($payload);
                } else {
                    $product->update($payload);
                }

                $this->syncSkus($product, $data['skus']);
                $this->syncImages($request, $product, $creating, $createdUrls, $removedUrls, ! $draft);

                return $product;
            });
        } catch (\Throwable $exception) {
            foreach ($createdUrls as $url) {
                PublicUpload::delete($url);
            }

            throw $exception;
        }

        foreach ($removedUrls as $url) {
            PublicUpload::delete($url);
        }

        return $saved;
    }

    private function decodeSkus(Request $request): void
    {
        if (! is_string($request->input('skus'))) {
            return;
        }

        $decoded = json_decode($request->input('skus'), true);
        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                'skus' => '옵션 정보를 확인해 주세요.',
            ]);
        }

        $request->merge(['skus' => $decoded]);
    }

    private function validateProduct(Request $request): array
    {
        $request->merge([
            'category_id' => $request->filled('category_id') ? $request->input('category_id') : null,
            'brand_name' => trim((string) $request->input('brand_name', '')) ?: null,
            'discount_starts_at' => $request->input('discount_starts_at') ?: null,
            'discount_ends_at' => $request->input('discount_ends_at') ?: null,
            'description' => $request->input('description'),
        ]);

        $data = $request->validate([
            'product_name' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:200000'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'brand_name' => ['nullable', 'string', 'max:100'],
            'sale_status' => ['required', Rule::in(['ON_SALE', 'SOLD_OUT', 'STOPPED', 'DRAFT'])],
            'discount_starts_at' => ['nullable', 'date'],
            'discount_ends_at' => ['nullable', 'date', 'after_or_equal:discount_starts_at'],
            'skus' => ['required', 'array', 'min:1', 'max:30'],
            'skus.*.id' => ['nullable', 'integer'],
            'skus.*.option_name' => ['required', 'string', 'max:200'],
            'skus.*.option_group' => ['nullable', 'string', 'max:50'],
            'skus.*.regular_price' => ['required', 'numeric', 'min:'.self::MIN_REGULAR_PRICE, 'max:99999999'],
            'skus.*.sale_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'skus.*.stock_quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'skus.*.sold_out' => ['nullable', 'boolean'],
            'images' => ['nullable', 'array', 'max:8'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
            'keep_image_ids' => ['nullable', 'string', 'max:500'],
            'main_image' => ['nullable', 'string', 'max:40'],
        ], [
            'product_name.required' => '상품명을 입력해 주세요.',
            'skus.required' => '옵션을 하나 이상 등록해 주세요.',
            'skus.*.option_name.required' => '옵션 이름을 입력해 주세요.',
            'skus.*.regular_price.required' => '옵션 정상가를 입력해 주세요.',
            'skus.*.regular_price.min' => '정상가는 '.number_format(self::MIN_REGULAR_PRICE).'원 이상이어야 합니다. (할인가는 0원까지 입력할 수 있습니다.)',
            'skus.*.sale_price.required' => '옵션 판매가를 입력해 주세요.',
            'images.*.image' => '상품 이미지는 이미지 파일만 올릴 수 있습니다.',
            'images.*.max' => '이미지는 5MB 이하만 올릴 수 있습니다.',
        ]);

        foreach ($data['skus'] as $index => $row) {
            $sale = (float) $row['sale_price'];
            if ($sale > 0 && $sale < self::MIN_PAID_SALE_PRICE) {
                throw ValidationException::withMessages([
                    "skus.$index.sale_price" => '할인가는 0원이거나 '.number_format(self::MIN_PAID_SALE_PRICE).'원 이상이어야 합니다. (카드 결제는 100원 미만을 받지 않습니다.)',
                ]);
            }
            if ((float) $row['sale_price'] > (float) $row['regular_price']) {
                throw ValidationException::withMessages([
                    "skus.$index.sale_price" => '옵션 판매가는 그 옵션의 정상가보다 클 수 없습니다.',
                ]);
            }
        }

        return $data;
    }

    private function validateDraft(Request $request): array
    {
        $skus = $request->input('skus');
        if (! is_array($skus) || $skus === []) {
            $skus = [[
                'option_name' => '기본',
                'regular_price' => 0,
                'sale_price' => 0,
                'stock_quantity' => 0,
                'sold_out' => false,
            ]];
        }

        foreach ($skus as $index => $row) {
            $skus[$index]['option_name'] = trim((string) ($row['option_name'] ?? '')) ?: '기본';
            $skus[$index]['regular_price'] = is_numeric($row['regular_price'] ?? null) ? $row['regular_price'] : 0;
            $skus[$index]['sale_price'] = is_numeric($row['sale_price'] ?? null) ? $row['sale_price'] : 0;
            $skus[$index]['stock_quantity'] = is_numeric($row['stock_quantity'] ?? null) ? (int) $row['stock_quantity'] : 0;
            if ((float) $skus[$index]['sale_price'] > (float) $skus[$index]['regular_price']) {
                $skus[$index]['sale_price'] = $skus[$index]['regular_price'];
            }
        }

        $request->merge([
            'product_name' => trim((string) $request->input('product_name', '')) ?: '제목 없음',
            'category_id' => $request->filled('category_id') ? $request->input('category_id') : null,
            'brand_name' => trim((string) $request->input('brand_name', '')) ?: null,
            'discount_starts_at' => $request->input('discount_starts_at') ?: null,
            'discount_ends_at' => $request->input('discount_ends_at') ?: null,
            'sale_status' => 'DRAFT',
            'skus' => $skus,
        ]);

        return $request->validate([
            'product_name' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:200000'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'brand_name' => ['nullable', 'string', 'max:100'],
            'sale_status' => ['required', Rule::in(['DRAFT'])],
            'discount_starts_at' => ['nullable', 'date'],
            'discount_ends_at' => ['nullable', 'date'],
            'skus' => ['required', 'array', 'min:1', 'max:30'],
            'skus.*.id' => ['nullable', 'integer'],
            'skus.*.option_name' => ['required', 'string', 'max:200'],
            'skus.*.option_group' => ['nullable', 'string', 'max:50'],
            'skus.*.regular_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'skus.*.sale_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'skus.*.stock_quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'skus.*.sold_out' => ['nullable', 'boolean'],
            'images' => ['nullable', 'array', 'max:8'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
            'keep_image_ids' => ['nullable', 'string', 'max:500'],
            'main_image' => ['nullable', 'string', 'max:40'],
        ]);
    }

    private function syncSkus(Product $product, array $rows): void
    {
        $kept = [];

        // 처리 중인 주문이 남아 있는 옵션은 삭제할 수 없다. (구매자 돈을 받고 옵션을 지워 버리는 것을 막는다)
        $keepIds = collect($rows)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

        foreach (ProductSku::query()->where('product_id', $product->id)->whereNotIn('id', $keepIds)->get() as $doomed) {
            $open = OpenOrders::forSku($doomed->id);

            if ($open > 0) {
                throw ValidationException::withMessages([
                    'skus' => "'{$doomed->option_name}' 옵션에 처리가 끝나지 않은 주문이 {$open}건 있어 삭제할 수 없습니다. 주문을 모두 처리한 뒤 삭제하거나, 삭제 대신 '이 옵션 품절'로 바꿔 주세요.",
                ]);
            }
        }

        foreach (array_values($rows) as $index => $row) {
            $payload = [
                'option_name' => $row['option_name'],
                'option_group' => $row['option_group'] ?? null,
                'additional_price' => 0,
                'regular_price' => $row['regular_price'],
                'sale_price' => $row['sale_price'],
                'stock_quantity' => $row['stock_quantity'],
                'status' => ! empty($row['sold_out']) ? 'SOLD_OUT' : 'ON_SALE',
                'sort_order' => $index,
            ];

            if (! empty($row['id'])) {
                $sku = ProductSku::query()
                    ->where('product_id', $product->id)
                    ->whereKey($row['id'])
                    ->firstOrFail();
                $sku->update($payload);
            } else {
                $sku = $product->skus()->create($payload + [
                    'sku_code' => $this->nextSkuCode($product),
                ]);
            }

            $kept[] = $sku->id;
        }

        ProductSku::query()
            ->where('product_id', $product->id)
            ->whereNotIn('id', $kept)
            ->delete();
    }

    private function syncImages(Request $request, Product $product, bool $creating, array &$createdUrls, array &$removedUrls, bool $requireImages = true): void
    {
        $keepIds = collect(explode(',', (string) $request->input('keep_image_ids', '')))
            ->filter(fn ($id) => $id !== '')
            ->map(fn ($id) => (int) $id)
            ->values();

        $newFiles = $request->file('images', []) ?? [];
        if (! is_array($newFiles)) {
            $newFiles = [$newFiles];
        }

        if ($requireImages && $keepIds->count() + count($newFiles) < 1) {
            throw ValidationException::withMessages([
                'images' => '상품 이미지를 1장 이상 등록해 주세요.',
            ]);
        }

        if ($keepIds->count() + count($newFiles) > 8) {
            throw ValidationException::withMessages([
                'images' => '이미지는 8장까지 등록할 수 있습니다.',
            ]);
        }

        if (! $creating) {
            $removed = $product->images()->whereNotIn('id', $keepIds->all() ?: [0])->get();
            foreach ($removed as $image) {
                $removedUrls[] = $image->image_url;
                $image->delete();
            }
        }

        $created = [];
        foreach ($newFiles as $file) {
            $url = PublicUpload::store($file, 'products');
            $createdUrls[] = $url;
            $created[] = $product->images()->create([
                'image_url' => $url,
                'is_main' => false,
                'sort_order' => 0,
            ]);
        }

        $images = $product->images()->get();
        $mainKey = (string) $request->input('main_image', '');
        $main = null;

        if (str_starts_with($mainKey, 'new-')) {
            $main = $created[(int) substr($mainKey, 4)] ?? null;
        } elseif ($mainKey !== '') {
            $main = $images->firstWhere('id', (int) $mainKey);
        }

        $main ??= $images->firstWhere('is_main', true) ?? $images->first();

        foreach ($images->values() as $index => $image) {
            $image->update([
                'is_main' => $main && $image->id === $main->id,
                'sort_order' => $index,
            ]);
        }
    }

    private function nextSkuCode(Product $product): string
    {
        do {
            $code = 'CCU-'.$product->id.'-'.Str::upper(Str::random(4));
        } while (ProductSku::withTrashed()->where('sku_code', $code)->exists());

        return $code;
    }

    private function brandId(?string $name): ?int
    {
        if (! $name) {
            return null;
        }

        $brand = Brand::query()->firstOrCreate(
            ['brand_name' => $name],
            ['status' => 'ACTIVE'],
        );

        return $brand->id;
    }

    private function listingPrices(array $rows): array
    {
        $cheapest = collect($rows)->sortBy(fn (array $row) => (float) $row['sale_price'])->first();

        return [
            'regular' => $cheapest['regular_price'] ?? 0,
            'sale' => $cheapest['sale_price'] ?? 0,
        ];
    }

    private function autosaveResponse(Product $product)
    {
        $product->load(['images', 'skus']);
        $main = $product->images->firstWhere('is_main', true) ?? $product->images->first();

        return response()->json([
            'id' => $product->id,
            'savedAt' => now()->format('H:i'),
            'mainImageId' => $main?->id,
            'skus' => $product->skus->sortBy('sort_order')->values()->map(fn (ProductSku $sku) => [
                'id' => $sku->id,
            ])->all(),
            'images' => $product->images->map(fn (ProductImage $image) => [
                'id' => $image->id,
                'url' => $image->image_url,
                'isMain' => (bool) $image->is_main,
            ])->values()->all(),
        ]);
    }

    private function storeCard(): array
    {
        $store = SellerContext::store();
        $policy = $store->policies()->orderByDesc('version_no')->first();

        return [
            'name' => $store->store_name,
            'logo' => $store->logo_url,
            'banner' => $store->banner_image_url,
            'shippingNotice' => $policy?->shipping_policy_notice,
            'exchangeNotice' => $policy?->exchange_return_policy_notice,
        ];
    }

    private function own(Product $product): Product
    {
        abort_unless($product->store_id === SellerContext::store()->id, 404, '내 스토어의 상품이 아니거나 이미 삭제된 상품입니다.');

        return $product->load(['images', 'skus', 'brand', 'category']);
    }

    private function iniBytes(string $key): int
    {
        $value = trim((string) ini_get($key));
        if ($value === '' || $value === '0') {
            return PHP_INT_MAX;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function formProps(?Product $product): array
    {
        return [
            'section' => 'products',
            'categories' => Category::query()
                ->where('is_active', true)
                ->orderBy('display_order')
                ->get(['id', 'category_name'])
                ->map(fn (Category $category) => [
                    'id' => $category->id,
                    'name' => $category->category_name,
                ])
                ->values()
                ->all(),
            'store' => $this->storeCard(),
            'uploadLimits' => [
                'imageBytes' => 5 * 1024 * 1024,
                'serverBytes' => min(
                    $this->iniBytes('upload_max_filesize'),
                    $this->iniBytes('post_max_size'),
                ),
            ],
            'product' => $product ? [
                'id' => $product->id,
                'product_name' => $product->product_name,
                'description' => $product->description ?? '',
                'category_id' => $product->category_id,
                'brand_name' => $product->brand?->brand_name ?? '',
                'regular_price' => ProductView::money($product->regular_price),
                'sale_price' => ProductView::money($product->sale_price),
                'sale_status' => $product->sale_status ?: 'ON_SALE',
                'discount_starts_at' => $product->discount_starts_at?->format('Y-m-d\TH:i'),
                'discount_ends_at' => $product->discount_ends_at?->format('Y-m-d\TH:i'),
                'images' => $product->images->map(fn (ProductImage $image) => [
                    'id' => $image->id,
                    'url' => $image->image_url,
                    'isMain' => (bool) $image->is_main,
                ])->values()->all(),
                'skus' => $product->skus->map(fn (ProductSku $sku) => [
                    'id' => $sku->id,
                    'option_name' => $sku->option_name,
                    'option_group' => $sku->option_group,
                    'regular_price' => ProductView::skuRegular($product, $sku),
                    'sale_price' => ProductView::skuSale($product, $sku),
                    'stock_quantity' => $sku->stock_quantity,
                    'sold_out' => $sku->status === 'SOLD_OUT',
                    // 처리 중인 주문 수. 1건 이상이면 화면에서 옵션 삭제를 막는다.
                    'open_orders' => OpenOrders::forSku($sku->id),
                ])->values()->all(),
            ] : null,
        ];
    }
}
