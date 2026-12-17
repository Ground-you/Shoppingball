<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import StoreHeader from '../components/StoreHeader.vue';
import ProductSection from '../components/ProductSection.vue';

const props = defineProps({
    shortcuts: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    banner: { type: Object, required: true },
    adminBanners: { type: Array, default: () => [] },
    popups: { type: Array, default: () => [] },
    sections: { type: Array, default: () => [] },
    buyer: { type: Object, default: null },
});

const defaultSlides = [
    {
        image: props.banner.image,
        eyebrow: props.banner.eyebrow,
        title: props.banner.title,
        href: '/products',
    },
    {
        image: '/images/products/headphones.jpg',
        eyebrow: '오늘도착',
        title: ['새로 올라온 상품을', '먼저 둘러보세요'],
        href: '/products?sort=latest',
    },
    {
        image: '/images/products/skincare.jpg',
        eyebrow: '골드딜',
        title: ['오늘 낮은 가격부터', '골라 보세요'],
        href: '/products?sort=price_asc',
    },
    {
        image: '/images/products/coffee.jpg',
        eyebrow: '신선마켓',
        title: ['식품 카테고리만', '모아 봤습니다'],
        href: '/products?category=' + encodeURIComponent('식품'),
    },
    {
        image: '/images/products/mouse.jpg',
        eyebrow: '인기 상품',
        title: ['많이 주문한 상품', '순서로 봅니다'],
        href: '/products?sort=popular',
    },
];

// 관리자가 올린 메인 배너가 있으면 그것만 보여 준다.
const slides = props.adminBanners.length
    ? props.adminBanners.map((item) => ({ image: item.image, eyebrow: '', title: [item.title], href: item.href }))
    : defaultSlides;

// 팝업은 '오늘 하루 보지 않기'를 누르면 그날은 다시 뜨지 않는다.
const popupKey = (item) => `popup-hide-${item.id}`;
const today = () => new Date().toISOString().slice(0, 10);
const visiblePopups = ref(
    props.popups.filter((item) => {
        try {
            return localStorage.getItem(popupKey(item)) !== today();
        } catch {
            return true;
        }
    }),
);
const closePopup = (item, forToday = false) => {
    if (forToday) {
        try {
            localStorage.setItem(popupKey(item), today());
        } catch {
            // 저장할 수 없어도 닫기만 한다.
        }
    }
    visiblePopups.value = visiblePopups.value.filter((entry) => entry.id !== item.id);
};

const index = ref(0);
const now = ref(Date.now());
let slideTimer;
let clockTimer;

const slide = computed(() => slides[index.value]);
const pageLabel = computed(() => `${index.value + 1} / ${slides.length}`);
const countdown = computed(() => {
    const end = new Date();
    end.setHours(24, 0, 0, 0);
    const seconds = Math.max(0, Math.floor((end.getTime() - now.value) / 1000));
    const hours = String(Math.floor(seconds / 3600)).padStart(2, '0');
    const minutes = String(Math.floor((seconds % 3600) / 60)).padStart(2, '0');
    const remain = String(seconds % 60).padStart(2, '0');

    return `${hours}:${minutes}:${remain}`;
});

const move = (step) => {
    index.value = (index.value + step + slides.length) % slides.length;
};

onMounted(() => {
    slideTimer = setInterval(() => move(1), 5000);
    clockTimer = setInterval(() => {
        now.value = Date.now();
    }, 1000);
});

onBeforeUnmount(() => {
    clearInterval(slideTimer);
    clearInterval(clockTimer);
});
</script>

<template>
    <div class="min-h-screen bg-white text-ink">
        <StoreHeader :shortcuts="shortcuts" :buyer="buyer" />

        <main class="mx-auto grid max-w-[1160px] gap-4 px-5 py-5 lg:grid-cols-[210px_minmax(0,1fr)_230px]">
            <aside class="hidden overflow-hidden rounded-2xl border border-neutral-200 lg:block">
                <ul>
                    <li v-for="category in categories" :key="category">
                        <a :href="`/products?category=${encodeURIComponent(category)}`" class="flex w-full items-center justify-between px-3 py-2.5 text-left text-[13px] text-neutral-700 hover:bg-neutral-50">
                            {{ category }}
                            <span class="text-neutral-300">›</span>
                        </a>
                    </li>
                </ul>
            </aside>

            <section class="relative min-h-[280px] overflow-hidden rounded-2xl bg-neutral-200 sm:min-h-[340px]">
                <a v-for="(item, itemIndex) in slides" :key="item.eyebrow" :href="item.href" class="absolute inset-0 transition-opacity duration-500" :class="itemIndex === index ? 'opacity-100' : 'pointer-events-none opacity-0'">
                    <img :src="item.image" alt="" class="h-full w-full object-cover">
                    <div class="absolute inset-0 bg-gradient-to-r from-black/55 to-black/10" />
                    <div class="relative flex h-full flex-col justify-end p-8 text-white">
                        <p class="text-sm text-white/80">{{ item.eyebrow }}</p>
                        <h1 class="mt-2 text-[30px] leading-snug font-bold">
                            <span v-for="line in item.title" :key="line" class="block">{{ line }}</span>
                        </h1>
                    </div>
                </a>
                <div class="absolute bottom-8 left-8 z-10 flex items-center gap-3 text-xs text-white">
                    <button type="button" class="grid h-7 w-7 place-items-center rounded-full bg-black/30" aria-label="이전 배너" @click="move(-1)">‹</button>
                    <span>{{ pageLabel }}</span>
                    <button type="button" class="grid h-7 w-7 place-items-center rounded-full bg-black/30" aria-label="다음 배너" @click="move(1)">›</button>
                </div>
            </section>

            <aside class="grid gap-3 sm:grid-cols-3 lg:grid-cols-1">
                <article class="rounded-2xl border border-neutral-200 p-4">
                    <h2 class="text-sm font-bold">{{ buyer ? '마이쇼핑' : '로그인하고 혜택 받기' }}</h2>
                    <p class="mt-2 text-[12px] leading-5 text-neutral-500">{{ buyer ? '주문, 배송지, 회원 정보를 여기서 봅니다.' : '가입하면 주문과 배송지를 저장할 수 있습니다.' }}</p>
                    <a :href="buyer ? '/mypage' : '/login'" class="mt-3 inline-block text-[12px] font-bold text-brand">{{ buyer ? '마이쇼핑' : '로그인' }}</a>
                </article>
                <article class="rounded-2xl border border-neutral-200 p-4">
                    <h2 class="text-sm font-bold">오늘도착</h2>
                    <p class="mt-2 text-[12px] leading-5 text-neutral-500">새로 올라온 상품부터 보여 드립니다.</p>
                    <a href="/products?sort=latest" class="mt-3 inline-block text-[12px] font-bold text-brand">상품 보기</a>
                </article>
                <article class="rounded-2xl border border-neutral-200 p-4">
                    <h2 class="text-sm font-bold">골드딜</h2>
                    <p class="mt-2 text-[12px] leading-5 text-neutral-500">오늘 자정까지 낮은 가격순으로 볼 수 있습니다.</p>
                    <a href="/products?sort=price_asc" class="mt-3 inline-block text-[12px] font-bold text-brand">남은 시간 {{ countdown }}</a>
                </article>
            </aside>
        </main>

        <ProductSection v-for="section in sections" :key="section.id" :section="section" />

        <footer class="mt-6 border-t border-neutral-200">
            <div class="mx-auto flex max-w-[1160px] flex-wrap gap-x-8 gap-y-2 px-5 py-8 text-[12px] text-neutral-500">
                <p class="font-bold text-neutral-800">ccuppang</p>
                <a href="/about">회사소개</a>
                <a href="/terms">이용약관</a>
                <a href="/privacy">개인정보처리방침</a>
                <a href="/support">고객센터</a>
                <a href="/seller" class="font-bold text-brand">판매자센터</a>
                <p class="w-full">포트폴리오용 화면입니다.</p>
            </div>
        </footer>
    </div>

    <div v-if="visiblePopups.length" class="fixed inset-0 z-50 grid place-items-center bg-black/50 px-4">
        <div class="w-full max-w-[420px] overflow-hidden rounded-2xl bg-white">
            <a :href="visiblePopups[0].href"><img :src="visiblePopups[0].image" :alt="visiblePopups[0].title" class="w-full"></a>
            <div class="flex justify-between px-4 py-3 text-sm">
                <button type="button" class="text-neutral-500" @click="closePopup(visiblePopups[0], true)">오늘 하루 보지 않기</button>
                <button type="button" class="font-bold" @click="closePopup(visiblePopups[0])">닫기</button>
            </div>
        </div>
    </div>
</template>
