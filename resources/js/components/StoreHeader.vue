<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';

const props = defineProps({
    shortcuts: {
        type: Array,
        default: () => [],
    },
    buyer: {
        type: Object,
        default: null,
    },
});

const cartCount = ref(0);

const loadCartCount = async () => {
    if (!props.buyer) {
        return;
    }

    try {
        const { data } = await axios.get('/cart/count');
        cartCount.value = data.count;
    } catch {
        cartCount.value = 0;
    }
};

onMounted(() => {
    loadCartCount();
    window.addEventListener('cart-updated', loadCartCount);
});
onBeforeUnmount(() => window.removeEventListener('cart-updated', loadCartCount));

const shortcutLinks = {
    오늘도착: '/products?sort=latest',
    신선마켓: '/products?category=' + encodeURIComponent('식품'),
    골드딜: '/products?sort=price_asc',
    기획전: '/products',
    해외직구: '/products?sort=popular',
    브랜드특가: '/products?sort=rating',
};

const logout = async () => {
    const { data } = await axios.post('/logout');
    window.location.href = data.redirect;
};
</script>

<template>
    <header class="sticky top-0 z-40 border-b border-neutral-200 bg-white">
        <div class="mx-auto flex max-w-[1160px] flex-wrap items-center gap-x-4 gap-y-3 px-5 py-3 sm:h-[78px] sm:flex-nowrap sm:gap-8 sm:py-0">
            <a href="/" class="shrink-0 text-[26px] leading-none font-black tracking-tight text-brand sm:text-[30px]">ccuppang</a>

            <form action="/products" method="get" class="order-3 flex h-11 w-full min-w-0 overflow-hidden rounded-full border-2 border-brand sm:order-none sm:h-12 sm:w-auto sm:flex-1">
                <input
                    name="q"
                    type="search"
                    placeholder="찾고 싶은 상품을 검색해보세요"
                    class="min-w-0 flex-1 px-4 text-sm outline-none"
                >
                <button type="submit" class="bg-brand px-4 text-sm font-bold text-white sm:px-7">검색</button>
            </form>

            <div class="ml-auto flex shrink-0 items-center gap-3 text-[12px] text-neutral-600 sm:gap-5">
                <a v-if="!buyer" href="/login" class="flex flex-col items-center gap-1">
                    <svg viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="12" cy="8" r="3.2" /><path d="M5 19c1.4-3 3.8-4.5 7-4.5s5.6 1.5 7 4.5" /></svg>
                    로그인
                </a>
                <div v-else class="flex items-center gap-3 sm:gap-4">
                    <a href="/mypage" class="max-w-24 truncate font-medium text-neutral-800">{{ buyer.nickname || buyer.name }}</a>
                    <button type="button" class="text-neutral-500" @click="logout">로그아웃</button>
                </div>
                <a :href="buyer ? '/mypage' : '/login'" class="flex flex-col items-center gap-1">
                    <svg viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M4 10.5 12 4l8 6.5V20H4Z" /><path d="M10 20v-6h4v6" /></svg>
                    마이쇼핑
                </a>
                <a :href="buyer ? '/cart' : '/login'" class="relative flex flex-col items-center gap-1">
                    <svg viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M6 8h12l-1 11H7L6 8Z" /><path d="M9 8V7a3 3 0 0 1 6 0v1" /></svg>
                    <span v-if="cartCount > 0" class="absolute top-0 right-1 grid h-4 min-w-4 place-items-center rounded-full bg-brand px-1 text-[10px] font-bold text-white">{{ cartCount > 99 ? '99+' : cartCount }}</span>
                    장바구니
                </a>
            </div>
        </div>

        <div class="border-t border-neutral-100">
            <div class="mx-auto flex h-11 max-w-[1160px] items-center gap-6 overflow-x-auto px-5 text-sm">
                <a href="/products" class="flex shrink-0 items-center gap-1.5 font-bold">
                    <svg viewBox="0 0 24 24" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M4 7h16M4 12h16M4 17h16" /></svg>
                    카테고리
                </a>
                <a v-if="buyer" href="/wishes" class="shrink-0 text-neutral-700">관심상품</a>
                <a v-for="item in shortcuts" :key="item" :href="shortcutLinks[item] || '/products'" class="shrink-0 text-neutral-700">
                    {{ item }}
                </a>
            </div>
        </div>
    </header>
</template>
