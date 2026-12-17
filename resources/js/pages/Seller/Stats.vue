<script setup>
import SellerShell from '../../components/SellerShell.vue';

defineProps({
    account: { type: Object, required: true },
    section: { type: String, default: 'stats' },
    summary: { type: Object, required: true },
    top: { type: Array, default: () => [] },
    daily: { type: Array, default: () => [] },
});

const won = (value) => `${Number(value || 0).toLocaleString('ko-KR')}원`;
</script>

<template>
    <SellerShell :account="account" :section="section">
        <section class="rounded-2xl border border-neutral-200 bg-white p-6">
            <h1 class="text-[22px] font-bold">판매 통계</h1>
            <div class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                <p>총 판매 금액 {{ won(summary.sales) }}</p>
                <p>총 주문 {{ summary.orders }}건</p>
                <p>판매 상품 {{ summary.products }}개</p>
                <p>취소율 {{ summary.cancelRate }}%</p>
                <p>환불률 {{ summary.returnRate }}%</p>
                <p>후기 평점 {{ summary.rating || 0 }}</p>
                <p>재고 부족 옵션 {{ summary.lowStock }}개</p>
            </div>
        </section>
        <section class="mt-4 rounded-2xl border border-neutral-200 bg-white p-6 text-sm">
            <h2 class="font-bold">인기 상품</h2>
            <p v-for="item in top" :key="item.name" class="mt-2">{{ item.name }} · {{ item.quantity }}개 · {{ won(item.amount) }}</p>
            <h2 class="mt-6 font-bold">최근 7일 매출</h2>
            <p v-for="day in daily" :key="day.day" class="mt-2">{{ day.day }} · {{ won(day.amount) }}</p>
        </section>
    </SellerShell>
</template>
