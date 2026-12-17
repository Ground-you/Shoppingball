<script setup>
import { computed } from 'vue';
import axios from 'axios';

const props = defineProps({
    account: { type: Object, required: true },
    section: { type: String, default: '' },
});

const groups = [
    { key: null, items: [{ id: 'dashboard', label: '대시보드', href: '/admin' }] },
    { key: 'sellers', items: [{ id: 'sellers', label: '판매자·입점', href: '/admin/sellers' }] },
    { key: 'community', items: [
        { id: 'buyers', label: '구매자 관리', href: '/admin/buyers' },
        { id: 'reviews', label: '리뷰 관리', href: '/admin/reviews' },
        { id: 'inquiries', label: '문의 관리', href: '/admin/inquiries' },
        { id: 'reports', label: '신고·분쟁', href: '/admin/reports' },
    ] },
    { key: 'catalog', items: [
        { id: 'products', label: '상품 관리', href: '/admin/products' },
        { id: 'inventory', label: '재고 관리', href: '/admin/inventory' },
    ] },
    { key: 'orders', items: [
        { id: 'orders', label: '주문 관리', href: '/admin/orders' },
        { id: 'shipments', label: '배송 관리', href: '/admin/shipments' },
        { id: 'claims', label: '취소·반품·교환', href: '/admin/claims' },
        { id: 'payments', label: '결제·환불', href: '/admin/payments' },
    ] },
    { key: 'money', items: [
        { id: 'settlements', label: '정산·수수료', href: '/admin/settlements' },
        { id: 'coupons', label: '쿠폰', href: '/admin/coupons' },
    ] },
    { key: 'content', items: [
        { id: 'banners', label: '배너·팝업', href: '/admin/banners' },
        { id: 'events', label: '이벤트·기획전', href: '/admin/events' },
        { id: 'contents', label: '공지·FAQ·약관', href: '/admin/contents' },
    ] },
    { key: 'stats', items: [{ id: 'stats', label: '통계', href: '/admin/stats' }] },
    { key: 'settings', items: [
        { id: 'settings', label: '쇼핑몰 설정', href: '/admin/settings' },
        { id: 'policies', label: '정책 설정', href: '/admin/policies' },
    ] },
    { key: 'accounts', items: [
        { id: 'accounts', label: '관리자 계정', href: '/admin/accounts' },
        { id: 'logs', label: '활동 기록', href: '/admin/logs' },
    ] },
    { key: null, items: [{ id: 'me', label: '내 계정·기기', href: '/admin/me' }] },
];

const visible = computed(() => groups
    .map((group) => ({
        ...group,
        show: group.key === null || props.account.permissions.includes(group.key),
    }))
    .filter((group) => group.show));

const logout = async () => {
    const { data } = await axios.post('/admin/logout');
    window.location.href = data.redirect;
};
</script>

<template>
    <div class="min-h-screen bg-neutral-100 text-ink">
        <header class="border-b border-neutral-200 bg-neutral-900 text-white">
            <div class="mx-auto flex h-14 max-w-[1320px] items-center justify-between px-5">
                <a href="/admin" class="text-[20px] font-black tracking-tight">ccuppang 관리자</a>
                <div class="flex items-center gap-4 text-[13px]">
                    <span class="text-neutral-300">{{ account.name }} ({{ account.roleLabel }})</span>
                    <a href="/" target="_blank" rel="noopener" class="text-neutral-300">쇼핑몰 보기</a>
                    <button type="button" class="font-bold" @click="logout">로그아웃</button>
                </div>
            </div>
        </header>
        <div class="mx-auto grid max-w-[1320px] gap-5 px-5 py-6 lg:grid-cols-[200px_minmax(0,1fr)]">
            <aside class="h-fit rounded-2xl border border-neutral-200 bg-white p-2">
                <template v-for="(group, index) in visible" :key="index">
                    <div v-if="index > 0" class="my-1 border-t border-neutral-100" />
                    <a
                        v-for="item in group.items"
                        :key="item.id"
                        :href="item.href"
                        class="block rounded-xl px-3 py-2 text-sm"
                        :class="section === item.id ? 'bg-brand font-bold text-white' : 'text-neutral-700 hover:bg-neutral-50'"
                    >
                        {{ item.label }}
                    </a>
                </template>
            </aside>
            <main class="min-w-0">
                <slot />
            </main>
        </div>
    </div>
</template>
