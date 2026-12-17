<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Support\ProductView;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CatalogController extends Controller
{
    public function index(Request $request)
    {
        $this->ensureCategories();
        $categories = Category::query()->where('is_active', true)->orderBy('display_order')->get();
        $categoryName = trim((string) $request->query('category', ''));
        $category = $categories->firstWhere('category_name', $categoryName);
        $sort = $request->query('sort', 'latest');
        $sort = in_array($sort, ['latest', 'price_asc', 'price_desc', 'rating', 'popular'], true) ? $sort : 'latest';
        $min = $request->filled('min') ? max(0, (int) $request->query('min')) : null;
        $max = $request->filled('max') ? max(0, (int) $request->query('max')) : null;
        $buyer = Auth::guard('buyer')->user();
        $wished = $buyer
            ? DB::table('wishlists')->where('buyer_id', $buyer->id)->pluck('product_id')->all()
            : [];

        $query = Product::query()
            ->with(['images', 'skus'])
            ->where('sale_status', 'ON_SALE')
            ->where('approval_status', 'APPROVED')
            ->whereHas('store', fn ($store) => $store->where('operation_status', 'OPEN')->whereHas('seller'));

        if ($request->filled('q')) {
            $term = '%'.addcslashes(trim((string) $request->query('q')), '%_\\').'%';
            $query->where('product_name', 'ilike', $term);
        }

        if ($category) {
            $query->where('category_id', $category->id);
        }

        if ($min !== null) {
            $query->where('sale_price', '>=', $min);
        }

        if ($max !== null) {
            $query->where('sale_price', '<=', $max);
        }

        match ($sort) {
            'price_asc' => $query->orderBy('sale_price'),
            'price_desc' => $query->orderByDesc('sale_price'),
            'rating' => $query->orderByDesc('rating')->orderByDesc('review_count'),
            'popular' => $query->orderByDesc(DB::raw('(select count(*) from order_items oi inner join product_skus ps on ps.id = oi.product_sku_id where ps.product_id = products.id)')),
            default => $query->orderByDesc('display_order')->latest(),
        };

        return view('app', [
            'page' => [
                'component' => 'Catalog',
                'shortcuts' => ['오늘도착', '신선마켓', '골드딜', '기획전', '해외직구', '브랜드특가'],
                'buyer' => $buyer ? [
                    'loginId' => $buyer->login_id,
                    'name' => $buyer->buyer_name,
                    'nickname' => $buyer->nickname,
                ] : null,
                'q' => trim((string) $request->query('q', '')),
                'category' => $categoryName,
                'sort' => $sort,
                'min' => $min,
                'max' => $max,
                'categories' => $categories->pluck('category_name')->values(),
                'products' => $query->limit(60)->get()->map(function (Product $product) use ($wished) {
                    $card = ProductView::card($product);

                    return $card + [
                        'productId' => $product->id,
                        'wished' => in_array($product->id, $wished, true),
                    ];
                })->values(),
            ],
        ]);
    }

    public function wishes()
    {
        $buyer = Auth::guard('buyer')->user();
        $products = Product::query()
            ->with(['images', 'skus'])
            ->whereIn('id', DB::table('wishlists')->where('buyer_id', $buyer->id)->pluck('product_id'))
            ->where('sale_status', 'ON_SALE')
            ->latest()
            ->get()
            ->map(fn (Product $product) => ProductView::card($product) + ['productId' => $product->id, 'wished' => true])
            ->values();

        return view('app', [
            'page' => [
                'component' => 'Catalog',
                'shortcuts' => ['오늘도착', '신선마켓', '골드딜', '기획전', '해외직구', '브랜드특가'],
                'buyer' => [
                    'loginId' => $buyer->login_id,
                    'name' => $buyer->buyer_name,
                    'nickname' => $buyer->nickname,
                ],
                'q' => '',
                'category' => '',
                'sort' => 'latest',
                'min' => null,
                'max' => null,
                'categories' => Category::query()->where('is_active', true)->orderBy('display_order')->pluck('category_name')->values(),
                'wishes' => true,
                'products' => $products,
            ],
        ]);
    }

    private function ensureCategories(): void
    {
        if (Category::query()->exists()) {
            return;
        }

        foreach (['패션의류', '뷰티', '식품', '주방용품', '생활용품', '가전디지털', '스포츠', '완구', '반려용품', '자동차용품'] as $index => $name) {
            Category::query()->create([
                'category_name' => $name,
                'display_order' => $index + 1,
                'is_active' => true,
            ]);
        }
    }
}
