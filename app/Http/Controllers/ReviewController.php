<?php

namespace App\Http\Controllers;

use App\Models\Buyer;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Support\ReviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ReviewController extends Controller
{
    public function __construct(private ReviewService $reviews) {}

    /** 상품 상세 화면의 후기 더보기(JSON). */
    public function index(Request $request, Product $product)
    {
        $buyer = Auth::guard('buyer')->user();

        return response()->json(
            $this->reviews->forProduct($product, (int) $request->query('page', 1), $buyer?->id)
        );
    }

    public function store(Request $request, OrderItem $item)
    {
        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();
        $data = $this->validated($request);

        $this->reviews->create($buyer, $item, $data['rating'], $data['content'], $request->file('photos', []) ?? []);

        return response()->json(['redirect' => route('mypage')]);
    }

    public function helpful(Review $review)
    {
        $buyer = Auth::guard('buyer')->user();
        $existing = DB::table('review_helpfuls')->where('review_id', $review->id)->where('buyer_id', $buyer->id)->first();

        if ($existing) {
            DB::table('review_helpfuls')->where('id', $existing->id)->delete();
            $helped = false;
        } else {
            DB::table('review_helpfuls')->insert([
                'review_id' => $review->id,
                'buyer_id' => $buyer->id,
                'created_at' => now(),
            ]);
            $helped = true;
        }

        return response()->json([
            'helped' => $helped,
            'helpful' => DB::table('review_helpfuls')->where('review_id', $review->id)->count(),
        ]);
    }

    public function update(Request $request, Review $review)
    {
        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();
        $data = $this->validated($request);

        $this->reviews->update(
            $buyer,
            $review,
            $data['rating'],
            $data['content'],
            $data['keep_photos'] ?? [],
            $request->file('photos', []) ?? [],
        );

        return response()->json(['redirect' => route('mypage')]);
    }

    public function destroy(Review $review)
    {
        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();

        $this->reviews->delete($buyer, $review);

        return response()->json(['redirect' => route('mypage')]);
    }

    private function validated(Request $request): array
    {
        $request->merge(['content' => trim((string) $request->input('content'))]);

        return $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'content' => ['required', 'string', 'min:10', 'max:1000'],
            'photos' => ['nullable', 'array', 'max:'.ReviewService::MAX_PHOTOS],
            'photos.*' => ['file', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
            'keep_photos' => ['nullable', 'array'],
            'keep_photos.*' => ['string'],
        ], [
            'rating.required' => '별점을 선택해 주세요.',
            'rating.integer' => '별점을 선택해 주세요.',
            'rating.between' => '별점은 1점부터 5점까지 선택할 수 있습니다.',
            'content.required' => '후기 내용을 입력해 주세요.',
            'content.min' => '후기는 10자 이상 입력해 주세요.',
            'content.max' => '후기는 1000자까지 입력할 수 있습니다.',
            'photos.max' => '사진은 최대 '.ReviewService::MAX_PHOTOS.'장까지 올릴 수 있습니다.',
            'photos.*.mimes' => '사진은 jpg, png, webp, gif 파일만 올릴 수 있습니다.',
            'photos.*.max' => '사진 한 장은 5MB 이하여야 합니다.',
            'photos.*.uploaded' => '사진을 올리지 못했습니다. 파일 크기(5MB 이하)와 형식을 확인해 주세요.',
            'photos.*.file' => '사진 파일만 올릴 수 있습니다.',
        ]);
    }
}
