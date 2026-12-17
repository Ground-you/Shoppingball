<script setup>
import SellerShell from '../../components/SellerShell.vue';

defineProps({
    account: { type: Object, required: true },
    section: { type: String, default: 'settlement' },
    month: { type: String, default: '' },
    feeRate: { type: Number, default: 10 },
    rows: { type: Array, default: () => [] },
    totals: { type: Object, required: true },
    bank: { type: String, default: '' },
    holder: { type: String, default: '' },
});

const won = (value) => `${Number(value || 0).toLocaleString('ko-KR')}원`;
</script>

<template>
    <SellerShell :account="account" :section="section">
        <section class="rounded-2xl border border-neutral-200 bg-white p-6">
            <h1 class="text-[22px] font-bold">정산</h1>
            <p class="mt-2 text-sm text-neutral-500">플랫폼 수수료 {{ feeRate }}%는 상품 금액에만 붙습니다. 배송비는 수수료에서 빠집니다. 정산 계좌는 판매자 정보에서 바꿉니다. {{ bank }} {{ holder }}</p>
            <form class="mt-4 flex gap-2" method="get" action="/seller/settlement">
                <input name="month" type="month" :value="month" class="h-10 rounded-lg border border-neutral-300 px-3">
                <button class="h-10 rounded-lg bg-brand px-4 text-sm font-bold text-white">조회</button>
                <a :href="`/seller/settlement?month=${month}&download=csv`" class="grid h-10 place-items-center rounded-lg border border-neutral-300 px-4 text-sm">내려받기</a>
            </form>
            <p class="mt-4 text-sm">판매 {{ won(totals.sales) }} · 배송비 {{ won(totals.shipping) }} · 환불·취소 {{ won(totals.refund) }} · 수수료 {{ won(totals.fee) }}</p>
            <p class="mt-1 text-lg font-bold">이번 달 정산 {{ won(totals.net) }}</p>
        </section>
        <section class="mt-4 rounded-2xl border border-neutral-200 bg-white p-6 text-sm">
            <p v-if="!rows.length" class="text-neutral-500">이 달에 주문 내역이 없습니다.</p>
            <article v-for="row in rows" :key="row.number" class="border-t border-neutral-100 py-3 first:border-0">
                <p class="font-medium">{{ row.number }} · {{ row.at }}</p>
                <p class="text-neutral-500">판매 {{ won(row.sales) }} · 배송비 {{ won(row.shipping) }} · 환불 {{ won(row.refund) }} · 수수료 {{ won(row.fee) }} · 정산 {{ won(row.net) }}</p>
            </article>
        </section>
    </SellerShell>
</template>
