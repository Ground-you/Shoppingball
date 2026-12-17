<?php

namespace App\Support;

use App\Models\Buyer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductSku;
use App\Models\Review;
use App\Models\Store;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ReviewService
{
    public const MAX_PHOTOS = 3;

    private const PER_PAGE = 10;

    public function __construct(private OrderService $orders) {}

    /**
     * 후기 작성. 배송완료/구매확정된 주문의 상품이고 환불되지 않았으며 아직 후기가 없을 때만 가능하다.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function create(Buyer $buyer, OrderItem $item, int $rating, string $content, array $files): Review
    {
        $this->assertPhotoCount(count($files));

        $uploaded = [];

        try {
            return DB::transaction(function () use ($buyer, $item, $rating, $content, $files, &$uploaded) {
                // 같은 주문상품에 동시에 두 번 작성되지 않도록 행을 잠근다.
                $item = OrderItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
                $order = $item->order()->with(['items', 'claims', 'payments'])->firstOrFail();

                abort_unless($order->buyer_id === $buyer->id, 404);

                $this->assertReviewable($item, $order);

                if (Review::withTrashed()->where('order_item_id', $item->id)->exists()) {
                    throw ValidationException::withMessages(['review' => '이미 후기를 작성한 상품입니다.']);
                }

                $sku = ProductSku::query()->find($item->product_sku_id);

                if (! $sku) {
                    throw ValidationException::withMessages(['review' => '상품 정보를 찾을 수 없어 후기를 작성할 수 없습니다.']);
                }

                foreach ($files as $file) {
                    $uploaded[] = PublicUpload::store($file, 'reviews');
                }

                $review = Review::query()->create([
                    'order_item_id' => $item->id,
                    'buyer_id' => $buyer->id,
                    'product_id' => $sku->product_id,
                    'rating' => $rating,
                    'content' => $content,
                    'photos' => $uploaded ?: null,
                ]);

                $this->refreshProduct($sku->product_id);

                return $review;
            });
        } catch (Throwable $exception) {
            $this->deleteFiles($uploaded);

            throw $exception;
        }
    }

    /**
     * 후기 수정. 별점/내용을 바꾸고, 기존 사진 중 남길 것과 새로 올릴 사진을 정한다.
     *
     * @param  array<int, string>  $keep
     * @param  array<int, UploadedFile>  $files
     */
    public function update(Buyer $buyer, Review $review, int $rating, string $content, array $keep, array $files): Review
    {
        $uploaded = [];
        $removed = [];

        try {
            $review = DB::transaction(function () use ($buyer, $review, $rating, $content, $keep, $files, &$uploaded, &$removed) {
                $review = Review::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();

                abort_unless($review->buyer_id === $buyer->id, 404);

                $current = $review->photos ?? [];
                $kept = array_values(array_intersect($current, $keep));
                $this->assertPhotoCount(count($kept) + count($files));

                foreach ($files as $file) {
                    $uploaded[] = PublicUpload::store($file, 'reviews');
                }

                $removed = array_values(array_diff($current, $kept));
                $photos = array_merge($kept, $uploaded);

                $review->update([
                    'rating' => $rating,
                    'content' => $content,
                    'photos' => $photos ?: null,
                ]);

                $this->refreshProduct($review->product_id);

                return $review;
            });
        } catch (Throwable $exception) {
            $this->deleteFiles($uploaded);

            throw $exception;
        }

        $this->deleteFiles($removed);

        return $review;
    }

    /** 후기 삭제. 같은 주문상품에 다시 쓸 수 있도록 완전히 지운다. */
    public function delete(Buyer $buyer, Review $review): void
    {
        $photos = [];

        DB::transaction(function () use ($buyer, $review, &$photos) {
            $review = Review::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();

            abort_unless($review->buyer_id === $buyer->id, 404);

            $photos = $review->photos ?? [];
            $productId = $review->product_id;
            $review->forceDelete();

            $this->refreshProduct($productId);
        });

        $this->deleteFiles($photos);
    }

    /** 판매자 답글 등록·수정. $reply가 비어 있으면 답글을 지운다. */
    public function reply(Store $store, Review $review, ?string $reply): Review
    {
        $review->loadMissing('product');

        abort_unless($review->product && $review->product->store_id === $store->id, 404);

        $reply = trim((string) $reply);

        $review->update([
            'seller_reply' => $reply !== '' ? $reply : null,
            'replied_at' => $reply !== '' ? now() : null,
        ]);

        return $review;
    }

    /** 상품 상세 화면용 후기 목록(최신순, 10개씩). */
    public function forProduct(Product $product, int $page = 1, ?int $viewerId = null): array
    {
        $paginator = Review::query()
            ->with(['buyer', 'orderItem'])
            ->where('product_id', $product->id)
            ->whereNull('hidden_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));

        return [
            'summary' => [
                'rating' => (float) $product->rating,
                'count' => (int) $product->review_count,
            ],
            'page' => $paginator->currentPage(),
            'hasMore' => $paginator->hasMorePages(),
            'items' => $paginator->getCollection()->map(fn (Review $review) => $this->present($review, $viewerId))->values()->all(),
        ];
    }

    /** 판매자 후기 관리 화면용 목록. */
    public function forStore(Store $store, bool $unansweredOnly, int $page = 1): array
    {
        $productIds = Product::withTrashed()->where('store_id', $store->id)->select('id');

        $paginator = Review::query()
            ->with(['buyer', 'orderItem', 'product'])
            ->whereIn('product_id', $productIds)
            ->when($unansweredOnly, fn ($query) => $query->whereNull('seller_reply'))
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'page', max(1, $page));

        $unanswered = Review::query()->whereIn('product_id', $productIds)->whereNull('seller_reply')->count();

        return [
            'reviews' => $paginator->getCollection()->map(function (Review $review) {
                return array_merge($this->present($review), [
                    'productId' => $review->product_id,
                    'productName' => $review->product?->product_name,
                ]);
            })->values()->all(),
            'unanswered' => $unanswered,
            'page' => $paginator->currentPage(),
            'lastPage' => $paginator->lastPage(),
        ];
    }

    public function present(Review $review, ?int $viewerId = null): array
    {
        return [
            'id' => $review->id,
            'rating' => $review->rating,
            'content' => $review->content,
            'photos' => $review->photos ?? [],
            'author' => $this->authorName($review),
            'option' => $review->orderItem?->option_name,
            'createdAt' => $review->created_at?->format('Y-m-d'),
            'sellerReply' => $review->seller_reply,
            'repliedAt' => $review->replied_at?->format('Y-m-d'),
            'mine' => $viewerId !== null && $review->buyer_id === $viewerId,
            'verified' => true,
            'helpful' => (int) DB::table('review_helpfuls')->where('review_id', $review->id)->count(),
            'helped' => $viewerId !== null && DB::table('review_helpfuls')->where('review_id', $review->id)->where('buyer_id', $viewerId)->exists(),
        ];
    }

    private function assertReviewable(OrderItem $item, Order $order): void
    {
        $blocker = $this->orders->reviewBlocker($order, $item);

        if ($blocker !== null) {
            throw ValidationException::withMessages(['review' => $blocker]);
        }
    }

    private function assertPhotoCount(int $count): void
    {
        if ($count > self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => '사진은 최대 '.self::MAX_PHOTOS.'장까지 올릴 수 있습니다.']);
        }
    }

    private function authorName(Review $review): string
    {
        $buyer = $review->buyer;

        if (! $buyer || $buyer->trashed()) {
            return '탈퇴한 회원';
        }

        $name = trim((string) ($buyer->nickname ?: $buyer->buyer_name));
        $length = mb_strlen($name);

        if ($length <= 1) {
            return '*';
        }

        return mb_substr($name, 0, 1).str_repeat('*', min($length - 1, 4));
    }

    private function refreshProduct(int $productId): void
    {
        $stats = Review::query()
            ->where('product_id', $productId)
            ->whereNull('hidden_at')
            ->selectRaw('COUNT(*) as review_count, COALESCE(AVG(rating), 0) as average')
            ->first();

        Product::withTrashed()->whereKey($productId)->update([
            'rating' => round((float) $stats->average, 1),
            'review_count' => (int) $stats->review_count,
        ]);
    }

    /** @param  array<int, string>  $urls */
    private function deleteFiles(array $urls): void
    {
        foreach ($urls as $url) {
            PublicUpload::delete($url);
        }
    }
}
