<?php

namespace App\Support;

use App\Models\Buyer;
use App\Models\BuyerAddress;
use App\Models\CartItem;
use App\Models\Carrier;
use App\Models\Order;
use App\Models\OrderClaim;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Policy;
use App\Models\ProductSku;
use App\Models\Refund;
use App\Models\Review;
use App\Models\Shipment;
use App\Models\Store;
use App\Payments\PaymentGateway;
use App\Payments\PaymentResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderService
{
    /** 같은 종류의 요청(취소/교환/환불)을 한 주문에서 거절당할 수 있는 최대 횟수. 이만큼 거절되면 더 접수하지 않는다. */
    public const MAX_REJECTED_CLAIMS = 2;

    public function __construct(private PaymentGateway $gateway) {}

    public function driver(): string
    {
        return $this->gateway->driver();
    }

    public function checkout(Buyer $buyer, int $skuId, int $quantity, array $address, ?string $paymentKey = null, bool $deferCharge = false): Order
    {
        return $this->checkoutItems($buyer, [['sku_id' => $skuId, 'quantity' => $quantity]], $address, $paymentKey, $deferCharge);
    }

    /**
     * 한 판매자의 상품 여러 개를 한 주문으로 결제한다. (바로구매는 1개, 장바구니는 여러 개)
     *
     * @param  array<int, array{sku_id:int, quantity:int}>  $lines
     */
    public function checkoutItems(Buyer $buyer, array $lines, array $address, ?string $paymentKey = null, bool $deferCharge = false): Order
    {
        $quantities = [];

        foreach ($lines as $line) {
            $id = (int) $line['sku_id'];
            $quantities[$id] = ($quantities[$id] ?? 0) + (int) $line['quantity'];
        }

        if (! $quantities) {
            throw ValidationException::withMessages(['sku' => '주문할 상품이 없습니다.']);
        }

        ksort($quantities);

        return DB::transaction(function () use ($buyer, $quantities, $address, $paymentKey, $deferCharge) {
            // 교착 방지를 위해 id 순서대로 잠근다.
            $skus = ProductSku::query()->whereIn('id', array_keys($quantities))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            // 다른 구매자가 결제 진행 중이라 잡아 둔 수량 (내 결제 대기분은 제외)
            $held = StockReservation::reserved(array_keys($quantities), $buyer->id);
            $store = null;
            $rows = [];
            $productAmount = 0;

            foreach ($quantities as $skuId => $quantity) {
                $sku = $skus->get($skuId);

                if (! $sku) {
                    throw ValidationException::withMessages(['sku' => '상품 옵션을 찾을 수 없습니다.']);
                }

                $sku->load(['product.store.seller']);
                $product = $sku->product;
                $itemStore = $product?->store;

                if (
                    ! $product
                    || ! $itemStore
                    || ! $itemStore->seller
                    || $product->sale_status !== 'ON_SALE'
                    || $product->approval_status !== 'APPROVED'
                    || $itemStore->operation_status !== 'OPEN'
                    || $sku->status !== 'ON_SALE'
                ) {
                    throw ValidationException::withMessages(['sku' => '지금 구매할 수 없는 상품이 있습니다: '.($product?->product_name ?? '알 수 없는 상품')]);
                }

                if ($store && $store->id !== $itemStore->id) {
                    throw ValidationException::withMessages(['sku' => '서로 다른 판매자의 상품은 한 번에 주문할 수 없습니다.']);
                }

                $store = $itemStore;

                $label = $product->product_name.' '.$sku->option_name;

                if ($sku->stock_quantity < 1) {
                    throw ValidationException::withMessages(['quantity' => '품절된 상품입니다: '.$label]);
                }

                if ($sku->stock_quantity < $quantity) {
                    throw ValidationException::withMessages(['quantity' => '재고가 부족합니다. (남은 수량 '.$sku->stock_quantity.'개): '.$label]);
                }

                if (StockReservation::available($sku, $held) < $quantity) {
                    throw ValidationException::withMessages(['quantity' => '다른 구매자가 결제를 진행 중입니다. 잠시 후 다시 시도해 주세요: '.$label]);
                }

                $unit = ProductView::skuSale($product, $sku);
                $rows[] = ['sku' => $sku, 'product' => $product, 'quantity' => $quantity, 'unit' => $unit];
                $productAmount += $unit * $quantity;
            }

            $policy = $this->policyFor($store);
            $shipping = $this->shippingFee($policy, $productAmount);
            $final = $productAmount + $shipping;
            // 0원 주문은 토스 결제창을 거치지 않고(토스는 0원을 받지 않는다) 바로 주문을 완료한다.
            $free = $final <= 0;
            $deferCharge = $deferCharge && ! $free;
            $orderNumber = $this->number('C');
            $orderName = $this->orderName(array_map(fn ($row) => $row['product']->product_name, $rows));
            $skuIds = array_keys($quantities);

            $createItems = function (Order $order) use ($rows, $store, $policy) {
                foreach ($rows as $row) {
                    OrderItem::query()->create([
                        'order_id' => $order->id,
                        'product_sku_id' => $row['sku']->id,
                        'store_id' => $store->id,
                        'applied_policy_id' => $policy->id,
                        'product_name' => $row['product']->product_name,
                        'option_name' => $row['sku']->option_name,
                        'unit_price' => $row['unit'],
                        'quantity' => $row['quantity'],
                        'item_amount' => $row['unit'] * $row['quantity'],
                        'item_status' => 'PREPARING',
                    ]);
                }
            };

            $fields = [
                'recipient_name' => $address['recipient_name'],
                'recipient_phone' => $address['recipient_phone'],
                'shipping_postal_code' => $address['postal_code'],
                'shipping_address_line1' => $address['address_line1'],
                'shipping_address_line2' => $address['address_line2'] ?? null,
                'delivery_request' => $address['delivery_request'] ?? null,
                'total_product_amount' => $productAmount,
                'shipping_fee' => $shipping,
                'final_payment_amount' => $final,
                'ordered_at' => now(),
            ];

            if ($deferCharge) {
                // 결제창이 열려 있는 동안(마감 시각까지) 이 상품들의 재고를 계속 잡아 둔다.
                StockReservation::touch($buyer->id, $quantities);

                // 같은 상품 구성의 결제대기 주문이 있으면 새로 만들지 않고 갱신한다.
                $pending = Order::query()
                    ->with('items')
                    ->where('buyer_id', $buyer->id)
                    ->where('order_status', 'PENDING_PAYMENT')
                    ->lockForUpdate()
                    ->latest('id')
                    ->get()
                    ->first(fn (Order $candidate) => $candidate->items->pluck('product_sku_id')->map(fn ($id) => (int) $id)->sort()->values()->all() === $skuIds);

                if ($pending) {
                    $pending->forceFill($fields)->save();
                    $pending->items()->delete();
                    $createItems($pending);

                    return $pending;
                }
            }

            $order = Order::query()->create($fields + [
                'order_number' => $orderNumber,
                'buyer_id' => $buyer->id,
                'order_status' => $deferCharge ? 'PENDING_PAYMENT' : 'PAID',
            ]);

            $createItems($order);

            if ($deferCharge) {
                return $order;
            }

            $result = $free
                ? new PaymentResult(true, 'free-'.$orderNumber)
                : $this->gateway->charge([
                    'orderNumber' => $orderNumber,
                    'amount' => $final,
                    'orderName' => $orderName,
                    'paymentKey' => $paymentKey,
                ]);

            if (! $result->successful) {
                throw ValidationException::withMessages([
                    'payment' => $result->message ?: '결제에 실패했습니다.',
                ]);
            }

            Payment::query()->create([
                'order_id' => $order->id,
                'payment_method' => $free ? 'free' : $this->gateway->driver(),
                'payment_amount' => $final,
                'payment_status' => 'PAID',
                'transaction_id' => $result->transactionId,
                'paid_at' => now(),
            ]);

            foreach ($rows as $row) {
                $this->takeStock($row['sku'], $row['quantity']);
            }

            $this->clearCart($buyer->id, $skuIds);
            StockReservation::release($buyer->id);

            return $order;
        });
    }

    public function orderName(array $productNames): string
    {
        $first = (string) ($productNames[0] ?? '');
        $name = count($productNames) > 1 ? $first.' 외 '.(count($productNames) - 1).'건' : $first;

        return mb_substr($name, 0, 100);
    }

    private function clearCart(int $buyerId, array $skuIds): void
    {
        CartItem::query()->where('buyer_id', $buyerId)->whereIn('product_sku_id', $skuIds)->delete();
    }

    public function confirmToss(Buyer $buyer, string $orderNumber, string $paymentKey, int $amount): Order
    {
        $order = Order::query()
            ->with('items')
            ->where('buyer_id', $buyer->id)
            ->where('order_number', $orderNumber)
            ->first();

        if (! $order) {
            throw ValidationException::withMessages(['order' => '주문을 찾을 수 없습니다.']);
        }

        if (in_array($order->order_status, ['PAID', 'ACCEPTED', 'PREPARING', 'SHIPPING', 'DELIVERED', 'CONFIRMED'], true) && $order->payments()->where('payment_status', 'PAID')->exists()) {
            return $order;
        }

        if ($order->order_status !== 'PENDING_PAYMENT') {
            throw ValidationException::withMessages(['order' => '결제할 수 없는 주문입니다.']);
        }

        if (ProductView::money($order->final_payment_amount) !== $amount) {
            throw ValidationException::withMessages(['amount' => '결제 금액이 주문 금액과 다릅니다.']);
        }

        $result = $this->gateway->charge([
            'orderNumber' => $order->order_number,
            'amount' => $amount,
            'orderName' => $this->orderName($order->items->pluck('product_name')->all()),
            'paymentKey' => $paymentKey,
        ]);

        if (! $result->successful) {
            throw ValidationException::withMessages([
                'payment' => $result->message ?: '결제에 실패했습니다.',
            ]);
        }

        try {
            DB::transaction(function () use ($order, $result, $amount) {
                $locked = Order::query()->whereKey($order->id)->lockForUpdate()->first();

                if ($locked->order_status !== 'PENDING_PAYMENT') {
                    return;
                }

                $locked->load('items');

                foreach ($locked->items as $item) {
                    $sku = ProductSku::query()->whereKey($item->product_sku_id)->lockForUpdate()->first();

                    if (! $sku || $sku->stock_quantity < $item->quantity) {
                        throw new \RuntimeException('stock');
                    }
                }

                foreach ($locked->items as $item) {
                    $sku = ProductSku::query()->whereKey($item->product_sku_id)->lockForUpdate()->first();
                    $this->takeStock($sku, (int) $item->quantity);
                }

                $locked->order_status = 'PAID';
                $locked->save();

                // 결제가 끝났으니 잡아 둔 재고는 풀고(실제 재고는 위에서 줄였다)
                StockReservation::release((int) $locked->buyer_id);

                $this->clearCart((int) $locked->buyer_id, $locked->items->pluck('product_sku_id')->all());

                Payment::query()->create([
                    'order_id' => $locked->id,
                    'payment_method' => 'toss',
                    'payment_amount' => $amount,
                    'payment_status' => 'PAID',
                    'transaction_id' => $result->transactionId,
                    'paid_at' => now(),
                ]);
            });
        } catch (\RuntimeException) {
            $this->gateway->refund([
                'transactionId' => $result->transactionId,
                'orderNumber' => $order->order_number,
                'amount' => $amount,
                'reason' => '재고 부족으로 결제를 취소합니다.',
            ]);

            throw ValidationException::withMessages(['quantity' => '재고가 부족해 결제를 취소했습니다.']);
        }

        return $order->fresh();
    }

    /** 결제를 취소했거나 결제 화면을 떠났을 때 이 구매자가 잡아 둔 재고를 풀어 다시 구매할 수 있게 한다. */
    public function releaseHolds(Buyer $buyer): void
    {
        StockReservation::release($buyer->id);
    }

    public function requestCancel(Buyer $buyer, Order $order, string $reason, string $reasonCode = 'OTHER'): void
    {
        DB::transaction(function () use ($buyer, $order, $reason, $reasonCode) {
            $order = $this->lockBuyerOrder($buyer, $order);

            if (! in_array($order->order_status, ['PAID', 'ACCEPTED', 'PREPARING'], true)) {
                throw ValidationException::withMessages(['order' => '발송 전 주문만 취소할 수 있습니다.']);
            }

            $this->guardRefunded($order);
            $this->guardOpenClaim($order);
            $this->guardRejectLimit($order, 'CANCEL');

            $claim = OrderClaim::query()->create([
                'claim_number' => $this->number('M'),
                'order_id' => $order->id,
                'claim_type' => 'CANCEL',
                'claim_status' => 'REQUESTED',
                'reason_code' => $this->assertReasonCode('cancel', $reasonCode),
                'reason_detail' => $this->reasonText('cancel', $reasonCode, $reason),
                'requested_at' => now(),
            ]);

            foreach ($order->items as $item) {
                $claim->items()->create([
                    'order_item_id' => $item->id,
                    'quantity' => $item->quantity,
                ]);
            }
        });
    }

    public function requestExchange(Buyer $buyer, Order $order, int $itemId, int $exchangeSkuId, int $quantity, string $reason, string $reasonCode = 'CHANGE_MIND', ?array $pickup = null): void
    {
        DB::transaction(function () use ($buyer, $order, $itemId, $exchangeSkuId, $quantity, $reason, $reasonCode, $pickup) {
            $order = $this->lockBuyerOrder($buyer, $order);
            $reasonCode = $this->assertReasonCode('exchange', $reasonCode);
            $reason = $this->reasonText('exchange', $reasonCode, $reason);

            if ($order->order_status === 'CANCELED') {
                throw ValidationException::withMessages(['order' => '취소된 주문은 교환할 수 없습니다.']);
            }

            $this->guardRefunded($order);
            $this->guardOpenClaim($order);
            $this->guardRejectLimit($order, 'EXCHANGE');
            $item = $order->items->firstWhere('id', $itemId);

            if (! $item) {
                throw ValidationException::withMessages(['order_item_id' => '주문 상품을 찾을 수 없습니다.']);
            }

            if ($quantity < 1 || $quantity > $item->quantity) {
                throw ValidationException::withMessages(['quantity' => '교환 수량은 주문 수량을 넘을 수 없습니다.']);
            }

            $current = ProductSku::query()->find($item->product_sku_id);
            $exchange = ProductSku::query()->find($exchangeSkuId);

            if (! $current || ! $exchange || $exchange->product_id !== $current->product_id) {
                throw ValidationException::withMessages(['exchange_product_sku_id' => '같은 상품의 옵션만 교환할 수 있습니다.']);
            }

            // 품절(SOLD_OUT) 옵션도 요청은 받는다. 재고 확인은 판매자가 승인할 때 한다.
            if (! in_array($exchange->status, ['ON_SALE', 'SOLD_OUT'], true)) {
                throw ValidationException::withMessages(['exchange_product_sku_id' => '판매가 중단된 옵션으로는 교환할 수 없습니다.']);
            }

            $pickup = $this->pickupAddress($order, $pickup);
            $policy = $this->policyFor($this->orderStore($order));

            $claim = OrderClaim::query()->create([
                'claim_number' => $this->number('M'),
                'order_id' => $order->id,
                'claim_type' => 'EXCHANGE',
                'claim_status' => 'REQUESTED',
                'reason_code' => $reasonCode,
                'reason_detail' => $reason,
                'pickup_postal_code' => $pickup['postal_code'],
                'pickup_address_line1' => $pickup['address_line1'],
                'pickup_address_line2' => $pickup['address_line2'],
                'shipping_fee_amount' => $this->claimShippingFee($policy, 'EXCHANGE', $reasonCode),
                'requested_at' => now(),
            ]);

            $claim->items()->create([
                'order_item_id' => $item->id,
                'quantity' => $quantity,
                'exchange_product_sku_id' => $exchange->id,
            ]);
        });
    }

    public function requestReturn(Buyer $buyer, Order $order, string $reason, string $reasonCode = 'CHANGE_MIND', array $lines = [], ?array $pickup = null): void
    {
        DB::transaction(function () use ($buyer, $order, $reason, $reasonCode, $lines, $pickup) {
            $order = $this->lockBuyerOrder($buyer, $order);
            $reasonCode = $this->assertReasonCode('return', $reasonCode);
            $reason = $this->reasonText('return', $reasonCode, $reason);

            if (! in_array($order->order_status, ['DELIVERED', 'CONFIRMED'], true)) {
                throw ValidationException::withMessages(['order' => '배송이 완료된 주문만 환불을 요청할 수 있습니다.']);
            }

            $this->guardRefunded($order);
            $this->guardOpenClaim($order);
            $this->guardRejectLimit($order, 'RETURN');

            $selected = $this->claimLines($order, $lines);
            $pickup = $this->pickupAddress($order, $pickup);
            $policy = $this->policyFor($this->orderStore($order));

            $claim = OrderClaim::query()->create([
                'claim_number' => $this->number('M'),
                'order_id' => $order->id,
                'claim_type' => 'RETURN',
                'claim_status' => 'REQUESTED',
                'reason_code' => $reasonCode,
                'reason_detail' => $reason,
                'pickup_postal_code' => $pickup['postal_code'],
                'pickup_address_line1' => $pickup['address_line1'],
                'pickup_address_line2' => $pickup['address_line2'],
                'shipping_fee_amount' => $this->claimShippingFee($policy, 'RETURN', $reasonCode),
                'requested_at' => now(),
            ]);

            foreach ($selected as $itemId => $quantity) {
                $claim->items()->create([
                    'order_item_id' => $itemId,
                    'quantity' => $quantity,
                ]);
            }
        });
    }

    public function confirmPurchase(Buyer $buyer, Order $order): void
    {
        DB::transaction(function () use ($buyer, $order) {
            $order = $this->lockBuyerOrder($buyer, $order);

            if ($order->order_status !== 'DELIVERED') {
                throw ValidationException::withMessages(['order' => '도착한 주문만 구매를 확정할 수 있습니다.']);
            }

            if ($this->claimInProgress($order)) {
                throw ValidationException::withMessages(['order' => '처리 중인 요청이 끝나면 구매를 확정할 수 있습니다.']);
            }

            $order->order_status = 'CONFIRMED';
            $order->save();
            $order->items()->update([
                'item_status' => 'CONFIRMED',
                'purchase_confirmed_at' => now(),
            ]);
        });
    }

    public function buyerDetail(Buyer $buyer, Order $order): array
    {
        abort_unless((int) $order->buyer_id === (int) $buyer->id && $order->buyer_hidden_at === null, 404);

        $row = collect($this->buyerOrders($buyer))->firstWhere('id', $order->id);
        abort_unless($row, 404);

        $order->load(['items', 'payments.refunds', 'claims.items.orderItem', 'claims.items.exchangeSku']);
        $policy = $this->policyFor($this->orderStore($order));
        $payment = $order->payments->sortByDesc('id')->first();

        return $row + [
            'canConfirm' => $order->order_status === 'DELIVERED' && ! $this->claimInProgress($order),
            'phone' => $order->recipient_phone,
            'postalCode' => $order->shipping_postal_code,
            'addressLine1' => $order->shipping_address_line1,
            'addressLine2' => $order->shipping_address_line2,
            'address' => trim($order->shipping_address_line1.' '.($order->shipping_address_line2 ?? '')),
            'deliveryRequest' => $order->delivery_request,
            'productAmount' => ProductView::money($order->total_product_amount),
            'shippingFee' => ProductView::money($order->shipping_fee),
            'returnFee' => ProductView::money($policy->return_shipping_fee),
            'exchangeFee' => ProductView::money($policy->exchange_shipping_fee),
            'sellerFaultCodes' => ['DEFECT', 'WRONG', 'DAMAGED'],
            'reasons' => $this->claimReasons(),
            'receipt' => [
                'number' => $order->order_number,
                'paidAt' => $payment?->paid_at?->format('Y-m-d H:i'),
                'method' => match ($payment?->payment_method) {
                    'toss' => '토스페이먼츠',
                    'free' => '무료',
                    default => '테스트 결제',
                },
                'productAmount' => ProductView::money($order->total_product_amount),
                'shippingFee' => ProductView::money($order->shipping_fee),
                'paid' => ProductView::money($payment?->payment_amount),
                'refund' => ProductView::money($order->payments->sum(fn (Payment $payment) => $payment->refunds->sum(fn (Refund $refund) => (float) $refund->refund_amount))),
            ],
            'claims' => $order->claims->sortByDesc('id')->values()->map(fn (OrderClaim $claim) => $this->presentClaim($claim))->all(),
        ];
    }

    public function claimReasons(): array
    {
        $afterDelivery = [
            ['code' => 'CHANGE_MIND', 'label' => '단순 변심'],
            ['code' => 'SIZE', 'label' => '사이즈나 색상이 기대와 달라요'],
            ['code' => 'DEFECT', 'label' => '상품이 불량이에요'],
            ['code' => 'WRONG', 'label' => '다른 상품이 왔어요'],
            ['code' => 'DAMAGED', 'label' => '배송 중 파손됐어요'],
            ['code' => 'OTHER', 'label' => '기타'],
        ];

        return [
            'cancel' => [
                ['code' => 'CHANGE_MIND', 'label' => '단순 변심'],
                ['code' => 'MISTAKE', 'label' => '잘못 주문했어요'],
                ['code' => 'OTHER', 'label' => '기타'],
            ],
            'return' => $afterDelivery,
            'exchange' => $afterDelivery,
        ];
    }

    public function hideFromBuyer(Buyer $buyer, Order $order): void
    {
        DB::transaction(function () use ($buyer, $order) {
            $order = $this->lockBuyerOrder($buyer, $order);

            if (! in_array($order->order_status, ['CANCELED', 'DELIVERED', 'CONFIRMED'], true)) {
                throw ValidationException::withMessages(['order' => '취소되었거나 배송이 완료된 주문만 삭제할 수 있습니다.']);
            }

            $order->forceFill(['buyer_hidden_at' => now()])->save();
        });
    }

    public function progress(Store $store, Order $order, string $action, ?int $carrierId = null, ?string $trackingNumber = null): void
    {
        DB::transaction(function () use ($store, $order, $action, $carrierId, $trackingNumber) {
            $order = $this->lockStoreOrder($store, $order);
            $order->load('shipments');
            $shipment = $order->shipments->firstWhere('shipment_type', 'OUTBOUND');

            if ($order->claims()->whereNotIn('claim_status', ['REJECTED', 'COMPLETED'])->exists()) {
                throw ValidationException::withMessages(['action' => '취소·환불·교환 요청을 먼저 처리해 주세요.']);
            }

            $carrier = null;

            if ($action === 'ship') {
                $carrier = Carrier::query()->where('is_active', true)->find($carrierId);

                if (! $carrier) {
                    throw ValidationException::withMessages(['carrier_id' => '택배사를 선택해 주세요.']);
                }
            } elseif ($carrierId) {
                $carrier = Carrier::query()->where('is_active', true)->find($carrierId);
            }

            if ($action === 'approve') {
                if ($order->order_status !== 'PAID') {
                    throw ValidationException::withMessages(['action' => '이 주문은 지금 그 상태로 바꿀 수 없습니다.']);
                }

                $order->order_status = 'ACCEPTED';
                $order->save();

                return;
            }

            if ($action === 'prepare') {
                if ($order->order_status !== 'ACCEPTED') {
                    throw ValidationException::withMessages(['action' => '이 주문은 지금 그 상태로 바꿀 수 없습니다.']);
                }

                $order->order_status = 'PREPARING';
                $order->save();
                $order->items()->update(['item_status' => 'PREPARING']);

                return;
            }

            if ($action === 'ready') {
                if ($order->order_status !== 'PREPARING' || $shipment) {
                    throw ValidationException::withMessages(['action' => '이 주문은 지금 그 상태로 바꿀 수 없습니다.']);
                }

                $shipment = $this->outboundShipment($order, $store);
                $shipment->shipment_status = 'PREPARING';
                $shipment->carrier_id = $carrier?->id ?? $shipment->carrier_id;
                $shipment->save();

                return;
            }

            if ($action === 'ship') {
                if ($order->order_status !== 'PREPARING' || ! $shipment || $shipment->shipment_status !== 'PREPARING') {
                    throw ValidationException::withMessages(['action' => '배송 준비를 먼저 해 주세요.']);
                }

                $trackingNumber = trim((string) $trackingNumber);

                if ($trackingNumber === '' || mb_strlen($trackingNumber) > 50) {
                    throw ValidationException::withMessages(['tracking_number' => '송장번호를 입력해 주세요.']);
                }

                $shipment->carrier_id = $carrier->id;
                $shipment->tracking_number = $trackingNumber;
                $shipment->shipment_status = 'SHIPPING';
                $shipment->dispatched_at = now();
                $shipment->save();
                $order->order_status = 'SHIPPING';
                $order->save();
                $order->items()->update(['item_status' => 'SHIPPING']);

                return;
            }

            if ($action === 'deliver') {
                if ($order->order_status !== 'SHIPPING') {
                    throw ValidationException::withMessages(['action' => '이 주문은 지금 그 상태로 바꿀 수 없습니다.']);
                }

                $shipment = $this->outboundShipment($order, $store);
                $shipment->shipment_status = 'DELIVERED';
                $shipment->delivered_at = now();
                $shipment->save();
                $order->order_status = 'DELIVERED';
                $order->save();
                $order->items()->update(['item_status' => 'DELIVERED']);

                return;
            }

            if ($action === 'delay') {
                if (! $shipment || $order->order_status === 'DELIVERED') {
                    throw ValidationException::withMessages(['action' => '발송 전이나 배송 중인 주문만 지연을 알릴 수 있습니다.']);
                }

                $reason = trim((string) $trackingNumber);

                if ($reason === '') {
                    throw ValidationException::withMessages(['delay_reason' => '지연 사유를 입력해 주세요.']);
                }

                $shipment->delay_reason = mb_substr($reason, 0, 200);
                $shipment->save();

                return;
            }

            throw ValidationException::withMessages(['action' => '처리할 수 없는 요청입니다.']);
        });
    }

    public function decideClaim(Store $store, Order $order, OrderClaim $claim, string $decision, ?string $rejectReason = null, ?string $trackingNumber = null): void
    {
        DB::transaction(function () use ($store, $order, $claim, $decision, $rejectReason, $trackingNumber) {
            $order = $this->lockStoreOrder($store, $order);
            $claim = $order->claims()->whereKey($claim->id)->lockForUpdate()->first();

            if (! $claim) {
                throw ValidationException::withMessages(['claim' => '요청을 찾을 수 없습니다.']);
            }

            $claim->load('items');
            $status = $claim->claim_status;

            if ($decision === 'reject') {
                if ($status !== 'REQUESTED') {
                    throw ValidationException::withMessages(['decision' => '요청 상태만 거절할 수 있습니다.']);
                }

                if (! $rejectReason) {
                    throw ValidationException::withMessages(['reject_reason' => '거절 사유를 입력해 주세요.']);
                }

                $claim->forceFill([
                    'claim_status' => 'REJECTED',
                    'reject_reason' => $rejectReason,
                    'responded_at' => now(),
                ])->save();

                return;
            }

            if ($claim->claim_type === 'CANCEL' && $decision === 'approve') {
                if ($status !== 'REQUESTED') {
                    throw ValidationException::withMessages(['decision' => '취소 요청만 승인할 수 있습니다.']);
                }

                $this->refundAndRestock($order, $claim);

                return;
            }

            if ($claim->claim_type === 'EXCHANGE' && $decision === 'approve') {
                if ($status !== 'REQUESTED') {
                    throw ValidationException::withMessages(['decision' => '교환 요청만 승인할 수 있습니다.']);
                }

                foreach ($claim->items as $claimItem) {
                    $target = ProductSku::query()->find($claimItem->exchange_product_sku_id);

                    if (! $target || $target->status === 'STOPPED' || $target->stock_quantity < $claimItem->quantity) {
                        throw ValidationException::withMessages([
                            'decision' => '교환할 옵션의 재고가 부족합니다. 재고를 채운 뒤 승인하거나 요청을 거절해 주세요.',
                        ]);
                    }
                }

                $claim->forceFill([
                    'claim_status' => 'PICKING_UP',
                    'responded_at' => now(),
                    'seller_response' => '교환할 상품 수거를 시작했습니다.',
                ])->save();

                return;
            }

            if ($claim->claim_type === 'RETURN' && $decision === 'approve') {
                if ($status !== 'REQUESTED') {
                    throw ValidationException::withMessages(['decision' => '환불 요청만 수락할 수 있습니다.']);
                }

                $claim->forceFill([
                    'claim_status' => 'PICKING_UP',
                    'responded_at' => now(),
                    'seller_response' => '상품 수거를 시작했습니다. 물건을 확인한 뒤 환불합니다.',
                ])->save();

                return;
            }

            if ($claim->claim_type === 'RETURN' && $decision === 'receive') {
                if ($status !== 'PICKING_UP') {
                    throw ValidationException::withMessages(['decision' => '수거 중인 환불만 상품 확인을 할 수 있습니다.']);
                }

                $this->refundReturnedItems($order, $claim);

                return;
            }

            if ($claim->claim_type === 'EXCHANGE' && $decision === 'receive') {
                if ($status !== 'PICKING_UP') {
                    throw ValidationException::withMessages(['decision' => '수거 중인 교환만 상품 확인을 할 수 있습니다.']);
                }

                $claim->forceFill([
                    'claim_status' => 'APPROVED',
                    'seller_response' => '상품을 확인했습니다. 교환 상품을 보내 주세요.',
                ])->save();

                return;
            }

            if ($claim->claim_type === 'EXCHANGE' && $decision === 'ship') {
                if ($status !== 'APPROVED') {
                    throw ValidationException::withMessages(['decision' => '상품을 확인한 교환만 다시 보낼 수 있습니다.']);
                }

                $trackingNumber = trim((string) $trackingNumber);

                if ($trackingNumber === '' || mb_strlen($trackingNumber) > 50) {
                    throw ValidationException::withMessages(['tracking_number' => '교환 상품의 송장번호를 입력해 주세요.']);
                }

                $shipment = Shipment::query()->create([
                    'order_id' => $order->id,
                    'store_id' => $this->orderStore($order)->id,
                    'order_claim_id' => $claim->id,
                    'carrier_id' => $order->shipments()->where('shipment_type', 'OUTBOUND')->value('carrier_id'),
                    'shipment_type' => 'EXCHANGE',
                    'tracking_number' => $trackingNumber,
                    'shipment_status' => 'SHIPPING',
                    'dispatched_at' => now(),
                ]);

                foreach ($claim->items as $claimItem) {
                    $shipment->items()->create([
                        'order_item_id' => $claimItem->order_item_id,
                        'quantity' => $claimItem->quantity,
                    ]);
                }

                $claim->forceFill([
                    'claim_status' => 'COMPLETED',
                    'completed_at' => now(),
                    'seller_response' => '교환 상품을 보냈습니다.',
                ])->save();

                return;
            }

            if ($claim->claim_type === 'EXCHANGE' && $decision === 'complete') {
                if ($status !== 'APPROVED') {
                    throw ValidationException::withMessages(['decision' => '승인한 교환만 완료할 수 있습니다.']);
                }

                $claim->forceFill([
                    'claim_status' => 'COMPLETED',
                    'completed_at' => now(),
                    'seller_response' => '교환 처리 완료',
                ])->save();

                return;
            }

            throw ValidationException::withMessages(['decision' => '처리할 수 없는 요청입니다.']);
        });
    }

    public function buyerOrders(Buyer $buyer): array
    {
        $orders = Order::query()
            ->with(['payments.refunds', 'items', 'claims', 'shipments.carrier'])
            ->where('buyer_id', $buyer->id)
            ->whereNull('buyer_hidden_at')
            ->orderByDesc('ordered_at')
            ->get();

        $skus = ProductSku::query()
            ->with(['product.images', 'product.skus'])
            ->whereIn('id', $orders->flatMap->items->pluck('product_sku_id'))
            ->get()
            ->keyBy('id');

        $reviews = Review::query()
            ->whereIn('order_item_id', $orders->flatMap->items->pluck('id'))
            ->get()
            ->keyBy('order_item_id');

        return $orders->map(function (Order $order) use ($skus, $reviews) {
            $open = $this->claimInProgress($order);
            $refunded = $this->isRefunded($order);
            $code = $order->order_status;
            $statusName = $this->claimHeadline($order) ?? StatusLabel::name('order', $code);
            $payment = $order->payments->sortByDesc('id')->first();
            $refundAmount = $order->payments->sum(fn (Payment $payment) => $payment->refunds->sum(fn (Refund $refund) => (float) $refund->refund_amount));
            $shipment = $order->shipments->firstWhere('shipment_type', 'OUTBOUND');
            $trackingNumber = $shipment?->tracking_number;
            $template = $shipment?->carrier?->tracking_url_template;
            $trackingUrl = ($template && $trackingNumber)
                ? str_replace(['{tracking_number}', '{trackingNumber}'], $trackingNumber, $template)
                : null;

            return [
                'id' => $order->id,
                'orderNumber' => $order->order_number,
                'orderedAt' => $order->ordered_at?->format('Y-m-d H:i'),
                'statusName' => $statusName,
                'claimNote' => $this->claimNote($order),
                'paymentStatus' => StatusLabel::name('payment', $payment?->payment_status),
                'refundAmount' => ProductView::money($refundAmount),
                'finalPaymentAmount' => ProductView::money($order->final_payment_amount),
                'canCancel' => in_array($code, ['PAID', 'ACCEPTED', 'PREPARING'], true) && ! $open && ! $refunded && ! $this->claimLimitReached($order, 'CANCEL'),
                'canExchange' => ! in_array($code, ['CANCELED', 'PENDING_PAYMENT'], true) && ! $open && ! $refunded && ! $this->claimLimitReached($order, 'EXCHANGE'),
                'canReturn' => in_array($code, ['DELIVERED', 'CONFIRMED'], true) && ! $open && ! $refunded && ! $this->claimLimitReached($order, 'RETURN'),
                'canDelete' => in_array($code, ['CANCELED', 'DELIVERED', 'CONFIRMED'], true),
                'tracking' => [
                    'shipped' => in_array($code, ['SHIPPING', 'DELIVERED'], true),
                    'carrier' => $shipment?->carrier?->carrier_name,
                    'number' => $trackingNumber,
                    'url' => $trackingUrl,
                    'delay' => $shipment?->delay_reason,
                ],
                'items' => $order->items->map(function (OrderItem $item) use ($skus, $reviews, $order) {
                    $sku = $skus->get($item->product_sku_id);
                    $review = $reviews->get($item->id);
                    $options = $sku?->product?->skus ?? collect();
                    $image = $sku?->product?->images?->firstWhere('is_main', true) ?? $sku?->product?->images?->first();

                    return [
                        'id' => $item->id,
                        'productId' => $sku?->product_id,
                        'name' => $item->product_name,
                        'image' => $image?->image_url,
                        'option' => $item->option_name,
                        'quantity' => $item->quantity,
                        'unitPrice' => ProductView::money($item->unit_price),
                        'amount' => ProductView::money($item->item_amount),
                        'canReview' => ! $review && $sku !== null && $this->reviewBlocker($order, $item) === null,
                        'review' => $review ? [
                            'id' => $review->id,
                            'rating' => $review->rating,
                            'content' => $review->content,
                            'photos' => $review->photos ?? [],
                            'sellerReply' => $review->seller_reply,
                        ] : null,
                        'exchangeOptions' => $options->map(fn (ProductSku $option) => [
                            'id' => $option->id,
                            'name' => $option->option_name,
                            'stock' => $option->stock_quantity,
                            'soldOut' => $option->status === 'SOLD_OUT' || $option->stock_quantity < 1,
                            'stopped' => $option->status === 'STOPPED',
                        ])->values(),
                    ];
                })->values(),
            ];
        })->values()->all();
    }

    private function claimHeadline(Order $order): ?string
    {
        if (! $order->relationLoaded('claims')) {
            return null;
        }

        $claims = $order->claims;

        if ($order->order_status !== 'CANCELED' && $claims->contains(fn (OrderClaim $claim) => $claim->claim_type === 'CANCEL' && $claim->claim_status === 'REQUESTED')) {
            return '취소요청';
        }

        if ($claims->contains(fn (OrderClaim $claim) => $claim->claim_type === 'RETURN' && $claim->claim_status === 'PICKING_UP')) {
            return '수거중';
        }

        if ($claims->contains(fn (OrderClaim $claim) => $claim->claim_type === 'RETURN' && in_array($claim->claim_status, ['REQUESTED', 'APPROVED'], true))) {
            return '환불요청';
        }

        if ($claims->contains(fn (OrderClaim $claim) => $claim->claim_type === 'RETURN' && $claim->claim_status === 'COMPLETED')) {
            return '환불완료';
        }

        if ($order->order_status !== 'CANCELED' && $claims->contains(fn (OrderClaim $claim) => $claim->claim_type === 'EXCHANGE' && $claim->claim_status === 'PICKING_UP')) {
            return '수거중';
        }

        if ($order->order_status !== 'CANCELED' && $claims->contains(fn (OrderClaim $claim) => $claim->claim_type === 'EXCHANGE' && $claim->claim_status === 'APPROVED')) {
            return '교환상품 준비';
        }

        if ($order->order_status !== 'CANCELED' && $claims->contains(fn (OrderClaim $claim) => $claim->claim_type === 'EXCHANGE' && $claim->claim_status === 'REQUESTED')) {
            return '교환요청';
        }

        return null;
    }

    private function claimNote(Order $order): ?string
    {
        $latest = $order->claims->sortByDesc('id')->first();

        if (! $latest) {
            return null;
        }

        $name = match ($latest->claim_type) {
            'CANCEL' => '취소',
            'RETURN' => '환불',
            default => '교환',
        };

        if ($latest->claim_status === 'REJECTED') {
            $reason = trim((string) $latest->reject_reason);

            $note = $reason !== '' ? $name.' 요청이 거절되었습니다. 사유: '.$reason : $name.' 요청이 거절되었습니다.';

            if ($this->claimLimitReached($order, $latest->claim_type)) {
                $note .= ' '.$name.' 요청이 '.self::MAX_REJECTED_CLAIMS.'회 거절되어 더 이상 접수할 수 없습니다. 판매자에게 직접 문의해 주세요.';
            }

            return $note;
        }

        if ($latest->claim_status === 'REQUESTED') {
            return '판매자 확인을 기다리고 있습니다.';
        }

        if ($latest->claim_status === 'PICKING_UP') {
            return '판매자가 상품을 수거하고 있습니다. 물건을 확인한 뒤에 환불하거나 교환 상품을 보냅니다.';
        }

        if ($latest->claim_status === 'COMPLETED' && in_array($latest->claim_type, ['CANCEL', 'RETURN'], true)) {
            return '환불이 완료되었습니다.';
        }

        if ($latest->claim_type === 'EXCHANGE' && $latest->claim_status === 'APPROVED') {
            return '판매자가 상품을 확인했습니다. 교환 상품을 준비하고 있습니다.';
        }

        if ($latest->claim_type === 'EXCHANGE' && $latest->claim_status === 'COMPLETED') {
            return '교환 처리가 완료되었습니다.';
        }

        return null;
    }

    public function sellerRows(Store $store, ?string $keyword, ?string $status): array
    {
        $keyword = trim((string) $keyword);

        return Order::query()
            ->with(['payments.refunds', 'items', 'claims'])
            ->where('order_status', '!=', 'PENDING_PAYMENT')
            ->whereHas('items', fn ($query) => $query->where('store_id', $store->id))
            ->when($keyword !== '', function ($query) use ($store, $keyword) {
                $term = '%'.addcslashes($keyword, '%_\\').'%';
                $query->where(function ($inner) use ($store, $term) {
                    $inner->where('order_number', 'ilike', $term)
                        ->orWhereHas('items', fn ($items) => $items
                            ->where('store_id', $store->id)
                            ->where('product_name', 'ilike', $term));
                });
            })
            ->when($status === 'PAID', fn ($query) => $query->where('order_status', 'PAID'))
            ->when($status === 'CLAIM', fn ($query) => $query->whereHas(
                'claims',
                fn ($claims) => $claims->whereIn('claim_status', ['REQUESTED', 'APPROVED', 'PICKING_UP'])->whereIn('claim_type', ['CANCEL', 'RETURN', 'EXCHANGE']),
            ))
            ->orderByDesc('ordered_at')
            ->get()
            ->map(fn (Order $order) => $this->sellerSummary($order))
            ->values()
            ->all();
    }

    public function sellerDetail(Store $store, Order $order): array
    {
        abort_if($order->order_status === 'PENDING_PAYMENT', 404);
        $this->assertStoreOrder($store, $order);
        $order->load([
            'payments.refunds',
            'items',
            'shipments.carrier',
            'claims.items.orderItem',
            'claims.items.exchangeSku.product',
        ]);

        $summary = $this->sellerSummary($order);
        $code = $order->order_status;
        $openClaim = $this->claimInProgress($order);
        $shipment = $order->shipments->firstWhere('shipment_type', 'OUTBOUND');

        return $summary + [
            'phone' => $order->recipient_phone,
            'postalCode' => $order->shipping_postal_code,
            'address' => trim($order->shipping_address_line1.' '.($order->shipping_address_line2 ?? '')),
            'deliveryRequest' => $order->delivery_request,
            'shippingFee' => ProductView::money($order->shipping_fee),
            'productAmount' => ProductView::money($order->total_product_amount),
            'carrierId' => $shipment?->carrier_id,
            'trackingNumber' => $shipment?->tracking_number,
            'shipmentStatus' => $shipment ? StatusLabel::name('shipment', $shipment->shipment_status) : null,
            'actions' => [
                'approve' => $code === 'PAID' && ! $openClaim,
                'prepare' => $code === 'ACCEPTED' && ! $openClaim,
                'ready' => $code === 'PREPARING' && ! $shipment && ! $openClaim,
                'ship' => $code === 'PREPARING' && $shipment?->shipment_status === 'PREPARING' && ! $openClaim,
                'deliver' => $code === 'SHIPPING' && ! $openClaim,
                'delay' => $shipment && ! in_array($code, ['DELIVERED', 'CONFIRMED', 'CANCELED'], true),
            ],
            'claims' => $order->claims->map(fn (OrderClaim $claim) => $this->presentClaim($claim))->values(),
        ];
    }

    public function carriers(): array
    {
        foreach ([
            ['CJ', 'CJ대한통운'],
            ['HANJIN', '한진택배'],
            ['LOTTE', '롯데택배'],
            ['EPOST', '우체국택배'],
            ['LOGEN', '로젠택배'],
        ] as [$code, $name]) {
            Carrier::query()->firstOrCreate(
                ['carrier_code' => $code],
                ['carrier_name' => $name, 'is_active' => true],
            );
        }

        return Carrier::query()
            ->where('is_active', true)
            ->orderBy('carrier_name')
            ->get()
            ->map(fn (Carrier $carrier) => [
                'id' => $carrier->id,
                'name' => $carrier->carrier_name,
            ])
            ->all();
    }

    public function addressFromBuyer(Buyer $buyer, int $addressId): array
    {
        $address = BuyerAddress::query()
            ->where('buyer_id', $buyer->id)
            ->find($addressId);

        if (! $address) {
            throw ValidationException::withMessages(['address_id' => '배송지를 찾을 수 없습니다.']);
        }

        return [
            'recipient_name' => $address->recipient_name,
            'recipient_phone' => $address->recipient_phone,
            'postal_code' => $address->postal_code,
            'address_line1' => $address->address_line1,
            'address_line2' => $address->address_line2,
        ];
    }

    private function sellerSummary(Order $order): array
    {
        $payment = $order->payments->sortByDesc('id')->first();

        return [
            'id' => $order->id,
            'orderNumber' => $order->order_number,
            'orderedAt' => $order->ordered_at?->format('Y-m-d H:i'),
            'statusName' => $this->claimHeadline($order) ?? StatusLabel::name('order', $order->order_status),
            'statusCode' => $order->order_status,
            'recipient' => $order->recipient_name,
            'amount' => ProductView::money($order->final_payment_amount),
            'payment' => [
                'method' => $payment?->payment_method === 'toss' ? '토스페이먼츠' : '테스트 결제',
                'status' => StatusLabel::name('payment', $payment?->payment_status),
                'paid' => $payment?->payment_status === 'PAID',
                'paidAt' => $payment?->paid_at?->format('Y-m-d H:i'),
                'amount' => ProductView::money($payment?->payment_amount),
                'refund' => $payment?->relationLoaded('refunds')
                    ? ProductView::money($payment->refunds->sum(fn (Refund $refund) => (float) $refund->refund_amount))
                    : 0,
            ],
            'items' => $order->items->map(fn (OrderItem $item) => [
                'id' => $item->id,
                'name' => $item->product_name,
                'option' => $item->option_name,
                'quantity' => $item->quantity,
                'unitPrice' => ProductView::money($item->unit_price),
                'amount' => ProductView::money($item->item_amount),
            ])->values(),
        ];
    }

    private function presentClaim(OrderClaim $claim): array
    {
        $item = $claim->items->first();
        $exchange = $item?->exchangeSku;
        $orderItem = $item?->orderItem;
        $difference = null;
        $stock = null;

        if ($exchange && $orderItem) {
            $exchangeUnit = $exchange->product
                ? ProductView::skuSale($exchange->product, $exchange)
                : ProductView::money($exchange->sale_price);
            $difference = ($exchangeUnit - ProductView::money($orderItem->unit_price)) * $item->quantity;
            $stock = $exchange->stock_quantity;
        }

        $code = $claim->claim_status;

        return [
            'id' => $claim->id,
            'number' => $claim->claim_number,
            'type' => $claim->claim_type,
            'typeName' => match ($claim->claim_type) {
                'CANCEL' => '취소',
                'RETURN' => '환불',
                default => '교환',
            },
            'status' => StatusLabel::name('claim', $code),
            'statusCode' => $code,
            'reason' => $claim->reason_detail,
            'reasonName' => $this->reasonLabel($claim->claim_type === 'CANCEL' ? 'cancel' : ($claim->claim_type === 'RETURN' ? 'return' : 'exchange'), (string) $claim->reason_code),
            'pickup' => trim((string) $claim->pickup_address_line1.' '.(string) $claim->pickup_address_line2),
            'fee' => ProductView::money($claim->shipping_fee_amount),
            'rejectReason' => $claim->reject_reason,
            'quantity' => $item?->quantity,
            'productName' => $orderItem?->product_name,
            'optionName' => $orderItem?->option_name,
            'exchangeOption' => $exchange?->option_name,
            'exchangeStock' => $stock,
            'exchangeSoldOut' => $exchange?->status === 'SOLD_OUT',
            'additionalAmount' => $difference,
            'canApprove' => $code === 'REQUESTED',
            'canReject' => $code === 'REQUESTED',
            'canReceive' => $code === 'PICKING_UP' && in_array($claim->claim_type, ['RETURN', 'EXCHANGE'], true),
            'canShip' => $claim->claim_type === 'EXCHANGE' && $code === 'APPROVED',
            'canComplete' => false,
        ];
    }

    private function refundAndRestock(Order $order, OrderClaim $claim, string $itemStatus = 'CANCELED', ?string $orderStatus = 'CANCELED', string $sellerResponse = '취소 승인, 결제 취소, 재고 복원'): void
    {
        $payment = $order->payments()->lockForUpdate()->latest('id')->first();

        if (! $payment || $payment->payment_status !== 'PAID') {
            throw ValidationException::withMessages(['payment' => '결제 완료된 주문만 취소할 수 있습니다.']);
        }

        $amount = ProductView::money($payment->payment_amount);
        // 0원으로 주문한 건은 돌려줄 결제가 없으므로 결제사(토스)에 취소를 요청하지 않는다.
        $result = $amount <= 0
            ? new PaymentResult(true, 'free-refund-'.$order->order_number)
            : $this->gateway->refund([
                'transactionId' => (string) $payment->transaction_id,
                'orderNumber' => $order->order_number,
                'amount' => $amount,
                'reason' => $claim->reason_detail ?: '판매자 취소 승인',
            ]);

        if (! $result->successful) {
            throw ValidationException::withMessages([
                'payment' => $result->message ?: '결제 취소에 실패했습니다.',
            ]);
        }

        $payment->forceFill([
            'payment_status' => 'CANCELED',
            'canceled_at' => now(),
        ])->save();

        Refund::query()->create([
            'payment_id' => $payment->id,
            'order_claim_id' => $claim->id,
            'refund_amount' => $amount,
            'refund_status' => 'COMPLETED',
            'reason' => $claim->reason_detail,
            'refunded_at' => now(),
            'pg_refund_transaction_id' => $result->transactionId,
        ]);

        foreach ($order->items as $item) {
            $sku = ProductSku::query()->whereKey($item->product_sku_id)->lockForUpdate()->first();

            if ($sku) {
                $this->restoreStock($sku, $item->quantity);
            }
        }

        if ($orderStatus !== null) {
            $order->forceFill([
                'order_status' => $orderStatus,
                'canceled_at' => now(),
            ])->save();
        }

        $order->items()->update(['item_status' => $itemStatus]);

        $claim->forceFill([
            'claim_status' => 'COMPLETED',
            'responded_at' => now(),
            'completed_at' => now(),
            'seller_response' => $sellerResponse,
        ])->save();
    }

    // ---- 관리자 개입 ----

    /** 관리자가 발송 전 주문을 강제로 취소하고 전액 환불한다. */
    public function adminCancel(Order $order, string $reason, ?int $adminId): void
    {
        DB::transaction(function () use ($order, $reason, $adminId) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $locked->load('items');

            if (! in_array($locked->order_status, ['PAID', 'ACCEPTED', 'PREPARING'], true)) {
                throw ValidationException::withMessages(['order' => '발송 전 주문만 강제 취소할 수 있습니다. 발송 이후에는 환불 기능을 써 주세요.']);
            }

            $open = $locked->claims()->whereNotIn('claim_status', ['REJECTED', 'COMPLETED'])->get();
            if ($open->contains(fn (OrderClaim $c) => $c->claim_type !== 'CANCEL')) {
                throw ValidationException::withMessages(['order' => '진행 중인 반품·교환 요청을 먼저 처리해 주세요.']);
            }

            $claim = $open->first() ?? OrderClaim::query()->create([
                'claim_number' => $this->number('M'),
                'order_id' => $locked->id,
                'claim_type' => 'CANCEL',
                'claim_status' => 'REQUESTED',
                'reason_code' => 'OTHER',
                'reason_detail' => $reason,
                'requested_at' => now(),
            ]);
            $claim->forceFill(['handled_by_admin_id' => $adminId])->save();

            $this->refundAndRestock($locked, $claim, 'CANCELED', 'CANCELED', '관리자 강제 취소: '.$reason);
        });
    }

    /** 관리자가 결제 금액 일부 또는 전부를 환불한다. 실패하면 실패 기록을 남기고 오류를 던진다. */
    public function adminRefund(Order $order, float $amount, string $reason, bool $restock, ?int $adminId): void
    {
        $failure = null;

        DB::transaction(function () use ($order, $amount, $reason, $restock, &$failure) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $locked->load('items');
            $payment = $locked->payments()->lockForUpdate()->whereIn('payment_status', ['PAID'])->latest('id')->first();

            if (! $payment) {
                throw ValidationException::withMessages(['payment' => '환불할 수 있는 결제가 없습니다. (이미 전액 환불되었거나 결제되지 않은 주문입니다.)']);
            }

            $paid = ProductView::money($payment->payment_amount);
            $done = (float) Refund::query()->where('payment_id', $payment->id)->where('refund_status', 'COMPLETED')->sum('refund_amount');
            $remaining = $paid - $done;

            if ($amount <= 0 || $amount > $remaining + 0.001) {
                throw ValidationException::withMessages(['amount' => '환불 금액은 1원 이상, 남은 환불 가능 금액('.number_format($remaining).'원) 이하여야 합니다.']);
            }

            $result = $this->gateway->refund([
                'transactionId' => (string) $payment->transaction_id,
                'orderNumber' => $locked->order_number,
                'amount' => $amount,
                'reason' => $reason,
            ]);

            if (! $result->successful) {
                Refund::query()->create([
                    'payment_id' => $payment->id, 'refund_amount' => $amount, 'refund_status' => 'FAILED', 'reason' => $reason,
                    'failure_message' => mb_substr($result->message ?: '결제사 환불 실패', 0, 250),
                ]);
                $failure = $result->message ?: '결제사에서 환불을 거절했습니다.';

                return;
            }

            Refund::query()->create([
                'payment_id' => $payment->id, 'refund_amount' => $amount, 'refund_status' => 'COMPLETED', 'reason' => $reason,
                'refunded_at' => now(), 'pg_refund_transaction_id' => $result->transactionId,
            ]);

            if ($amount >= $remaining - 0.001) {
                $payment->forceFill(['payment_status' => 'CANCELED', 'canceled_at' => now()])->save();
                $shipped = in_array($locked->order_status, ['SHIPPING', 'DELIVERED', 'CONFIRMED'], true);
                $locked->forceFill(['order_status' => 'CANCELED', 'canceled_at' => now()])->save();
                $locked->items()->update(['item_status' => $shipped ? 'RETURNED' : 'CANCELED']);

                if ($restock) {
                    foreach ($locked->items as $item) {
                        $sku = ProductSku::query()->whereKey($item->product_sku_id)->lockForUpdate()->first();
                        if ($sku) {
                            $this->restoreStock($sku, $item->quantity);
                        }
                    }
                }
            }
        });

        if ($failure !== null) {
            throw ValidationException::withMessages(['payment' => '환불에 실패했습니다: '.$failure.' (환불 실패 목록에 기록했습니다.)']);
        }
    }

    /** 판매자를 대신해 클레임을 처리한다. (분쟁 중재) */
    public function adminDecideClaim(Order $order, OrderClaim $claim, string $decision, ?string $rejectReason, ?string $trackingNumber, ?int $adminId): void
    {
        $order->loadMissing('items');
        $this->decideClaim($this->orderStore($order), $order, $claim, $decision, $rejectReason, $trackingNumber);
        OrderClaim::query()->whereKey($claim->id)->update(['handled_by_admin_id' => $adminId]);
    }

    /** 판매자를 대신해 주문 상태를 한 단계 진행시킨다. */
    public function adminProgress(Order $order, string $action, ?int $carrierId, ?string $trackingNumber): void
    {
        $order->loadMissing('items');
        $this->progress($this->orderStore($order), $order, $action, $carrierId, $trackingNumber);
    }

    private function takeStock(ProductSku $sku, int $quantity): void
    {
        $sku->stock_quantity -= $quantity;

        if ($sku->stock_quantity <= 0) {
            $sku->stock_quantity = 0;
            $sku->status = 'SOLD_OUT';
        }

        $before = (int) $sku->getOriginal('stock_quantity');
        $sku->save();
        StockLedger::write($sku, $before, '주문 결제');
    }

    private function restoreStock(ProductSku $sku, int $quantity): void
    {
        $sku->stock_quantity += $quantity;

        if ($sku->stock_quantity > 0 && $sku->status === 'SOLD_OUT') {
            $sku->status = 'ON_SALE';
        }

        $before = (int) $sku->getOriginal('stock_quantity');
        $sku->save();
        StockLedger::write($sku, $before, '취소·환불 재고 복원');
    }

    private function outboundShipment(Order $order, Store $store): Shipment
    {
        $shipment = $order->shipments()->where('shipment_type', 'OUTBOUND')->first();

        if ($shipment) {
            return $shipment;
        }

        $shipment = Shipment::query()->create([
            'order_id' => $order->id,
            'store_id' => $store->id,
            'shipment_type' => 'OUTBOUND',
            'shipment_status' => 'PREPARING',
        ]);

        foreach ($order->items as $item) {
            $shipment->items()->create([
                'order_item_id' => $item->id,
                'quantity' => $item->quantity,
            ]);
        }

        return $shipment;
    }

    private function policyFor(Store $store): Policy
    {
        $policy = $store->policies()->orderByDesc('version_no')->first();

        if ($policy) {
            return $policy;
        }

        return $store->policies()->create([
            'version_no' => 1,
            'default_shipping_fee' => 0,
            'effective_from' => now(),
        ]);
    }

    private function shippingFee(Policy $policy, int $productAmount): int
    {
        $fee = ProductView::money($policy->default_shipping_fee);
        $threshold = $policy->free_shipping_threshold !== null
            ? ProductView::money($policy->free_shipping_threshold)
            : null;

        if ($threshold !== null && $productAmount >= $threshold) {
            return 0;
        }

        return $fee;
    }

    private function claimInProgress(Order $order): bool
    {
        return $order->claims->contains(fn ($claim) => ! in_array($claim->claim_status, ['REJECTED', 'COMPLETED'], true));
    }

    private function orderStore(Order $order): Store
    {
        $storeId = $order->items->first()?->store_id;
        $store = $storeId ? Store::query()->find($storeId) : null;

        if (! $store) {
            throw ValidationException::withMessages(['order' => '판매자 상점을 찾을 수 없습니다.']);
        }

        return $store;
    }

    private function assertReasonCode(string $group, string $code): string
    {
        $codes = array_column($this->claimReasons()[$group] ?? [], 'code');

        if (! in_array($code, $codes, true)) {
            throw ValidationException::withMessages(['reason_code' => '사유를 선택해 주세요.']);
        }

        return $code;
    }

    private function reasonLabel(string $group, string $code): string
    {
        foreach ($this->claimReasons()[$group] ?? [] as $reason) {
            if ($reason['code'] === $code) {
                return $reason['label'];
            }
        }

        return $code === 'BUYER' ? '구매자 요청' : $code;
    }

    private function reasonText(string $group, string $code, string $detail): string
    {
        $detail = trim($detail);

        if ($code === 'OTHER' || $detail !== '') {
            if (mb_strlen($detail) < 5) {
                throw ValidationException::withMessages(['reason_detail' => '자세한 사유는 5자 이상 입력해 주세요.']);
            }

            return $detail;
        }

        return $this->reasonLabel($group, $code);
    }

    private function claimShippingFee(Policy $policy, string $type, string $reasonCode): int
    {
        if (in_array($reasonCode, ['DEFECT', 'WRONG', 'DAMAGED'], true)) {
            return 0;
        }

        $fee = $type === 'RETURN' ? $policy->return_shipping_fee : $policy->exchange_shipping_fee;

        return ProductView::money($fee);
    }

    private function pickupAddress(Order $order, ?array $pickup): array
    {
        $postal = trim((string) ($pickup['postal_code'] ?? $order->shipping_postal_code));
        $line1 = trim((string) ($pickup['address_line1'] ?? $order->shipping_address_line1));
        $line2 = trim((string) ($pickup['address_line2'] ?? $order->shipping_address_line2));

        if ($postal === '' || $line1 === '') {
            throw ValidationException::withMessages(['pickup' => '상품을 수거할 주소를 입력해 주세요.']);
        }

        return [
            'postal_code' => $postal,
            'address_line1' => $line1,
            'address_line2' => $line2 !== '' ? $line2 : null,
        ];
    }

    /**
     * @param  array<int, array{order_item_id?:int, quantity?:int}>  $lines
     * @return array<int, int>
     */
    private function claimLines(Order $order, array $lines): array
    {
        if ($lines === []) {
            return $order->items->mapWithKeys(fn (OrderItem $item) => [$item->id => $item->quantity])->all();
        }

        $selected = [];

        foreach ($lines as $line) {
            $item = $order->items->firstWhere('id', (int) ($line['order_item_id'] ?? 0));
            $quantity = (int) ($line['quantity'] ?? 0);

            if (! $item || $quantity < 1 || $quantity > $item->quantity) {
                throw ValidationException::withMessages(['items' => '환불할 상품과 수량을 다시 확인해 주세요.']);
            }

            $selected[$item->id] = $quantity;
        }

        if ($selected === []) {
            throw ValidationException::withMessages(['items' => '환불할 상품을 선택해 주세요.']);
        }

        return $selected;
    }

    private function refundReturnedItems(Order $order, OrderClaim $claim): void
    {
        $claim->load('items.orderItem');
        $payment = $order->payments()->lockForUpdate()->latest('id')->first();

        if (! $payment || ! in_array($payment->payment_status, ['PAID', 'CANCELED'], true)) {
            throw ValidationException::withMessages(['payment' => '결제 완료된 주문만 환불할 수 있습니다.']);
        }

        $itemAmount = 0;
        $coversAll = true;

        foreach ($order->items as $item) {
            $claimItem = $claim->items->firstWhere('order_item_id', $item->id);
            $quantity = (int) ($claimItem?->quantity ?? 0);

            if ($quantity < $item->quantity) {
                $coversAll = false;
            }

            $itemAmount += ProductView::money($item->unit_price) * $quantity;
        }

        $fee = ProductView::money($claim->shipping_fee_amount);
        $shippingBack = $coversAll ? ProductView::money($order->shipping_fee) : 0;
        $amount = max(0, $itemAmount + $shippingBack - $fee);
        $already = ProductView::money($payment->refunds()->sum('refund_amount'));
        $refundable = max(0, ProductView::money($payment->payment_amount) - $already);
        $amount = min($amount, $refundable);

        $result = null;

        if ($amount > 0) {
            $result = $this->gateway->refund([
                'transactionId' => (string) $payment->transaction_id,
                'orderNumber' => $order->order_number,
                'amount' => $amount,
                'reason' => $claim->reason_detail ?: '반품 환불',
            ]);

            if (! $result->successful) {
                throw ValidationException::withMessages([
                    'payment' => $result->message ?: '환불에 실패했습니다. 상품 확인은 취소되지 않았으니 다시 시도해 주세요.',
                ]);
            }

            Refund::query()->create([
                'payment_id' => $payment->id,
                'order_claim_id' => $claim->id,
                'refund_amount' => $amount,
                'refund_status' => 'COMPLETED',
                'reason' => $claim->reason_detail,
                'refunded_at' => now(),
                'pg_refund_transaction_id' => $result->transactionId,
            ]);
        }

        if ($amount >= $refundable && $refundable > 0) {
            $payment->forceFill([
                'payment_status' => 'CANCELED',
                'canceled_at' => now(),
            ])->save();
        }

        foreach ($claim->items as $claimItem) {
            $sku = ProductSku::query()->whereKey($claimItem->orderItem?->product_sku_id)->lockForUpdate()->first();

            if ($sku) {
                $this->restoreStock($sku, (int) $claimItem->quantity);
            }

            if ($claimItem->orderItem && (int) $claimItem->quantity >= (int) $claimItem->orderItem->quantity) {
                $claimItem->orderItem->forceFill(['item_status' => 'RETURNED'])->save();
            }
        }

        $claim->forceFill([
            'claim_status' => 'COMPLETED',
            'completed_at' => now(),
            'seller_response' => $amount > 0
                ? '상품을 확인하고 '.number_format($amount).'원을 환불했습니다.'
                : '상품을 확인했습니다. 반품 배송비를 빼면 환불할 금액이 없습니다.',
        ])->save();
    }

    private function assertReason(string $reason, string $label): string
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages([
                'reason_detail' => $label.' 사유는 5자 이상 입력해 주세요.',
            ]);
        }

        return $reason;
    }

    private function lockBuyerOrder(Buyer $buyer, Order $order): Order
    {
        $locked = Order::query()->where('buyer_id', $buyer->id)->whereKey($order->id)->lockForUpdate()->first();

        if (! $locked) {
            throw ValidationException::withMessages(['order' => '주문을 찾을 수 없습니다.']);
        }

        $locked->load('items', 'claims', 'payments');

        return $locked;
    }

    private function lockStoreOrder(Store $store, Order $order): Order
    {
        $locked = Order::query()->whereKey($order->id)->lockForUpdate()->first();

        if (! $locked) {
            throw ValidationException::withMessages(['order' => '주문을 찾을 수 없습니다.']);
        }

        $locked->load('items');
        $this->assertStoreOrder($store, $locked);

        return $locked;
    }

    private function assertStoreOrder(Store $store, Order $order): void
    {
        $order->loadMissing('items');
        $ownsAll = $order->items->isNotEmpty()
            && $order->items->every(fn (OrderItem $item) => (int) $item->store_id === (int) $store->id);

        if (! $ownsAll) {
            abort(404);
        }
    }

    /**
     * 이 주문상품에 후기를 쓸 수 없는 이유. 쓸 수 있으면 null.
     * 상품을 받았고(배송완료·구매확정) 취소·환불되지 않은 주문만 작성할 수 있다.
     */
    public function reviewBlocker(Order $order, OrderItem $item): ?string
    {
        if ($this->isRefunded($order)) {
            return '취소·환불된 주문의 상품에는 후기를 작성할 수 없습니다.';
        }

        if (! in_array($order->order_status, ['DELIVERED', 'CONFIRMED'], true)
            || ! in_array($item->item_status, ['DELIVERED', 'CONFIRMED'], true)) {
            return '상품을 받은 뒤에 후기를 작성할 수 있습니다.';
        }

        return null;
    }

    private function isRefunded(Order $order): bool
    {
        $order->loadMissing('items', 'claims', 'payments');

        return $order->order_status === 'CANCELED'
            || $order->payments->contains(fn ($payment) => $payment->payment_status === 'CANCELED')
            || $order->claims->contains(fn ($claim) => $claim->claim_status === 'COMPLETED' && in_array($claim->claim_type, ['CANCEL', 'RETURN'], true))
            || $order->items->contains(fn ($item) => in_array($item->item_status, ['RETURNED', 'CANCELED'], true));
    }

    private function guardRefunded(Order $order): void
    {
        if ($this->isRefunded($order)) {
            throw ValidationException::withMessages(['order' => '이미 환불이 완료된 주문입니다.']);
        }
    }

    private function claimLimitReached(Order $order, string $type): bool
    {
        $order->loadMissing('claims');

        return $order->claims
            ->filter(fn ($claim) => $claim->claim_type === $type && $claim->claim_status === 'REJECTED')
            ->count() >= self::MAX_REJECTED_CLAIMS;
    }

    private function guardRejectLimit(Order $order, string $type): void
    {
        if ($this->claimLimitReached($order, $type)) {
            $name = match ($type) {
                'CANCEL' => '취소',
                'RETURN' => '환불',
                default => '교환',
            };

            throw ValidationException::withMessages([
                'order' => $name.' 요청이 '.self::MAX_REJECTED_CLAIMS.'회 거절되어 더 이상 접수할 수 없습니다. 판매자에게 직접 문의해 주세요.',
            ]);
        }
    }

    private function guardOpenClaim(Order $order): void
    {
        if ($this->claimInProgress($order)) {
            throw ValidationException::withMessages(['order' => '처리 중인 요청이 있습니다.']);
        }
    }

    private function number(string $prefix): string
    {
        return $prefix.now()->format('ymdHis').str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }
}
