<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\Review;
use App\Support\ReviewService;
use App\Support\SellerContext;
use App\Support\SellerPage;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function __construct(private ReviewService $reviews) {}

    public function index(Request $request)
    {
        $filter = $request->query('filter') === 'unanswered' ? 'unanswered' : '';
        $data = $this->reviews->forStore(SellerContext::store(), $filter === 'unanswered', (int) $request->query('page', 1));

        return SellerPage::render('SellerReviews', array_merge($data, [
            'section' => 'reviews',
            'filter' => $filter,
        ]));
    }

    public function reply(Request $request, Review $review)
    {
        $request->merge(['reply' => trim((string) $request->input('reply'))]);

        $data = $request->validate([
            'reply' => ['required', 'string', 'max:1000'],
        ], [
            'reply.required' => '답글 내용을 입력해 주세요.',
            'reply.max' => '답글은 1000자까지 입력할 수 있습니다.',
        ]);

        $review = $this->reviews->reply(SellerContext::store(), $review, $data['reply']);

        return response()->json([
            'sellerReply' => $review->seller_reply,
            'repliedAt' => $review->replied_at?->format('Y-m-d'),
        ]);
    }

    public function destroyReply(Review $review)
    {
        $this->reviews->reply(SellerContext::store(), $review, null);

        return response()->json(['sellerReply' => null, 'repliedAt' => null]);
    }
}
