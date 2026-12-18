<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import StoreHeader from '../components/StoreHeader.vue';
import ReviewStars from '../components/ReviewStars.vue';

const props = defineProps({
    shortcuts: { type: Array, default: () => [] },
    buyer: { type: Object, default: null },
    product: { type: Object, default: null },
    store: { type: Object, default: null },
    reviews: { type: Object, default: null },
    preview: { type: Boolean, default: false },
    embedded: { type: Boolean, default: false },
    deleted: { type: Boolean, default: false },
    wished: { type: Boolean, default: false },
});

const active = ref(props.product?.images?.[0]?.url || '');
const optionId = ref(props.product?.options?.find((option) => !option.soldOut)?.id || props.product?.options?.[0]?.id || '');
const quantity = ref(1);
const wished = ref(props.wished);
const toggleWish = async () => {
    if (!props.buyer) {
        window.location.href = '/login';
        return;
    }
    const { data } = await axios.post('/wishes', { product_id: props.product.id });
    wished.value = data.wished;
};
const helpful = async (review) => {
    const { data } = await axios.post(`/reviews/${review.id}/helpful`);
    review.helpful = data.helpful;
    review.helped = data.helped;
};
const viewer = ref(false);
const won = (value) => `${Number(value).toLocaleString('ko-KR')}원`;
const selected = computed(() => props.product?.options?.find((option) => String(option.id) === String(optionId.value)) || props.product?.options?.[0] || null);
const salePrice = computed(() => selected.value?.salePrice ?? selected.value?.price ?? props.product?.salePrice ?? 0);
const regularPrice = computed(() => selected.value?.regularPrice ?? props.product?.regularPrice ?? 0);
const discount = computed(() => selected.value?.discount ?? 0);
// 선택한 옵션의 남은 수량(결제 진행 중인 다른 구매자의 수량은 제외)을 넘게 고를 수 없다.
const maxQuantity = computed(() => (selected.value && !selected.value.soldOut ? Math.max(0, Math.min(99, Number(selected.value.stock) || 0)) : 0));
const canBuy = computed(() => maxQuantity.value > 0);
const clampQuantity = () => {
    const value = Math.floor(Number(quantity.value) || 1);
    quantity.value = Math.max(1, Math.min(value, Math.max(maxQuantity.value, 1)));
};
watch([optionId, maxQuantity], clampQuantity);
const richDetail = computed(() => String(props.product?.description || '').includes('<'));

const reviewList = ref(props.reviews?.items ? [...props.reviews.items] : []);
const reviewPage = ref(props.reviews?.page || 1);
const reviewHasMore = ref(Boolean(props.reviews?.hasMore));
const reviewLoading = ref(false);
const reviewError = ref('');
const reviewPhoto = ref('');

const loadMoreReviews = async () => {
    if (reviewLoading.value || !props.product) {
        return;
    }

    reviewLoading.value = true;
    reviewError.value = '';

    try {
        const { data } = await axios.get(`/products/${props.product.id}/reviews`, { params: { page: reviewPage.value + 1 } });
        reviewList.value.push(...data.items);
        reviewPage.value = data.page;
        reviewHasMore.value = data.hasMore;
    } catch (error) {
        reviewError.value = '후기를 불러오지 못했습니다. 잠시 후 다시 시도해 주세요.';
    } finally {
        reviewLoading.value = false;
    }
};

const cartMessage = ref('');
const cartError = ref(false);
const adding = ref(false);

const addToCart = async () => {
    if (props.preview || !optionId.value || !canBuy.value) {
        return;
    }

    clampQuantity();

    if (!props.buyer) {
        window.location.href = '/login';
        return;
    }

    cartMessage.value = '';
    adding.value = true;

    try {
        const { data } = await axios.post('/cart', { sku_id: optionId.value, quantity: quantity.value });
        cartError.value = false;
        cartMessage.value = data.message;
        window.dispatchEvent(new Event('cart-updated'));
    } catch (error) {
        const errors = error.response?.data?.errors || {};
        cartError.value = true;
        cartMessage.value = Object.values(errors)[0]?.[0] || error.response?.data?.message || '장바구니에 담지 못했습니다.';
    } finally {
        adding.value = false;
    }
};

const buy = async () => {
    if (props.preview || !optionId.value || !canBuy.value || adding.value) {
        return;
    }

    if (!props.buyer) {
        window.location.href = '/login';
        return;
    }

    clampQuantity();
    cartMessage.value = '';
    adding.value = true;

    try {
        // 구매하기를 누르는 순간 수량을 잡아 둔다. 다른 구매자가 먼저 결제 중이면 여기서 안내하고 멈춘다.
        await axios.post('/checkout/reserve', { items: [{ sku_id: optionId.value, quantity: quantity.value }] });
        window.location.href = `/checkout?sku=${optionId.value}&quantity=${quantity.value}`;
    } catch (error) {
        const errors = error.response?.data?.errors || {};
        cartError.value = true;
        cartMessage.value = Object.values(errors)[0]?.[0] || error.response?.data?.message || '지금은 구매할 수 없습니다. 잠시 후 다시 시도해 주세요.';
        adding.value = false;
    }
};
</script>

<template>
    <div class="min-h-screen bg-white text-ink">
        <StoreHeader :shortcuts="shortcuts" :buyer="buyer" />
        <p v-if="preview && !embedded" class="bg-neutral-100 py-2 text-center text-sm">
            미리보기입니다.
            <span v-if="product.statusCode !== 'ON_SALE'">구매자에게는 판매중일 때만 보입니다.</span>
            <a href="/seller/products" class="ml-2 font-bold text-brand">판매자 센터</a>
        </p>

        <div v-if="store?.banner" class="mx-auto max-w-[1160px] px-5 pt-6">
            <img :src="store.banner" alt="" class="h-44 w-full rounded-2xl object-cover">
        </div>

        <main v-if="deleted" class="mx-auto max-w-[1160px] px-5 py-24 text-center">
            <h1 class="text-[26px] font-bold">삭제된 상품</h1>
            <p class="mt-3 text-sm text-neutral-500">판매자가 삭제한 상품입니다.</p>
            <a href="/" class="mt-6 inline-block text-sm font-bold text-brand">홈으로</a>
        </main>
        <main v-else class="mx-auto grid max-w-[1160px] gap-8 px-5 py-8 lg:grid-cols-2">
            <div>
                <div class="overflow-hidden rounded-2xl border border-neutral-400 bg-neutral-100">
                    <button v-if="active" type="button" class="block w-full" @click="viewer = true">
                        <img :src="active" :alt="product.name" class="aspect-square w-full object-contain">
                    </button>
                    <div v-else class="grid aspect-square place-items-center text-sm text-neutral-400">이미지 없음</div>
                </div>
                <div v-if="product.images.length > 1" class="mt-3 flex gap-2">
                    <button
                        v-for="image in product.images"
                        :key="image.id"
                        type="button"
                        class="overflow-hidden rounded-lg border bg-neutral-100"
                        :class="active === image.url ? 'border-neutral-900' : 'border-neutral-300'"
                        @click="active = image.url"
                    >
                        <img :src="image.url" alt="" class="h-16 w-16 object-cover">
                    </button>
                </div>
            </div>

            <div>
                <div class="flex items-center gap-2 text-sm text-neutral-500">
                    <img v-if="store.logo" :src="store.logo" alt="" class="h-8 w-8 rounded-full object-cover">
                    <p>{{ store.name }}</p>
                </div>
                <h1 class="mt-2 text-[26px] font-bold leading-snug">{{ product.name }}</h1>
                <p class="mt-4 text-[28px] font-bold">
                    <span v-if="discount" class="mr-2 text-brand">{{ discount }}%</span>{{ won(salePrice) }}
                </p>
                <p v-if="regularPrice > salePrice" class="text-sm text-neutral-400 line-through">{{ won(regularPrice) }}</p>
                <a href="#reviews" class="mt-2 inline-flex items-center gap-1 text-sm text-amber-500">
                    ★ {{ product.reviewCount ? Number(product.rating).toFixed(1) : '0' }}
                    <span class="text-neutral-400">({{ product.reviewCount ? `${Number(product.reviewCount).toLocaleString('ko-KR')}개` : '리뷰없음' }})</span>
                </a>

                <p class="mt-6 text-sm font-bold">옵션 선택</p>
                <ul class="mt-2 space-y-2">
                    <li v-for="option in product.options" :key="option.id">
                        <label
                            class="flex items-center gap-3 rounded-xl border px-4 py-3 text-sm transition"
                            :class="[
                                option.soldOut ? 'cursor-not-allowed border-neutral-200 bg-neutral-50 text-neutral-400' : 'cursor-pointer hover:border-neutral-400',
                                !option.soldOut && optionId === option.id ? 'border-brand ring-1 ring-brand' : (option.soldOut ? '' : 'border-neutral-200'),
                            ]"
                        >
                            <input v-model="optionId" type="radio" :value="option.id" :disabled="option.soldOut" class="h-4 w-4 shrink-0 accent-brand">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium">{{ option.name }}</span>
                                <span v-if="!option.soldOut && option.stock <= 5" class="mt-0.5 block text-[12px] text-brand">{{ option.stock }}개 남음</span>
                                <span v-else-if="option.holding" class="mt-0.5 block text-[12px] text-neutral-500">다른 구매자가 결제 중이에요. 취소되면 다시 구매할 수 있어요.</span>
                            </span>
                            <span v-if="option.soldOut" class="shrink-0 rounded-md bg-neutral-200 px-2 py-0.5 text-[12px] font-bold text-neutral-500">품절</span>
                            <span v-else class="shrink-0 text-right">
                                <span v-if="option.regularPrice > (option.salePrice ?? option.price)" class="block text-[12px] text-neutral-400 line-through">{{ won(option.regularPrice) }}</span>
                                <span class="block font-bold">{{ won(option.salePrice ?? option.price) }}</span>
                            </span>
                        </label>
                    </li>
                </ul>

                <div class="mt-4 flex gap-2">
                    <input v-model.number="quantity" type="number" min="1" :max="Math.max(maxQuantity, 1)" :disabled="!canBuy" class="qty-box h-12 rounded-lg border border-neutral-300 outline-none focus:border-brand disabled:bg-neutral-100 disabled:text-neutral-400" @change="clampQuantity" @blur="clampQuantity">
                    <button type="button" class="h-12 flex-1 rounded-lg border border-brand font-bold text-brand disabled:cursor-not-allowed disabled:opacity-40" :disabled="adding || !canBuy" @click="addToCart">장바구니</button>
                    <button type="button" class="h-12 flex-1 rounded-lg bg-brand font-bold text-white disabled:cursor-not-allowed disabled:bg-neutral-300" :disabled="adding || !canBuy" @click="buy">{{ canBuy ? '구매하기' : '품절' }}</button>
                    <button v-if="!preview" type="button" class="grid h-12 w-12 shrink-0 place-items-center rounded-lg border border-neutral-300" :aria-label="wished ? '찜 해제' : '찜'" @click="toggleWish">
                        <svg viewBox="0 0 24 24" class="h-6 w-6" :class="wished ? 'fill-red-500 stroke-red-500' : 'fill-none stroke-neutral-800'" stroke-width="1.8">
                            <path d="M12 20s-7-4.35-9.33-8.17C1.06 9.2 2.2 5.5 5.46 4.5c2.06-.64 4.02.16 5.2 1.84L12 8.2l1.34-1.86c1.18-1.68 3.14-2.48 5.2-1.84 3.26 1 4.4 4.7 2.79 7.33C19 15.65 12 20 12 20z" />
                        </svg>
                    </button>
                </div>
                <p v-if="cartMessage" class="mt-2 text-sm" :class="cartError ? 'text-brand' : 'text-neutral-600'" role="status">
                    {{ cartMessage }}
                    <a v-if="!cartError" href="/cart" class="ml-1 font-bold text-brand">장바구니 보기</a>
                </p>

                <p v-if="store.shippingNotice" class="mt-6 text-sm leading-6 text-neutral-500">배송 {{ store.shippingNotice }}</p>
                <p v-if="store.exchangeNotice" class="mt-2 text-sm leading-6 text-neutral-500">교환/반품 {{ store.exchangeNotice }}</p>
            </div>
        </main>

        <section v-if="!deleted && product.description" class="mx-auto max-w-[860px] px-5 pb-16">
            <div class="overflow-hidden rounded-2xl border border-neutral-200 px-6 py-8 sm:px-8">
                <h2 class="text-center text-lg font-bold">상품 상세</h2>
                <div v-if="richDetail" class="product-detail mt-6 text-base" v-html="product.description"></div>
                <p v-else class="mt-6 whitespace-pre-line text-base leading-7">{{ product.description }}</p>
            </div>
        </section>

        <section v-if="!deleted && reviews" id="reviews" class="mx-auto max-w-[860px] px-5 pb-16">
            <div class="rounded-2xl border border-neutral-200 px-6 py-8 sm:px-8">
                <h2 class="text-center text-lg font-bold">
                    상품 후기 <span class="text-neutral-400">({{ reviews.summary.count.toLocaleString('ko-KR') }})</span>
                </h2>
                <div v-if="reviews.summary.count" class="mt-4 flex items-center justify-center gap-2">
                    <ReviewStars :value="reviews.summary.rating" size="text-2xl" />
                    <span class="text-2xl font-bold">{{ Number(reviews.summary.rating).toFixed(1) }}</span>
                </div>
                <p v-if="!reviewList.length" class="mt-6 text-center text-sm text-neutral-500">
                    아직 후기가 없습니다. 상품을 받은 뒤 마이페이지에서 후기를 남길 수 있어요.
                </p>
                <article v-for="review in reviewList" :key="review.id" class="mt-6 border-t border-neutral-200 pt-5">
                    <div class="flex items-center justify-between gap-3 text-sm">
                        <div class="flex min-w-0 items-center gap-2">
                            <ReviewStars :value="review.rating" />
                            <span class="font-medium">{{ review.author }}</span>
                            <span v-if="review.verified" class="rounded bg-neutral-100 px-1.5 py-0.5 text-[11px] text-neutral-500">구매 확인</span>
                            <span v-if="review.mine" class="rounded bg-neutral-100 px-1.5 py-0.5 text-[11px] text-neutral-500">내 후기</span>
                        </div>
                        <span class="shrink-0 text-neutral-400">{{ review.createdAt }}</span>
                    </div>
                    <p v-if="review.option" class="mt-1 text-xs text-neutral-400">{{ review.option }}</p>
                    <p class="mt-3 whitespace-pre-line text-sm leading-6">{{ review.content }}</p>
                    <div v-if="review.photos.length" class="mt-3 flex flex-wrap gap-2">
                        <button v-for="url in review.photos" :key="url" type="button" @click="reviewPhoto = url">
                            <img :src="url" alt="후기 사진" class="h-24 w-24 rounded-lg object-cover">
                        </button>
                    </div>
                    <button v-if="buyer" type="button" class="mt-3 text-xs text-neutral-500" @click="helpful(review)">도움이 돼요 {{ review.helpful || 0 }}</button>
                    <div v-if="review.sellerReply" class="mt-3 rounded-xl bg-neutral-50 px-4 py-3 text-sm">
                        <p class="font-bold">판매자 답글 <span class="ml-1 text-xs font-normal text-neutral-400">{{ review.repliedAt }}</span></p>
                        <p class="mt-1 whitespace-pre-line leading-6 text-neutral-700">{{ review.sellerReply }}</p>
                    </div>
                </article>
                <p v-if="reviewError" class="mt-4 text-center text-sm text-brand">{{ reviewError }}</p>
                <button
                    v-if="reviewHasMore"
                    type="button"
                    class="mt-6 h-11 w-full rounded-lg border border-neutral-300 text-sm font-medium disabled:opacity-60"
                    :disabled="reviewLoading"
                    @click="loadMoreReviews"
                >
                    {{ reviewLoading ? '불러오는 중...' : '후기 더보기' }}
                </button>
            </div>
        </section>

        <div v-if="reviewPhoto" class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4" @click.self="reviewPhoto = ''">
            <button type="button" class="absolute top-4 right-4 text-3xl text-white" @click="reviewPhoto = ''">×</button>
            <img :src="reviewPhoto" alt="후기 사진" class="max-h-[90vh] max-w-full object-contain">
        </div>

        <div v-if="viewer && active" class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4" @click.self="viewer = false">
            <button type="button" class="absolute top-4 right-4 text-3xl text-white" @click="viewer = false">×</button>
            <img :src="active" :alt="product.name" class="max-h-[90vh] max-w-full object-contain">
        </div>
    </div>
</template>

<style>
.qty-box {
    width: 2.75rem;
    padding-left: 0.15rem;
    padding-right: 0.15rem;
    text-align: center;
    appearance: textfield;
}
.qty-box::-webkit-outer-spin-button,
.qty-box::-webkit-inner-spin-button {
    -webkit-appearance: none;
    margin: 0;
}

.product-detail {
    line-height: 1.6;
    min-width: 0;
    max-width: 100%;
    /* 띄어쓰기 없이 길게 이어진 글자도 테두리 안에서 줄바꿈 */
    overflow-wrap: anywhere;
    word-break: break-word;
}
.product-detail p {
    min-height: 1.6em;
}
.product-detail h2 {
    font-size: 1.5rem;
    font-weight: 700;
    line-height: 1.35;
    margin: 0.6em 0 0.3em;
}
.product-detail h3 {
    font-size: 1.2rem;
    font-weight: 700;
    line-height: 1.4;
    margin: 0.6em 0 0.3em;
}
.product-detail [style*="font-size"] {
    line-height: 1.4;
}
.product-detail img {
    display: block;
    width: fit-content;
    max-width: 100%;
    height: auto;
    margin: 8px 0;
}
.product-detail div[style*="text-align: center"] > img,
.product-detail p[style*="text-align: center"] > img,
.product-detail div[style*="text-align:center"] > img {
    margin-left: auto;
    margin-right: auto;
}
.product-detail div[style*="text-align: right"] > img,
.product-detail p[style*="text-align: right"] > img,
.product-detail div[style*="text-align:right"] > img {
    margin-left: auto;
    margin-right: 0;
}
.product-detail ul,
.product-detail ol {
    list-style: none;
    padding-left: 0.25rem;
    counter-reset: item;
}
.product-detail li {
    --n: 16px;
    --ms: 13.6px;
    display: flex;
    align-items: baseline;
    gap: 0.5rem;
    counter-increment: item;
}
.product-detail li > p {
    flex: 1;
    min-width: 0;
    margin: 0;
    font-size: 1rem;
}
/* 목록 기호는 항목 첫 글자 구간의 크기에 맞춰 커지되(상한·하한 있음) 그 글자와 같은 기준선에 놓는다. */
.product-detail li::before {
    flex: none;
    box-sizing: border-box;
    min-width: 1.5rem;
    text-align: center;
    font-size: var(--ms);
    line-height: 1;
    /* 기호가 글자보다 작을 때 글자 가운데 높이에 오도록 올린다 */
    transform: translateY(calc((var(--n) - var(--ms)) * -0.17));
}
.product-detail ul > li::before {
    content: "\2022";
    width: 1.5rem;
}
.product-detail ol > li::before {
    content: counter(item) ".";
    font-weight: 600;
}
.product-detail li:has(> p > span:first-child[style*="font-size: 8px"]) { --n: 8px; --ms: 10px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 9px"]) { --n: 9px; --ms: 10px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 10px"]) { --n: 10px; --ms: 10px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 11px"]) { --n: 11px; --ms: 10px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 12px"]) { --n: 12px; --ms: 10.2px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 13px"]) { --n: 13px; --ms: 11.0px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 14px"]) { --n: 14px; --ms: 11.9px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 15px"]) { --n: 15px; --ms: 12.8px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 16px"]) { --n: 16px; --ms: 13.6px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 17px"]) { --n: 17px; --ms: 14.4px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 18px"]) { --n: 18px; --ms: 15.3px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 19px"]) { --n: 19px; --ms: 16.1px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 20px"]) { --n: 20px; --ms: 17.0px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 21px"]) { --n: 21px; --ms: 17.8px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 22px"]) { --n: 22px; --ms: 18.7px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 23px"]) { --n: 23px; --ms: 19.6px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 24px"]) { --n: 24px; --ms: 20.4px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 25px"]) { --n: 25px; --ms: 21.2px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 26px"]) { --n: 26px; --ms: 22.1px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 27px"]) { --n: 27px; --ms: 22.9px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 28px"]) { --n: 28px; --ms: 23.8px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 29px"]) { --n: 29px; --ms: 24.6px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 30px"]) { --n: 30px; --ms: 25.5px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 31px"]) { --n: 31px; --ms: 26.3px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 32px"]) { --n: 32px; --ms: 27.2px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 33px"]) { --n: 33px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 34px"]) { --n: 34px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 35px"]) { --n: 35px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 36px"]) { --n: 36px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 37px"]) { --n: 37px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 38px"]) { --n: 38px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 39px"]) { --n: 39px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 40px"]) { --n: 40px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 41px"]) { --n: 41px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 42px"]) { --n: 42px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 43px"]) { --n: 43px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 44px"]) { --n: 44px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 45px"]) { --n: 45px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 46px"]) { --n: 46px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 47px"]) { --n: 47px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 48px"]) { --n: 48px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 49px"]) { --n: 49px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 50px"]) { --n: 50px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 51px"]) { --n: 51px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 52px"]) { --n: 52px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 53px"]) { --n: 53px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 54px"]) { --n: 54px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 55px"]) { --n: 55px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 56px"]) { --n: 56px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 57px"]) { --n: 57px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 58px"]) { --n: 58px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 59px"]) { --n: 59px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 60px"]) { --n: 60px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 61px"]) { --n: 61px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 62px"]) { --n: 62px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 63px"]) { --n: 63px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 64px"]) { --n: 64px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 65px"]) { --n: 65px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 66px"]) { --n: 66px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 67px"]) { --n: 67px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 68px"]) { --n: 68px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 69px"]) { --n: 69px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 70px"]) { --n: 70px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 71px"]) { --n: 71px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 72px"]) { --n: 72px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 73px"]) { --n: 73px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 74px"]) { --n: 74px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 75px"]) { --n: 75px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 76px"]) { --n: 76px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 77px"]) { --n: 77px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 78px"]) { --n: 78px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 79px"]) { --n: 79px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 80px"]) { --n: 80px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 81px"]) { --n: 81px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 82px"]) { --n: 82px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 83px"]) { --n: 83px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 84px"]) { --n: 84px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 85px"]) { --n: 85px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 86px"]) { --n: 86px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 87px"]) { --n: 87px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 88px"]) { --n: 88px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 89px"]) { --n: 89px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 90px"]) { --n: 90px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 91px"]) { --n: 91px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 92px"]) { --n: 92px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 93px"]) { --n: 93px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 94px"]) { --n: 94px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 95px"]) { --n: 95px; --ms: 28px; }
.product-detail li:has(> p > span:first-child[style*="font-size: 96px"]) { --n: 96px; --ms: 28px; }

</style>
