<script setup>
import { computed, reactive, ref } from 'vue';
import axios from 'axios';
import StoreHeader from '../components/StoreHeader.vue';
import PostcodeAddress from '../components/PostcodeAddress.vue';

const props = defineProps({
    shortcuts: { type: Array, default: () => [] },
    buyer: { type: Object, required: true },
    order: { type: Object, required: true },
});

const order = props.order;
const panel = ref('');
const message = ref('');
const submitting = ref(false);
const won = (value) => `${Number(value || 0).toLocaleString('ko-KR')}원`;

const cancel = reactive({ code: 'CHANGE_MIND', detail: '' });
const returning = reactive({
    code: 'CHANGE_MIND',
    detail: '',
    lines: Object.fromEntries(order.items.map((item) => [item.id, { checked: true, quantity: item.quantity }])),
    postal: order.postalCode || '',
    line1: order.addressLine1 || '',
    line2: order.addressLine2 || '',
});
const exchange = reactive({
    itemId: order.items[0]?.id || '',
    skuId: '',
    quantity: 1,
    code: 'CHANGE_MIND',
    detail: '',
    postal: order.postalCode || '',
    line1: order.addressLine1 || '',
    line2: order.addressLine2 || '',
});

const sellerFault = (code) => order.sellerFaultCodes.includes(code);
const returnFee = computed(() => (sellerFault(returning.code) ? 0 : order.returnFee));
const exchangeFee = computed(() => (sellerFault(exchange.code) ? 0 : order.exchangeFee));
const selectedReturn = computed(() => order.items.filter((item) => returning.lines[item.id]?.checked));
const returnItemAmount = computed(() => selectedReturn.value.reduce((sum, item) => sum + item.unitPrice * Number(returning.lines[item.id].quantity || 0), 0));
const returnCoversAll = computed(() => order.items.every((item) => returning.lines[item.id]?.checked && Number(returning.lines[item.id].quantity) >= item.quantity));
const returnRefund = computed(() => Math.max(0, returnItemAmount.value + (returnCoversAll.value ? order.shippingFee : 0) - returnFee.value));
const exchangeItem = computed(() => order.items.find((item) => item.id === Number(exchange.itemId)));

const send = async (url, payload) => {
    message.value = '';
    submitting.value = true;

    try {
        const { data } = await axios.post(url, payload);
        window.location.href = data.redirect;
    } catch (error) {
        const errors = error.response?.data?.errors || {};
        message.value = Object.values(errors)[0]?.[0] || error.response?.data?.message || '요청을 처리하지 못했습니다.';
        submitting.value = false;
    }
};

const submitCancel = () => send(`/orders/${order.id}/cancel`, {
    reason_code: cancel.code,
    reason_detail: cancel.detail,
});

const submitReturn = () => send(`/orders/${order.id}/return`, {
    reason_code: returning.code,
    reason_detail: returning.detail,
    items: selectedReturn.value.map((item) => ({
        order_item_id: item.id,
        quantity: Number(returning.lines[item.id].quantity),
    })),
    postal_code: returning.postal,
    address_line1: returning.line1,
    address_line2: returning.line2,
});

const submitExchange = () => send(`/orders/${order.id}/exchange`, {
    order_item_id: exchange.itemId,
    exchange_product_sku_id: exchange.skuId,
    quantity: Number(exchange.quantity),
    reason_code: exchange.code,
    reason_detail: exchange.detail,
    postal_code: exchange.postal,
    address_line1: exchange.line1,
    address_line2: exchange.line2,
});
</script>

<template>
    <div class="min-h-screen bg-neutral-100 text-ink">
        <StoreHeader :shortcuts="shortcuts" :buyer="buyer" />
        <main class="mx-auto max-w-[760px] px-5 py-8">
            <a href="/mypage" class="text-sm text-neutral-500">주문내역으로</a>
            <div class="mt-3 flex items-end justify-between gap-3">
                <div>
                    <p class="text-sm text-neutral-500">{{ order.orderedAt }}</p>
                    <h1 class="mt-1 text-2xl font-bold">{{ order.statusName }}</h1>
                    <p class="mt-1 text-sm text-neutral-500">{{ order.orderNumber }}</p>
                </div>
                <button v-if="order.canConfirm" type="button" class="h-11 rounded-lg bg-brand px-4 text-sm font-bold text-white disabled:opacity-60" :disabled="submitting" @click="send(`/orders/${order.id}/confirm`)">잘 받았어요</button>
            </div>
            <p v-if="order.claimNote" class="mt-3 text-sm text-neutral-600">{{ order.claimNote }}</p>
            <p v-if="message" class="mt-3 text-sm text-brand">{{ message }}</p>

            <section class="mt-5 rounded-2xl border border-neutral-200 bg-white p-5">
                <h2 class="font-bold">주문 상품</h2>
                <article v-for="item in order.items" :key="item.id" class="mt-4 flex gap-3 border-t border-neutral-100 pt-4 first:mt-3 first:border-0 first:pt-0">
                    <img v-if="item.image" :src="item.image" alt="" class="h-20 w-20 rounded-xl object-cover">
                    <div v-else class="h-20 w-20 rounded-xl bg-neutral-100"></div>
                    <div>
                        <p class="font-medium">{{ item.name }}</p>
                        <p class="mt-1 text-sm text-neutral-500">{{ item.option }} · {{ item.quantity }}개</p>
                        <p class="mt-1 text-sm font-bold">{{ won(item.amount) }}</p>
                    </div>
                </article>
            </section>

            <section class="mt-4 rounded-2xl border border-neutral-200 bg-white p-5 text-sm">
                <h2 class="font-bold">받는 곳</h2>
                <p class="mt-3">{{ order.recipient }} · {{ order.phone }}</p>
                <p class="text-neutral-600">{{ order.address }}</p>
                <p v-if="order.deliveryRequest" class="mt-1 text-neutral-500">{{ order.deliveryRequest }}</p>
                <p v-if="order.tracking?.delay" class="mt-3 text-brand">배송 지연 · {{ order.tracking.delay }}</p>
                <p v-if="order.tracking?.number" class="mt-3">
                    {{ order.tracking.carrier }} {{ order.tracking.number }}
                    <a v-if="order.tracking.url" :href="order.tracking.url" target="_blank" rel="noopener" class="ml-2 font-bold text-brand">배송 조회</a>
                </p>
                <p v-else-if="order.tracking?.carrier" class="mt-3 text-neutral-500">{{ order.tracking.carrier }} · 송장번호 등록 전</p>
            </section>

            <section class="mt-4 rounded-2xl border border-neutral-200 bg-white p-5 text-sm">
                <div class="flex items-center justify-between">
                    <h2 class="font-bold">영수증</h2>
                    <button type="button" class="text-sm font-bold text-brand" onclick="window.print()">인쇄</button>
                </div>
                <p class="mt-3 text-neutral-500">{{ order.receipt.method }}<span v-if="order.receipt.paidAt"> · {{ order.receipt.paidAt }}</span></p>
                <p class="mt-2 flex justify-between"><span>상품</span><span>{{ won(order.receipt.productAmount) }}</span></p>
                <p class="mt-1 flex justify-between"><span>배송비</span><span>{{ won(order.receipt.shippingFee) }}</span></p>
                <p class="mt-1 flex justify-between font-bold"><span>결제</span><span>{{ won(order.receipt.paid) }}</span></p>
                <p v-if="order.receipt.refund" class="mt-1 flex justify-between text-brand"><span>환불</span><span>{{ won(order.receipt.refund) }}</span></p>
                <p class="mt-2 text-neutral-400">주문번호 {{ order.receipt.number }}</p>
            </section>

            <section v-if="order.claims.length" class="mt-4 rounded-2xl border border-neutral-200 bg-white p-5 text-sm">
                <h2 class="font-bold">취소·환불·교환</h2>
                <article v-for="claim in order.claims" :key="claim.id" class="mt-4 border-t border-neutral-100 pt-4">
                    <p class="font-medium">{{ claim.typeName }} · {{ claim.status }}</p>
                    <p class="mt-1 text-neutral-600">{{ claim.reasonName }}<span v-if="claim.reason"> · {{ claim.reason }}</span></p>
                    <p v-if="claim.pickup" class="mt-1 text-neutral-500">수거 {{ claim.pickup }}</p>
                    <p v-if="claim.fee" class="mt-1 text-neutral-500">배송비 {{ won(claim.fee) }}</p>
                    <p v-if="claim.rejectReason" class="mt-1">거절 사유 {{ claim.rejectReason }}</p>
                </article>
            </section>

            <section v-if="order.canCancel || order.canReturn || order.canExchange" class="mt-4 rounded-2xl border border-neutral-200 bg-white p-5">
                <div class="flex flex-wrap gap-2">
                    <button v-if="order.canCancel" type="button" class="h-10 rounded-lg border px-3 text-sm" :class="panel === 'cancel' ? 'border-brand font-bold text-brand' : 'border-neutral-300'" @click="panel = panel === 'cancel' ? '' : 'cancel'">취소 요청</button>
                    <button v-if="order.canReturn" type="button" class="h-10 rounded-lg border px-3 text-sm" :class="panel === 'return' ? 'border-brand font-bold text-brand' : 'border-neutral-300'" @click="panel = panel === 'return' ? '' : 'return'">환불 요청</button>
                    <button v-if="order.canExchange" type="button" class="h-10 rounded-lg border px-3 text-sm" :class="panel === 'exchange' ? 'border-brand font-bold text-brand' : 'border-neutral-300'" @click="panel = panel === 'exchange' ? '' : 'exchange'">교환 요청</button>
                </div>

                <form v-if="panel === 'cancel'" class="mt-4 space-y-3 text-sm" @submit.prevent="submitCancel">
                    <p>발송 전이라 판매자가 수락하면 결제금액 전액이 환불됩니다.</p>
                    <select v-model="cancel.code" class="h-11 w-full rounded-lg border border-neutral-300 px-3">
                        <option v-for="reason in order.reasons.cancel" :key="reason.code" :value="reason.code">{{ reason.label }}</option>
                    </select>
                    <textarea v-model="cancel.detail" rows="3" placeholder="자세한 사정이 있으면 적어 주세요. 기타는 필수입니다." class="w-full rounded-lg border border-neutral-300 px-3 py-2"></textarea>
                    <p class="font-bold">환불 예정 {{ won(order.finalPaymentAmount) }}</p>
                    <button class="h-11 rounded-lg bg-brand px-4 font-bold text-white disabled:opacity-60" :disabled="submitting">취소 요청하기</button>
                </form>

                <form v-if="panel === 'return'" class="mt-4 space-y-3 text-sm" @submit.prevent="submitReturn">
                    <p>판매자가 상품을 수거해 확인한 뒤에 환불됩니다. 확인 전에는 돈이 빠지지 않습니다.</p>
                    <label v-for="item in order.items" :key="item.id" class="flex items-center gap-3">
                        <input v-model="returning.lines[item.id].checked" type="checkbox" class="accent-brand">
                        <span class="flex-1">{{ item.name }} · {{ item.option }}</span>
                        <input v-model.number="returning.lines[item.id].quantity" type="number" min="1" :max="item.quantity" class="h-9 w-16 rounded-lg border border-neutral-300 px-2">
                    </label>
                    <select v-model="returning.code" class="h-11 w-full rounded-lg border border-neutral-300 px-3">
                        <option v-for="reason in order.reasons.return" :key="reason.code" :value="reason.code">{{ reason.label }}</option>
                    </select>
                    <textarea v-model="returning.detail" rows="3" placeholder="자세한 사정이 있으면 적어 주세요. 기타는 필수입니다." class="w-full rounded-lg border border-neutral-300 px-3 py-2"></textarea>
                    <PostcodeAddress v-model:postal="returning.postal" v-model:line1="returning.line1" v-model:line2="returning.line2" />
                    <p>반품 배송비 {{ won(returnFee) }}<span v-if="!returnFee"> · 판매자 사유라 배송비는 없습니다</span></p>
                    <p class="font-bold">환불 예정 {{ won(returnRefund) }}</p>
                    <button class="h-11 rounded-lg bg-brand px-4 font-bold text-white disabled:opacity-60" :disabled="submitting || !selectedReturn.length">환불 요청하기</button>
                </form>

                <form v-if="panel === 'exchange'" class="mt-4 space-y-3 text-sm" @submit.prevent="submitExchange">
                    <p>같은 상품의 다른 옵션으로 바꿉니다. 돈은 바로 움직이지 않고, 판매자가 기존 상품을 받은 뒤 새 상품을 보냅니다.</p>
                    <select v-model="exchange.itemId" class="h-11 w-full rounded-lg border border-neutral-300 px-3">
                        <option v-for="item in order.items" :key="item.id" :value="item.id">{{ item.name }} · {{ item.option }}</option>
                    </select>
                    <select v-model="exchange.skuId" class="h-11 w-full rounded-lg border border-neutral-300 px-3">
                        <option value="">바꿀 옵션</option>
                        <option v-for="option in exchangeItem?.exchangeOptions || []" :key="option.id" :value="option.id" :disabled="option.stopped">
                            {{ option.name }}{{ option.stopped ? ' · 판매 중단' : option.soldOut ? ' · 품절, 재입고 후 진행' : '' }}
                        </option>
                    </select>
                    <input v-model.number="exchange.quantity" type="number" min="1" :max="exchangeItem?.quantity || 1" class="h-11 w-24 rounded-lg border border-neutral-300 px-3">
                    <select v-model="exchange.code" class="h-11 w-full rounded-lg border border-neutral-300 px-3">
                        <option v-for="reason in order.reasons.exchange" :key="reason.code" :value="reason.code">{{ reason.label }}</option>
                    </select>
                    <textarea v-model="exchange.detail" rows="3" placeholder="자세한 사정이 있으면 적어 주세요. 기타는 필수입니다." class="w-full rounded-lg border border-neutral-300 px-3 py-2"></textarea>
                    <PostcodeAddress v-model:postal="exchange.postal" v-model:line1="exchange.line1" v-model:line2="exchange.line2" />
                    <p>교환 배송비 {{ won(exchangeFee) }}<span v-if="!exchangeFee"> · 판매자 사유라 배송비는 없습니다</span></p>
                    <button class="h-11 rounded-lg bg-brand px-4 font-bold text-white disabled:opacity-60" :disabled="submitting">교환 요청하기</button>
                </form>
            </section>
        </main>
    </div>
</template>
