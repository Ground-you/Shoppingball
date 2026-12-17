<?php

namespace App\Http\Controllers;

use App\Models\Buyer;
use App\Models\Order;
use App\Support\OrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class BuyerOrderController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function show(Order $order)
    {
        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();

        return view('app', [
            'page' => [
                'component' => 'BuyerOrder',
                'shortcuts' => ['오늘도착', '신선마켓', '골드딜', '기획전', '해외직구', '브랜드특가'],
                'buyer' => [
                    'loginId' => $buyer->login_id,
                    'name' => $buyer->buyer_name,
                    'nickname' => $buyer->nickname,
                ],
                'order' => $this->orders->buyerDetail($buyer, $order),
            ],
        ]);
    }

    public function confirm(Order $order)
    {
        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();
        abort_unless($order->buyer_id === $buyer->id, 404);

        $this->orders->confirmPurchase($buyer, $order);

        return response()->json(['redirect' => route('orders.show', $order)]);
    }

    public function cancel(Request $request, Order $order)
    {
        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();
        abort_unless($order->buyer_id === $buyer->id, 404);

        $data = $request->validate([
            'reason_code' => ['required', 'string', Rule::in(['CHANGE_MIND', 'MISTAKE', 'OTHER'])],
            'reason_detail' => ['nullable', 'string', 'max:500'],
        ], [
            'reason_code.required' => '취소 사유를 선택해 주세요.',
        ]);

        $this->orders->requestCancel($buyer, $order, (string) ($data['reason_detail'] ?? ''), $data['reason_code']);

        return response()->json(['redirect' => route('orders.show', $order)]);
    }

    public function exchange(Request $request, Order $order)
    {
        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();
        abort_unless($order->buyer_id === $buyer->id, 404);

        $request->merge([
            'reason_detail' => trim((string) $request->input('reason_detail')),
        ]);

        $data = $request->validate([
            'order_item_id' => ['required', 'integer'],
            'exchange_product_sku_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1'],
            'reason_code' => ['nullable', 'string'],
            'reason_detail' => ['nullable', 'string', 'max:500'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
        ], [
            'exchange_product_sku_id.required' => '교환할 옵션을 선택해 주세요.',
        ]);

        $this->orders->requestExchange(
            $buyer,
            $order,
            (int) $data['order_item_id'],
            (int) $data['exchange_product_sku_id'],
            (int) $data['quantity'],
            (string) ($data['reason_detail'] ?? ''),
            $data['reason_code'] ?? 'CHANGE_MIND',
            [
                'postal_code' => $data['postal_code'] ?? null,
                'address_line1' => $data['address_line1'] ?? null,
                'address_line2' => $data['address_line2'] ?? null,
            ],
        );

        return response()->json(['redirect' => route('orders.show', $order)]);
    }

    public function returnOrder(Request $request, Order $order)
    {
        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();
        abort_unless($order->buyer_id === $buyer->id, 404);

        $request->merge([
            'reason_detail' => trim((string) $request->input('reason_detail')),
        ]);

        $data = $request->validate([
            'reason_code' => ['nullable', 'string'],
            'reason_detail' => ['nullable', 'string', 'max:500'],
            'items' => ['nullable', 'array'],
            'items.*.order_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
        ]);

        $this->orders->requestReturn(
            $buyer,
            $order,
            (string) ($data['reason_detail'] ?? ''),
            $data['reason_code'] ?? 'CHANGE_MIND',
            $data['items'] ?? [],
            [
                'postal_code' => $data['postal_code'] ?? null,
                'address_line1' => $data['address_line1'] ?? null,
                'address_line2' => $data['address_line2'] ?? null,
            ],
        );

        return response()->json(['redirect' => route('orders.show', $order)]);
    }

    public function destroy(Order $order)
    {
        /** @var Buyer $buyer */
        $buyer = Auth::guard('buyer')->user();
        abort_unless($order->buyer_id === $buyer->id, 404);

        $this->orders->hideFromBuyer($buyer, $order);

        return response()->json(['redirect' => route('mypage')]);
    }
}
