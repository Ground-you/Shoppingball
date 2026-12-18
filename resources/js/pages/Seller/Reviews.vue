<script setup>
import { reactive, ref } from 'vue';
import axios from 'axios';
import SellerShell from '../../components/SellerShell.vue';
import ReviewStars from '../../components/ReviewStars.vue';

const props = defineProps({
    account: { type: Object, required: true },
    section: { type: String, default: 'reviews' },
    filter: { type: String, default: '' },
    reviews: { type: Array, default: () => [] },
    unanswered: { type: Number, default: 0 },
    stats: { type: Object, default: () => ({ count: 0, rating: 0, stars: [] }) },
    page: { type: Number, default: 1 },
    lastPage: { type: Number, default: 1 },
});

const list = reactive(props.reviews.map((review) => ({
    ...review,
    draft: review.sellerReply || '',
    editing: !review.sellerReply,
    busy: false,
    error: '',
})));
const photo = ref('');

const link = (page) => {
    const params = new URLSearchParams();
    if (props.filter) {
        params.set('filter', props.filter);
    }
    if (page > 1) {
        params.set('page', page);
    }
    return `/seller/reviews${params.toString() ? `?${params}` : ''}`;
};

const apply = (review, data) => {
    review.sellerReply = data.sellerReply;
    review.repliedAt = data.repliedAt;
    review.draft = data.sellerReply || '';
    review.editing = !data.sellerReply;
};

const failure = (error) => {
    const errors = error.response?.data?.errors || {};

    return Object.values(errors)[0]?.[0] || error.response?.data?.message || '처리하지 못했습니다. 잠시 후 다시 시도해 주세요.';
};

const save = async (review) => {
    review.error = '';

    if (!review.draft.trim()) {
        review.error = '답글 내용을 입력해 주세요.';
        return;
    }

    review.busy = true;

    try {
        const { data } = await axios.post(`/seller/reviews/${review.id}/reply`, { reply: review.draft });
        apply(review, data);
    } catch (error) {
        review.error = failure(error);
    } finally {
        review.busy = false;
    }
};

const remove = async (review) => {
    review.error = '';
    review.busy = true;

    try {
        const { data } = await axios.delete(`/seller/reviews/${review.id}/reply`);
        apply(review, data);
    } catch (error) {
        review.error = failure(error);
    } finally {
        review.busy = false;
    }
};
</script>

<template>
    <SellerShell :account="account" :section="section">
        <section class="rounded-2xl border border-neutral-200 bg-white p-6">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-[22px] font-bold">후기 관리</h1>
                <div class="flex gap-2 text-sm">
                    <a href="/seller/reviews" class="rounded-lg px-3 py-2" :class="filter === '' ? 'bg-brand font-bold text-white' : 'bg-neutral-100'">전체</a>
                    <a href="/seller/reviews?filter=unanswered" class="rounded-lg px-3 py-2" :class="filter === 'unanswered' ? 'bg-brand font-bold text-white' : 'bg-neutral-100'">
                        답글 대기 {{ unanswered }}
                    </a>
                </div>
            </div>
            <p class="mt-2 flex flex-wrap items-center gap-2 text-sm text-neutral-500">
                <span>평균</span>
                <ReviewStars :value="Number(stats.rating) || 0" size="text-sm" />
                <span>후기 {{ stats.count }}개</span>
            </p>
            <div class="mt-3 flex flex-wrap gap-2 text-sm">
                <span v-for="star in stats.stars" :key="star.star" class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-100 px-3 py-1.5 text-neutral-700">
                    <ReviewStars :value="star.star" size="text-sm" />
                    <span>{{ star.count }}</span>
                </span>
            </div>
        </section>

        <section class="mt-4 rounded-2xl border border-neutral-200 bg-white p-6">
            <p v-if="!list.length" class="text-sm text-neutral-500">
                {{ filter === 'unanswered' ? '답글을 기다리는 후기가 없습니다.' : '아직 등록된 후기가 없습니다.' }}
            </p>

            <article v-for="review in list" :key="review.id" class="border-t border-neutral-200 py-5 first:border-t-0 first:pt-0">
                <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <a :href="`/products/${review.productId}`" target="_blank" rel="noopener" class="font-bold text-brand">{{ review.productName }}</a>
                    <span class="text-neutral-400">{{ review.createdAt }}</span>
                </div>
                <div class="mt-2 flex items-center gap-2 text-sm">
                    <ReviewStars :value="review.rating" />
                    <span class="font-medium">{{ review.author }}</span>
                    <span v-if="review.option" class="text-neutral-400">· {{ review.option }}</span>
                </div>
                <p class="mt-3 whitespace-pre-line text-sm leading-6">{{ review.content }}</p>
                <div v-if="review.photos.length" class="mt-3 flex flex-wrap gap-2">
                    <button v-for="url in review.photos" :key="url" type="button" @click="photo = url">
                        <img :src="url" alt="후기 사진" class="h-24 w-24 rounded-lg object-cover">
                    </button>
                </div>

                <div class="mt-3 rounded-xl bg-neutral-50 p-4 text-sm">
                    <template v-if="review.sellerReply && !review.editing">
                        <p class="font-bold">내 답글 <span class="ml-1 text-xs font-normal text-neutral-400">{{ review.repliedAt }}</span></p>
                        <p class="mt-1 whitespace-pre-line leading-6 text-neutral-700">{{ review.sellerReply }}</p>
                        <div class="mt-3 flex gap-3 text-xs">
                            <button type="button" class="text-neutral-500 underline" @click="review.editing = true">수정</button>
                            <button type="button" class="text-neutral-500 underline" :disabled="review.busy" @click="remove(review)">삭제</button>
                        </div>
                    </template>
                    <form v-else class="space-y-2" @submit.prevent="save(review)">
                        <textarea v-model="review.draft" rows="3" maxlength="1000" placeholder="구매자에게 답글을 남겨 주세요." class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 outline-none focus:border-brand"></textarea>
                        <div class="flex items-center gap-2">
                            <button type="submit" :disabled="review.busy" class="h-10 rounded-lg bg-brand px-4 font-bold text-white disabled:opacity-60">
                                {{ review.sellerReply ? '답글 수정' : '답글 등록' }}
                            </button>
                            <button v-if="review.sellerReply" type="button" class="h-10 rounded-lg border border-neutral-300 px-4" @click="review.draft = review.sellerReply; review.editing = false; review.error = ''">취소</button>
                        </div>
                    </form>
                    <p v-if="review.error" class="mt-2 text-xs text-brand">{{ review.error }}</p>
                </div>
            </article>

            <nav v-if="lastPage > 1" class="mt-4 flex items-center justify-center gap-4 border-t border-neutral-200 pt-4 text-sm">
                <a v-if="page > 1" :href="link(page - 1)" class="font-bold text-brand">이전</a>
                <span class="text-neutral-500">{{ page }} / {{ lastPage }}</span>
                <a v-if="page < lastPage" :href="link(page + 1)" class="font-bold text-brand">다음</a>
            </nav>
        </section>

        <div v-if="photo" class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4" @click.self="photo = ''">
            <button type="button" class="absolute top-4 right-4 text-3xl text-white" @click="photo = ''">×</button>
            <img :src="photo" alt="후기 사진" class="max-h-[90vh] max-w-full object-contain">
        </div>
    </SellerShell>
</template>
