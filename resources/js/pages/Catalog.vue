<script setup>
import { ref } from 'vue';
import axios from 'axios';
import StoreHeader from '../components/StoreHeader.vue';
import ReviewStars from '../components/ReviewStars.vue';

const props = defineProps({
    shortcuts: { type: Array, default: () => [] },
    buyer: { type: Object, default: null },
    products: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    q: { type: String, default: '' },
    category: { type: String, default: '' },
    sort: { type: String, default: 'latest' },
    min: { type: Number, default: null },
    max: { type: Number, default: null },
    wishes: { type: Boolean, default: false },
});

const items = ref(props.products.map((product) => ({ ...product })));
const won = (value) => `${Number(value).toLocaleString('ko-KR')}원`;
const reviewLabel = (product) => (product.reviews ? `${Number(product.reviews).toLocaleString('ko-KR')}개` : '리뷰없음');
const link = (extra) => {
    const params = new URLSearchParams();
    if (props.q) params.set('q', props.q);
    if (extra.category ?? props.category) params.set('category', extra.category ?? props.category);
    if (extra.sort ?? props.sort) params.set('sort', extra.sort ?? props.sort);
    if (props.min !== null && props.min !== undefined) params.set('min', props.min);
    if (props.max !== null && props.max !== undefined) params.set('max', props.max);
    return `/products?${params.toString()}`;
};
const wish = async (product) => {
    if (!props.buyer) {
        window.location.href = '/login';
        return;
    }

    const { data } = await axios.post('/wishes', { product_id: product.productId });
    product.wished = data.wished;

    if (props.wishes && !data.wished) {
        items.value = items.value.filter((item) => item.productId !== product.productId);
    }
};
</script>

<template>
    <div class="min-h-screen bg-white text-ink">
        <StoreHeader :shortcuts="shortcuts" :buyer="buyer" />
        <main class="mx-auto max-w-[1160px] px-5 py-8">
            <h1 class="text-2xl font-bold">{{ wishes ? '찜 목록' : '상품목록' }}</h1>
            <div v-if="!wishes" class="mt-4 flex flex-wrap gap-2 text-sm">
                <a :href="link({ sort: 'latest' })" class="rounded-full border px-3 py-1" :class="sort === 'latest' ? 'border-brand text-brand' : 'border-neutral-200'">최신순</a>
                <a :href="link({ sort: 'popular' })" class="rounded-full border px-3 py-1" :class="sort === 'popular' ? 'border-brand text-brand' : 'border-neutral-200'">인기순</a>
                <a :href="link({ sort: 'rating' })" class="rounded-full border px-3 py-1" :class="sort === 'rating' ? 'border-brand text-brand' : 'border-neutral-200'">평점순</a>
                <a :href="link({ sort: 'price_asc' })" class="rounded-full border px-3 py-1" :class="sort === 'price_asc' ? 'border-brand text-brand' : 'border-neutral-200'">낮은 가격</a>
                <a :href="link({ sort: 'price_desc' })" class="rounded-full border px-3 py-1" :class="sort === 'price_desc' ? 'border-brand text-brand' : 'border-neutral-200'">높은 가격</a>
            </div>
            <div v-if="!wishes" class="mt-3 flex gap-2 overflow-x-auto text-sm">
                <a href="/products" class="shrink-0 rounded-full bg-neutral-100 px-3 py-1">전체</a>
                <a v-for="name in categories" :key="name" :href="link({ category: name })" class="shrink-0 rounded-full px-3 py-1" :class="category === name ? 'bg-brand text-white' : 'bg-neutral-100'">{{ name }}</a>
            </div>
            <form v-if="!wishes" class="mt-4 flex gap-2 text-sm" method="get" action="/products">
                <input type="hidden" name="sort" :value="sort">
                <input type="hidden" name="category" :value="category">
                <input name="min" type="number" min="0" :value="min ?? ''" placeholder="최저가" class="h-10 w-28 rounded-lg border border-neutral-300 px-3">
                <input name="max" type="number" min="0" :value="max ?? ''" placeholder="최고가" class="h-10 w-28 rounded-lg border border-neutral-300 px-3">
                <button class="h-10 rounded-lg bg-brand px-4 font-bold text-white">가격 필터</button>
            </form>
            <p v-if="!items.length" class="mt-10 text-sm text-neutral-500">보여 줄 상품이 없습니다.</p>
            <div class="mt-6 grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                <article v-for="product in items" :key="product.id">
                    <div class="relative">
                        <a :href="product.href" class="block">
                            <img v-if="product.image" :src="product.image" :alt="product.name" class="aspect-square w-full rounded-xl border border-neutral-300 object-cover">
                            <div v-else class="grid aspect-square place-items-center rounded-xl bg-neutral-100 text-xs text-neutral-400">이미지 없음</div>
                        </a>
                        <button type="button" class="absolute top-2 right-2 grid h-8 w-8 place-items-center rounded-full bg-white/90" :aria-label="product.wished ? '찜 해제' : '찜'" @click="wish(product)">
                            <svg viewBox="0 0 24 24" class="h-5 w-5" :class="product.wished ? 'fill-red-500 stroke-red-500' : 'fill-none stroke-neutral-700'" stroke-width="1.8">
                                <path d="M12 20s-7-4.35-9.33-8.17C1.06 9.2 2.2 5.5 5.46 4.5c2.06-.64 4.02.16 5.2 1.84L12 8.2l1.34-1.86c1.18-1.68 3.14-2.48 5.2-1.84 3.26 1 4.4 4.7 2.79 7.33C19 15.65 12 20 12 20z" />
                            </svg>
                        </button>
                    </div>
                    <a :href="product.href" class="block">
                        <h2 class="mt-2 line-clamp-2 text-sm">{{ product.name }}</h2>
                        <p class="mt-1 text-sm font-bold"><span v-if="product.discount" class="mr-1 text-brand">{{ product.discount }}%</span>{{ won(product.price) }}</p>
                        <p class="mt-1 flex items-center gap-1 text-xs">
                            <ReviewStars :value="Number(product.rating) || 0" size="text-xs" />
                            <span class="text-neutral-400">({{ reviewLabel(product) }})</span>
                        </p>
                    </a>
                </article>
            </div>
        </main>
    </div>
</template>
