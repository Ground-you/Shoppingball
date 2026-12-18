<script setup>
import { computed, nextTick, reactive, ref } from 'vue';
import axios from 'axios';
import StoreHeader from '../components/StoreHeader.vue';
import ReviewStars from '../components/ReviewStars.vue';

const props = defineProps({
    shortcuts: { type: Array, default: () => [] },
    buyer: { type: Object, required: true },
    orders: { type: Array, default: () => [] },
    addresses: { type: Array, default: () => [] },
    paymentMethods: { type: Array, default: () => [] },
});

const profile = reactive({
    buyer_name: props.buyer.name,
    nickname: props.buyer.nickname || '',
    email: props.buyer.email,
    phone: props.buyer.phone || '',
    birth_date: props.buyer.birthDate || '',
});
const passwordForm = reactive({ current_password: '', password: '', password_confirmation: '' });
const verifyCode = ref('');
const photoUrl = ref(props.buyer.photo || '');
const verifyNotice = ref('');
const accountMessage = ref('');
const profileError = ref('');
const profileSaved = ref(false);

const popup = ref(null);
const editingAddress = ref(null);
const editingPayment = ref(null);
const deleting = ref(null);
const formError = ref('');
const withdrawPassword = ref('');

const emptyAddress = () => ({
    address_name: '',
    recipient_name: '',
    recipient_phone: '',
    postal_code: '',
    address_line1: '',
    address_line2: '',
    entrance_note: '',
    is_default: false,
});

const emptyPayment = () => ({
    method_type: 'CARD',
    alias: '',
    provider_name: '',
    number_last4: '',
    is_default: false,
});

const addressForm = reactive(emptyAddress());
const postcodeBox = ref(null);
const postcodeOpen = ref(false);

const openPostcode = async () => {
    formError.value = '';

    if (!window.daum?.Postcode) {
        formError.value = '우편번호 찾기를 불러오지 못했습니다. 네트워크를 확인해 주세요.';
        return;
    }

    postcodeOpen.value = true;
    await nextTick();
    postcodeBox.value.innerHTML = '';

    new window.daum.Postcode({
        width: '100%',
        height: '420px',
        oncomplete(data) {
            addressForm.postal_code = data.zonecode;
            addressForm.address_line1 = data.userSelectedType === 'R' ? data.roadAddress : data.jibunAddress;
            postcodeOpen.value = false;
        },
    }).embed(postcodeBox.value);
};
const paymentForm = reactive(emptyPayment());

const won = (value) => `${Number(value).toLocaleString('ko-KR')}원`;
const orderHeading = (value) => {
    const [date] = String(value || '').split(' ');
    const [year, month, day] = date.split('-');

    if (!year || !month || !day) {
        return '주문';
    }

    return `${year}. ${Number(month)}. ${Number(day)} 주문`;
};
const statusTone = (name) => {
    if (name?.includes('상품도착') || name?.includes('구매확정')) {
        return 'text-emerald-600';
    }

    if (name?.includes('취소') || name === '환불완료') {
        return 'text-neutral-400';
    }

    if (name?.includes('요청') || name?.includes('수거')) {
        return 'text-brand';
    }

    return 'text-ink';
};
const claimForms = reactive({});
const claimPanel = ref(null);
const claimError = ref('');
const claimOrder = ref(null);
const claimType = ref('');
const claimReason = ref('');
const claimSkuId = ref('');
const claimItemId = ref('');
const claimItem = computed(() => claimOrder.value?.items?.find((item) => item.id === claimItemId.value) || claimOrder.value?.items?.[0] || null);
const firstAvailableOption = (item) => item?.exchangeOptions?.find((option) => !option.stopped && !option.soldOut)?.id || '';
const changeClaimItem = () => {
    claimSkuId.value = firstAvailableOption(claimItem.value);
};

props.orders.forEach((order) => {
    claimForms[order.id] = {
        reason: '',
        order_item_id: order.items[0]?.id || '',
        quantity: order.items[0]?.quantity || 1,
    };
});

const openClaim = (order) => {
    claimError.value = '';
    claimPanel.value = claimPanel.value?.id === order.id ? null : { id: order.id, type: 'cancel' };
};

const openReasonPopup = (order, type) => {
    claimOrder.value = order;
    claimType.value = type;
    claimReason.value = '';
    claimItemId.value = order.items[0]?.id || '';
    claimSkuId.value = firstAvailableOption(order.items[0]);
    formError.value = '';
    popup.value = 'claim';
};

const trackOrder = (order) => {
    if (order.tracking?.url) {
        window.open(order.tracking.url, '_blank', 'noopener');
    }
};

const sendClaim = async (order) => {
    claimError.value = '';
    const form = claimForms[order.id];

    try {
        const { data } = await axios.post(`/orders/${order.id}/cancel`, {
            reason_detail: form.reason,
        });
        window.location.href = data.redirect;
    } catch (error) {
        const errors = error.response?.data?.errors || {};
        claimError.value = Object.values(errors)[0]?.[0] || error.response?.data?.message || '요청에 실패했습니다.';
    }
};

const sendReasonPopup = async () => {
    formError.value = '';
    const reason = claimReason.value.trim();

    if (reason.length < 5) {
        formError.value = '사유는 5자 이상 입력해 주세요.';
        return;
    }

    const order = claimOrder.value;

    try {
        const payload = claimType.value === 'exchange'
            ? {
                order_item_id: claimItem.value?.id,
                exchange_product_sku_id: claimSkuId.value,
                quantity: claimItem.value?.quantity || 1,
                reason_detail: reason,
            }
            : { reason_detail: reason };
        const url = claimType.value === 'exchange' ? `/orders/${order.id}/exchange` : `/orders/${order.id}/return`;
        const { data } = await axios.post(url, payload);
        window.location.href = data.redirect;
    } catch (error) {
        formError.value = firstError(error) || error.response?.data?.message || '요청에 실패했습니다.';
    }
};

const REVIEW_MAX_PHOTOS = 3;
const reviewItem = ref(null);
const reviewBusy = ref(false);
const reviewForm = reactive({ rating: 0, content: '', keep: [], files: [], previews: [] });
const reviewPhotoCount = computed(() => reviewForm.keep.length + reviewForm.files.length);

const resetReviewPhotos = () => {
    reviewForm.previews.forEach((url) => URL.revokeObjectURL(url));
    reviewForm.previews = [];
    reviewForm.files = [];
};

const openReview = (item) => {
    resetReviewPhotos();
    reviewItem.value = item;
    reviewForm.rating = item.review?.rating || 0;
    reviewForm.content = item.review?.content || '';
    reviewForm.keep = [...(item.review?.photos || [])];
    formError.value = '';
    popup.value = 'review';
};

const openReviewDelete = (item) => {
    reviewItem.value = item;
    formError.value = '';
    popup.value = 'review-delete';
};

const addReviewFiles = (event) => {
    const picked = Array.from(event.target.files || []);
    event.target.value = '';
    formError.value = '';

    picked.forEach((file) => {
        if (reviewPhotoCount.value >= REVIEW_MAX_PHOTOS) {
            formError.value = `사진은 최대 ${REVIEW_MAX_PHOTOS}장까지 올릴 수 있습니다.`;
        } else if (!/^image\/(jpeg|png|webp|gif)$/.test(file.type)) {
            formError.value = '사진은 jpg, png, webp, gif 파일만 올릴 수 있습니다.';
        } else if (file.size > 5 * 1024 * 1024) {
            formError.value = '사진 한 장은 5MB 이하여야 합니다.';
        } else {
            reviewForm.files.push(file);
            reviewForm.previews.push(URL.createObjectURL(file));
        }
    });
};

const removeKeptPhoto = (url) => {
    reviewForm.keep = reviewForm.keep.filter((kept) => kept !== url);
};

const removeNewPhoto = (index) => {
    URL.revokeObjectURL(reviewForm.previews[index]);
    reviewForm.previews.splice(index, 1);
    reviewForm.files.splice(index, 1);
};

const sendReview = async () => {
    formError.value = '';

    if (!reviewForm.rating) {
        formError.value = '별점을 선택해 주세요.';
        return;
    }

    if (reviewForm.content.trim().length < 10) {
        formError.value = '후기는 10자 이상 입력해 주세요.';
        return;
    }

    const editing = Boolean(reviewItem.value?.review);
    const body = new FormData();
    body.append('rating', reviewForm.rating);
    body.append('content', reviewForm.content.trim());
    reviewForm.files.forEach((file) => body.append('photos[]', file));
    reviewForm.keep.forEach((url) => body.append('keep_photos[]', url));

    reviewBusy.value = true;

    try {
        const url = editing ? `/reviews/${reviewItem.value.review.id}` : `/order-items/${reviewItem.value.id}/review`;
        const { data } = await axios.post(url, body);
        window.location.href = data.redirect;
    } catch (error) {
        formError.value = firstError(error) || error.response?.data?.message || '후기를 저장하지 못했습니다.';
    } finally {
        reviewBusy.value = false;
    }
};

const removeReview = async () => {
    reviewBusy.value = true;

    try {
        const { data } = await axios.delete(`/reviews/${reviewItem.value.review.id}`);
        window.location.href = data.redirect;
    } catch (error) {
        formError.value = firstError(error) || error.response?.data?.message || '후기를 삭제하지 못했습니다.';
    } finally {
        reviewBusy.value = false;
    }
};

const removeOrder = async () => {
    await axios.delete(`/orders/${deleting.value.id}`);
    window.location.reload();
};

const closePopup = () => {
    popup.value = null;
    formError.value = '';
    deleting.value = null;
    resetReviewPhotos();
    postcodeOpen.value = false;
};

const openAddress = (address = null) => {
    editingAddress.value = address;
    Object.assign(addressForm, address ? { ...address } : emptyAddress());
    formError.value = '';
    popup.value = 'address';
};

const openPayment = (method = null) => {
    editingPayment.value = method;
    Object.assign(paymentForm, method ? { ...method } : emptyPayment());
    formError.value = '';
    popup.value = 'payment';
};

const saveProfile = async () => {
    profileError.value = '';
    profileSaved.value = false;

    try {
        await axios.patch('/mypage', profile);
        profileSaved.value = true;
        window.location.reload();
    } catch (error) {
        const errors = error.response?.data?.errors || {};
        profileError.value = errors.buyer_name?.[0] || errors.email?.[0] || errors.nickname?.[0] || '정보를 저장하지 못했습니다.';
    }
};

const phoneChanged = computed(() => profile.phone !== (props.buyer.phone || ''));
const emailChanged = computed(() => profile.email !== (props.buyer.email || ''));

const openPassword = () => {
    passwordForm.current_password = '';
    passwordForm.password = '';
    passwordForm.password_confirmation = '';
    formError.value = '';
    popup.value = 'password';
};

const changePassword = async () => {
    formError.value = '';
    try {
        const { data } = await axios.post('/mypage/password', passwordForm);
        accountMessage.value = data.message;
        closePopup();
    } catch (error) {
        formError.value = error.response?.data?.message || Object.values(error.response?.data?.errors || {})[0]?.[0] || '비밀번호를 바꾸지 못했습니다.';
    }
};

const startVerify = async (kind) => {
    accountMessage.value = '';
    formError.value = '';
    verifyCode.value = '';
    verifyNotice.value = '';

    if (kind === 'phone' && phoneChanged.value) {
        accountMessage.value = '바꾼 휴대폰 번호를 먼저 저장해 주세요.';
        return;
    }

    if (kind === 'email' && emailChanged.value) {
        accountMessage.value = '바꾼 이메일을 먼저 저장해 주세요.';
        return;
    }

    try {
        const { data } = await axios.post(kind === 'phone' ? '/mypage/phone-code' : '/mypage/email-code');
        verifyNotice.value = data.message;
        popup.value = kind === 'phone' ? 'phone-verify' : 'email-verify';
    } catch (error) {
        accountMessage.value = error.response?.data?.message || '인증번호를 보내지 못했습니다.';
    }
};

const confirmCode = async (url) => {
    formError.value = '';
    try {
        await axios.post(url, { code: verifyCode.value });
        window.location.reload();
    } catch (error) {
        formError.value = error.response?.data?.message || Object.values(error.response?.data?.errors || {})[0]?.[0] || '인증에 실패했습니다.';
    }
};
const uploadPhoto = async (event) => {
    const file = event.target.files?.[0];
    if (!file) return;
    const body = new FormData();
    body.append('photo', file);
    const { data } = await axios.post('/mypage/photo', body);
    photoUrl.value = data.photo;
};

const saveAddress = async () => {
    formError.value = '';

    try {
        if (editingAddress.value) {
            await axios.patch(`/mypage/addresses/${editingAddress.value.id}`, addressForm);
        } else {
            await axios.post('/mypage/addresses', addressForm);
        }
        window.location.reload();
    } catch (error) {
        formError.value = firstError(error) || '배송지를 저장하지 못했습니다.';
    }
};

const savePayment = async () => {
    formError.value = '';

    try {
        if (editingPayment.value) {
            await axios.patch(`/mypage/payment-methods/${editingPayment.value.id}`, paymentForm);
        } else {
            await axios.post('/mypage/payment-methods', paymentForm);
        }
        window.location.reload();
    } catch (error) {
        formError.value = firstError(error) || '결제 수단을 저장하지 못했습니다.';
    }
};

const setDefaultAddress = async (address) => {
    await axios.patch(`/mypage/addresses/${address.id}/default`);
    window.location.reload();
};

const removeAddress = async () => {
    await axios.delete(`/mypage/addresses/${deleting.value.id}`);
    window.location.reload();
};

const removePayment = async () => {
    await axios.delete(`/mypage/payment-methods/${deleting.value.id}`);
    window.location.reload();
};

const withdraw = async () => {
    formError.value = '';

    try {
        const { data } = await axios.post('/withdraw', { password: withdrawPassword.value });
        window.location.href = data.redirect;
    } catch (error) {
        formError.value = error.response?.data?.message || firstError(error) || '탈퇴에 실패했습니다.';
    }
};

const firstError = (error) => {
    const errors = error.response?.data?.errors || {};
    const first = Object.values(errors)[0];
    return first?.[0] || '';
};
</script>

<template>
    <div class="min-h-screen bg-neutral-100 text-ink">
        <StoreHeader :shortcuts="shortcuts" :buyer="buyer" />

        <main class="mx-auto max-w-[1160px] space-y-4 px-5 py-8">
            <section class="rounded-2xl bg-white px-6 py-5">
                <div class="flex items-center gap-4 pl-[7px]">
                    <label class="group relative h-16 w-16 shrink-0 cursor-pointer overflow-hidden rounded-full bg-neutral-200">
                        <img v-if="photoUrl" :src="photoUrl" alt="" class="h-full w-full object-cover">
                        <span v-else class="grid h-full w-full place-items-center text-xl font-bold text-neutral-400">{{ (buyer.nickname || buyer.name || '?').slice(0, 1) }}</span>
                        <span class="absolute inset-0 hidden items-center justify-center bg-black/50 px-1 text-center text-[11px] font-bold leading-tight text-white group-hover:flex">프로필변경</span>
                        <input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" @change="uploadPhoto">
                    </label>
                    <div>
                        <p class="text-sm text-neutral-500">마이쇼핑</p>
                        <h1 class="mt-1 text-2xl font-bold">{{ buyer.nickname || buyer.name }}님</h1>
                        <p class="mt-1 text-sm text-neutral-500">{{ buyer.loginId }}</p>
                    </div>
                </div>

                <div class="mt-6 grid gap-6 border-t border-neutral-300 pt-6 lg:grid-cols-[1.5fr_2.5fr]">
                    <div class="flex h-full flex-col pl-[7px]">
                    <h2 class="text-lg font-bold">내 정보 수정</h2>
                    <p v-if="profileError" class="mt-3 text-sm text-brand">{{ profileError }}</p>
                    <form class="mt-3 flex flex-col gap-3" @submit.prevent="saveProfile">
                        <label class="text-sm">
                            <span class="block font-medium leading-5">이름</span>
                            <input v-model="profile.buyer_name" type="text" class="h-8 w-full bg-transparent px-1 outline-none">
                        </label>
                        <label class="text-sm">
                            <span class="block font-medium leading-5">닉네임</span>
                            <input v-model="profile.nickname" type="text" maxlength="10" class="h-8 w-full bg-transparent px-1 outline-none">
                        </label>
                        <div class="text-sm">
                            <span class="block font-medium leading-5">이메일</span>
                            <div class="flex items-center">
                                <input v-model="profile.email" type="email" class="h-8 min-w-0 flex-1 bg-transparent px-1 outline-none">
                                <button v-if="buyer.emailVerified && !emailChanged" type="button" class="shrink-0 px-1 text-neutral-400" disabled>인증됨</button>
                                <button v-else type="button" class="shrink-0 px-1 font-bold text-brand" @click="startVerify('email')">이메일 인증</button>
                            </div>
                        </div>
                        <div class="text-sm">
                            <span class="block font-medium leading-5">휴대폰</span>
                            <div class="flex items-center">
                                <input v-model="profile.phone" type="tel" class="h-8 min-w-0 flex-1 bg-transparent px-1 outline-none">
                                <button v-if="buyer.phoneVerified && !phoneChanged" type="button" class="shrink-0 px-1 text-neutral-400" disabled>인증됨</button>
                                <button v-else type="button" class="shrink-0 px-1 font-bold text-brand" @click="startVerify('phone')">휴대폰 인증</button>
                            </div>
                        </div>
                        <label class="text-sm">
                            <span class="block font-medium leading-5">생년월일</span>
                            <input v-model="profile.birth_date" type="date" class="h-8 w-full bg-transparent px-1 outline-none">
                        </label>
                        <div class="pt-3">
                            <button type="submit" class="px-1 text-sm font-bold text-brand">저장</button>
                        </div>
                    </form>
                    <div class="mt-auto px-1 pt-6 text-sm">
                        <button type="button" class="font-bold text-brand" @click="openPassword">비밀번호 변경</button>
                        <p v-if="accountMessage" class="mt-2 text-brand">{{ accountMessage }}</p>
                    </div>
                    </div>

                <div class="pl-[7px] lg:border-l lg:border-neutral-300 lg:pl-[calc(2rem+7px)]">
                    <div class="flex items-center justify-between">
                        <h2 class="text-lg font-bold">배송지</h2>
                        <button type="button" class="text-sm font-bold text-brand" @click="openAddress()">배송지 추가</button>
                    </div>
                    <p v-if="addresses.length === 0" class="py-6 text-sm text-neutral-500">등록된 배송지가 없습니다.</p>
                    <div
                        class="mt-3"
                        :class="addresses.length >= 5 ? 'max-h-80 overflow-y-auto overscroll-contain pr-2' : ''"
                    >
                        <article v-for="address in addresses" :key="address.id" class="flex items-start justify-between border-t border-neutral-300 py-3 text-sm">
                            <div>
                                <p class="font-medium">{{ address.recipient_name }} <span v-if="address.is_default" class="ml-1 text-xs text-brand">기본</span></p>
                                <p class="text-neutral-500">{{ address.recipient_phone }}</p>
                                <p class="text-neutral-600">({{ address.postal_code }}) {{ address.address_line1 }} {{ address.address_line2 }}</p>
                            </div>
                            <div class="flex shrink-0 gap-3 text-neutral-500">
                                <button v-if="!address.is_default" type="button" class="font-medium text-brand" @click="setDefaultAddress(address)">기본 배송지로 설정</button>
                                <button type="button" @click="openAddress(address)">수정</button>
                                <button type="button" @click="deleting = address; popup = 'address-delete'">삭제</button>
                            </div>
                        </article>
                    </div>
                </div>
                </div>
            </section>

            <section class="rounded-2xl bg-white py-5 pr-6 pl-[calc(1.5rem+7px)]">
                <h2 class="text-lg font-bold">주문내역</h2>
                <p v-if="orders.length === 0" class="py-8 text-center text-sm text-neutral-500">아직 주문 내역이 없습니다.</p>
                <article v-for="order in orders" :key="order.id" class="mt-4 rounded-2xl border border-neutral-200 p-4">
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <p class="text-[22px] font-extrabold leading-none" :class="statusTone(order.statusName)">{{ order.statusName }}</p>
                            <p v-if="order.claimNote" class="mt-1 text-sm text-neutral-500">{{ order.claimNote }}</p>
                            <p v-if="order.refundAmount" class="mt-1 text-sm font-medium">환불 {{ won(order.refundAmount) }} · {{ order.paymentStatus }}</p>
                            <p v-else class="mt-1 text-sm text-neutral-500">{{ order.paymentStatus }}</p>
                            <p v-if="order.tracking?.number" class="mt-1 text-sm text-neutral-500">{{ order.tracking.carrier }} {{ order.tracking.number }}</p>
                        </div>
                        <div class="text-right leading-tight">
                            <p class="text-sm font-medium text-brand">{{ order.orderNumber }}</p>
                            <p class="mt-0.5 text-sm text-neutral-500">{{ orderHeading(order.orderedAt) }}</p>
                        </div>
                    </div>
                    <div class="mt-4 flex flex-col gap-4 border-t border-neutral-100 pt-4 sm:flex-row sm:items-center">
                        <div class="min-w-0 flex-1">
                            <div v-for="item in order.items" :key="item.id" class="mt-4 first:mt-0">
                                <component :is="item.productId ? 'a' : 'div'" :href="item.productId ? `/products/${item.productId}` : null" class="flex items-center gap-4">
                                    <img v-if="item.image" :src="item.image" alt="" class="h-28 w-28 shrink-0 rounded-xl object-cover">
                                    <div v-else class="h-28 w-28 shrink-0 rounded-xl bg-neutral-100"></div>
                                    <div class="min-w-0">
                                        <p class="line-clamp-2 text-base font-semibold">{{ item.name }}</p>
                                        <p class="mt-1 text-sm text-neutral-500">{{ item.option }}</p>
                                        <p class="mt-2 text-sm font-medium">{{ won(item.amount) }} · {{ item.quantity }}개</p>
                                    </div>
                                </component>
                                <div v-if="item.canReview || item.review" class="mt-3 sm:pl-32">
                                    <div v-if="item.review" class="rounded-lg bg-neutral-50 px-3 py-2 text-sm">
                                        <div class="flex items-center justify-between gap-2">
                                            <ReviewStars :value="item.review.rating" />
                                            <span class="shrink-0 text-xs">
                                                <button type="button" class="text-neutral-500 underline" @click="openReview(item)">수정</button>
                                                <button type="button" class="ml-3 text-neutral-500 underline" @click="openReviewDelete(item)">삭제</button>
                                            </span>
                                        </div>
                                        <p class="mt-1 line-clamp-2 whitespace-pre-line">{{ item.review.content }}</p>
                                        <p v-if="item.review.sellerReply" class="mt-1 text-xs font-medium text-brand">판매자 답글이 달렸어요</p>
                                    </div>
                                    <button v-else type="button" class="h-9 rounded-lg border border-brand px-4 text-sm font-medium text-brand" @click="openReview(item)">후기 작성</button>
                                </div>
                            </div>
                        </div>
                        <div class="flex w-full shrink-0 flex-col gap-2 sm:w-36">
                            <a :href="`/orders/${order.id}`" class="grid h-10 place-items-center rounded-lg border border-brand text-sm font-medium text-brand">주문 상세</a>
                            <button v-if="order.tracking?.url" type="button" class="h-10 rounded-lg border border-neutral-300 text-sm font-medium" @click="trackOrder(order)">배송 조회</button>
                            <button v-if="order.canDelete" type="button" class="h-10 rounded-lg border border-neutral-300 text-sm font-medium" @click="deleting = order; popup = 'order-delete'">주문내역 삭제</button>
                        </div>
                    </div>
                    <div v-if="claimPanel?.id === order.id" class="mt-4 space-y-2 border-t border-neutral-100 pt-4">
                        <input v-model="claimForms[order.id].reason" type="text" placeholder="취소 사유" class="h-10 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                        <button type="button" class="h-10 rounded-lg bg-brand px-4 text-sm font-bold text-white" @click="sendClaim(order)">취소 요청하기</button>
                        <p v-if="claimError" class="text-xs text-brand">{{ claimError }}</p>
                    </div>
                </article>
            </section>

            <section class="rounded-2xl bg-white py-5 pr-6 pl-[calc(1.5rem+7px)]">
                <div class="flex items-center justify-between">
                    <h2 class="text-lg font-bold">결제 수단</h2>
                    <button type="button" class="text-sm font-bold text-brand" @click="openPayment()">결제 수단 추가</button>
                </div>
                <p v-if="paymentMethods.length === 0" class="py-6 text-sm text-neutral-500">등록된 결제 수단이 없습니다.</p>
                <article v-for="method in paymentMethods" :key="method.id" class="mt-3 flex items-start justify-between border-t border-neutral-300 pt-3 text-sm">
                    <div>
                        <p class="font-medium">{{ method.alias }} <span v-if="method.is_default" class="ml-1 text-xs text-brand">기본</span></p>
                        <p class="text-neutral-500">{{ method.method_type === 'CARD' ? '카드' : '계좌' }} · {{ method.provider_name }} · {{ method.number_last4 }}</p>
                    </div>
                    <div class="flex gap-3 text-neutral-500">
                        <button type="button" @click="openPayment(method)">변경</button>
                        <button type="button" @click="deleting = method; popup = 'payment-delete'">삭제</button>
                    </div>
                </article>
            </section>

            <section class="rounded-2xl bg-white py-5 pr-6 pl-[calc(1.5rem+7px)]">
                <button type="button" class="text-sm text-neutral-500 underline" @click="popup = 'withdraw'; withdrawPassword = ''; formError = ''">회원탈퇴</button>
            </section>
        </main>

        <div v-if="popup" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4" @click.self="closePopup">
            <section class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
                <div class="flex items-center justify-between">
                    <h2 class="text-lg font-bold">
                        {{ popup === 'address' ? (editingAddress ? '배송지 수정' : '배송지 추가') : '' }}
                        {{ popup === 'payment' ? (editingPayment ? '결제 수단 변경' : '결제 수단 추가') : '' }}
                        {{ popup === 'address-delete' ? '배송지 삭제' : '' }}
                        {{ popup === 'payment-delete' ? '결제 수단 삭제' : '' }}
                        {{ popup === 'order-delete' ? '주문내역 삭제' : '' }}
                        {{ popup === 'review' ? (reviewItem?.review ? '후기 수정' : '후기 작성') : '' }}
                        {{ popup === 'review-delete' ? '후기 삭제' : '' }}
                        {{ popup === 'claim' ? (claimType === 'exchange' ? '교환 요청' : '환불 요청') : '' }}
                        {{ popup === 'withdraw' ? '회원탈퇴' : '' }}
                        {{ popup === 'password' ? '비밀번호 변경' : '' }}
                        {{ popup === 'phone-verify' ? '휴대폰 인증' : '' }}
                        {{ popup === 'email-verify' ? '이메일 인증' : '' }}
                    </h2>
                    <button type="button" class="text-xl text-neutral-400" @click="closePopup">×</button>
                </div>
                <p v-if="formError" class="mt-3 text-sm text-brand">{{ formError }}</p>

                <form v-if="popup === 'address'" class="mt-5 space-y-3" @submit.prevent="saveAddress">
                    <input v-model="addressForm.address_name" type="text" placeholder="배송지 이름" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <input v-model="addressForm.recipient_name" type="text" placeholder="받는 사람" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <input v-model="addressForm.recipient_phone" type="tel" placeholder="연락처" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <div class="flex gap-2">
                        <input v-model="addressForm.postal_code" type="text" readonly placeholder="우편번호" class="h-11 min-w-0 flex-1 rounded-lg border border-neutral-300 bg-neutral-50 px-3 text-sm outline-none">
                        <button type="button" class="h-11 shrink-0 rounded-lg border border-brand px-3 text-sm font-bold text-brand" @click="openPostcode">우편번호 찾기</button>
                    </div>
                    <input v-model="addressForm.address_line1" type="text" placeholder="주소" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <input v-model="addressForm.address_line2" type="text" placeholder="상세주소" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <input v-model="addressForm.entrance_note" type="text" placeholder="공동현관 출입 방법" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <label class="flex items-center gap-2 text-sm"><input v-model="addressForm.is_default" type="checkbox" class="accent-brand">기본 배송지로 설정</label>
                    <button type="submit" class="h-11 w-full rounded-lg bg-brand text-sm font-bold text-white">저장</button>
                </form>

                <form v-else-if="popup === 'payment'" class="mt-5 space-y-3" @submit.prevent="savePayment">
                    <select v-model="paymentForm.method_type" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                        <option value="CARD">카드</option>
                        <option value="ACCOUNT">계좌</option>
                    </select>
                    <input v-model="paymentForm.alias" type="text" placeholder="별칭" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <input v-model="paymentForm.provider_name" type="text" placeholder="카드사 또는 은행" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <input v-model="paymentForm.number_last4" type="text" maxlength="4" placeholder="끝 4자리" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <label class="flex items-center gap-2 text-sm"><input v-model="paymentForm.is_default" type="checkbox" class="accent-brand">기본 결제 수단으로 설정</label>
                    <button type="submit" class="h-11 w-full rounded-lg bg-brand text-sm font-bold text-white">저장</button>
                </form>

                <form v-else-if="popup === 'review'" class="mt-5 space-y-3" @submit.prevent="sendReview">
                    <p class="text-sm text-neutral-600">{{ reviewItem?.name }}<span v-if="reviewItem?.option"> · {{ reviewItem.option }}</span></p>
                    <div class="flex items-center gap-1" role="radiogroup" aria-label="별점">
                        <button
                            v-for="n in 5"
                            :key="n"
                            type="button"
                            class="text-3xl leading-none"
                            :class="n <= reviewForm.rating ? 'text-amber-500' : 'text-neutral-300'"
                            :aria-label="`${n}점`"
                            @click="reviewForm.rating = n"
                        >★</button>
                        <span class="ml-2 text-sm text-neutral-500">{{ reviewForm.rating ? `${reviewForm.rating}점` : '별점을 선택해 주세요' }}</span>
                    </div>
                    <textarea v-model="reviewForm.content" rows="5" maxlength="1000" placeholder="상품은 어떠셨나요? (10자 이상)" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm outline-none focus:border-brand"></textarea>
                    <p class="-mt-2 text-right text-xs text-neutral-400">{{ reviewForm.content.length }}/1000</p>
                    <div class="flex flex-wrap gap-2">
                        <div v-for="url in reviewForm.keep" :key="url" class="relative">
                            <img :src="url" alt="" class="h-20 w-20 rounded-lg object-cover">
                            <button type="button" class="absolute -top-1.5 -right-1.5 h-5 w-5 rounded-full bg-black/70 text-xs text-white" aria-label="사진 삭제" @click="removeKeptPhoto(url)">×</button>
                        </div>
                        <div v-for="(url, index) in reviewForm.previews" :key="url" class="relative">
                            <img :src="url" alt="" class="h-20 w-20 rounded-lg object-cover">
                            <button type="button" class="absolute -top-1.5 -right-1.5 h-5 w-5 rounded-full bg-black/70 text-xs text-white" aria-label="사진 삭제" @click="removeNewPhoto(index)">×</button>
                        </div>
                        <label v-if="reviewPhotoCount < REVIEW_MAX_PHOTOS" class="grid h-20 w-20 cursor-pointer place-items-center rounded-lg border border-dashed border-neutral-300 text-center text-xs text-neutral-500">
                            <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple class="hidden" @change="addReviewFiles">
                            <span>+ 사진<br>{{ reviewPhotoCount }}/{{ REVIEW_MAX_PHOTOS }}</span>
                        </label>
                    </div>
                    <p v-if="reviewItem?.review?.sellerReply" class="rounded-lg bg-neutral-50 px-3 py-2 text-sm">
                        <span class="font-bold">판매자 답글</span><br>
                        <span class="whitespace-pre-line">{{ reviewItem.review.sellerReply }}</span>
                    </p>
                    <button type="submit" :disabled="reviewBusy" class="h-11 w-full rounded-lg bg-brand text-sm font-bold text-white disabled:opacity-60">
                        {{ reviewItem?.review ? '수정하기' : '등록하기' }}
                    </button>
                </form>

                <div v-else-if="popup === 'review-delete'" class="mt-5">
                    <p class="text-sm text-neutral-600">이 후기를 삭제합니다. 삭제하면 되돌릴 수 없고, 같은 상품에 다시 후기를 쓸 수 있어요.</p>
                    <div class="mt-5 flex gap-2">
                        <button type="button" class="h-11 flex-1 rounded-lg border border-neutral-300 text-sm" @click="closePopup">취소</button>
                        <button type="button" :disabled="reviewBusy" class="h-11 flex-1 rounded-lg bg-brand text-sm font-bold text-white disabled:opacity-60" @click="removeReview">삭제</button>
                    </div>
                </div>

                <form v-else-if="popup === 'claim'" class="mt-5 space-y-3" @submit.prevent="sendReasonPopup">
                    <p class="text-sm text-neutral-600">{{ claimType === 'exchange' ? claimItem?.name : claimOrder?.items?.[0]?.name }}<span v-if="claimType !== 'exchange' && claimOrder?.items?.length > 1"> 외 {{ claimOrder.items.length - 1 }}건</span> 사유를 5자 이상 입력해 주세요.</p>
                    <select v-if="claimType === 'exchange' && claimOrder?.items?.length > 1" v-model="claimItemId" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand" @change="changeClaimItem">
                        <option v-for="item in claimOrder.items" :key="item.id" :value="item.id">{{ item.name }} · {{ item.option }} ({{ item.quantity }}개)</option>
                    </select>
                    <select v-if="claimType === 'exchange'" v-model="claimSkuId" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                        <option value="" disabled>교환할 옵션</option>
                        <option v-for="option in claimItem?.exchangeOptions || []" :key="option.id" :value="option.id" :disabled="option.stopped">
                            {{ option.name }} · {{ option.stopped ? '판매 중단' : option.soldOut ? '품절 (재입고 후 교환)' : `재고 ${option.stock}` }}
                        </option>
                    </select>
                    <p v-if="claimType === 'exchange' && (claimItem?.exchangeOptions || []).some((option) => option.id === claimSkuId && option.soldOut)" class="rounded-lg bg-neutral-100 px-3 py-2 text-xs text-neutral-600">
                        선택한 옵션은 현재 품절입니다. 요청은 접수되지만, 판매자가 재고를 채워 승인해야 교환이 진행됩니다. 원하지 않으면 환불을 요청할 수 있어요.
                    </p>
                    <textarea v-model="claimReason" rows="4" maxlength="500" placeholder="사유 (5자 이상)" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm outline-none focus:border-brand"></textarea>
                    <button type="submit" class="h-11 w-full rounded-lg bg-brand text-sm font-bold text-white">{{ claimType === 'exchange' ? '교환 요청하기' : '환불 요청하기' }}</button>
                </form>

                <div v-else-if="popup === 'order-delete'" class="mt-5">
                    <p class="text-sm text-neutral-600">이 주문을 내 주문내역에서 삭제합니다. 판매자의 주문 기록은 남습니다.</p>
                    <div class="mt-5 flex gap-2">
                        <button type="button" class="h-11 flex-1 rounded-lg border border-neutral-300 text-sm" @click="closePopup">취소</button>
                        <button type="button" class="h-11 flex-1 rounded-lg bg-brand text-sm font-bold text-white" @click="removeOrder">삭제</button>
                    </div>
                </div>

                <div v-else-if="popup === 'address-delete' || popup === 'payment-delete'" class="mt-5">
                    <p class="text-sm text-neutral-600">삭제하면 목록에서 바로 사라집니다.</p>
                    <div class="mt-5 flex gap-2">
                        <button type="button" class="h-11 flex-1 rounded-lg border border-neutral-300 text-sm" @click="closePopup">취소</button>
                        <button type="button" class="h-11 flex-1 rounded-lg bg-brand text-sm font-bold text-white" @click="popup === 'address-delete' ? removeAddress() : removePayment()">삭제</button>
                    </div>
                </div>

                <form v-else-if="popup === 'password'" class="mt-5 space-y-3" @submit.prevent="changePassword">
                    <p class="text-sm leading-6 text-neutral-600">지금 쓰는 비밀번호를 확인한 뒤에 바꿀 수 있습니다.</p>
                    <input v-model="passwordForm.current_password" type="password" autocomplete="current-password" placeholder="현재 비밀번호" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <input v-model="passwordForm.password" type="password" autocomplete="new-password" placeholder="새 비밀번호" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <input v-model="passwordForm.password_confirmation" type="password" autocomplete="new-password" placeholder="새 비밀번호 확인" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <button type="submit" class="h-11 w-full rounded-lg bg-brand text-sm font-bold text-white">변경하기</button>
                </form>

                <form v-else-if="popup === 'phone-verify' || popup === 'email-verify'" class="mt-5 space-y-3" @submit.prevent="confirmCode(popup === 'phone-verify' ? '/mypage/phone-confirm' : '/mypage/email-confirm')">
                    <p class="text-sm leading-6 text-neutral-600">{{ verifyNotice || '메일로 받은 인증번호 6자리를 입력해 주세요.' }}</p>
                    <input v-model="verifyCode" type="text" inputmode="numeric" maxlength="6" placeholder="인증번호 6자리" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <button type="submit" class="h-11 w-full rounded-lg bg-brand text-sm font-bold text-white">확인</button>
                </form>

                <form v-else class="mt-5 space-y-3" @submit.prevent="withdraw">
                    <p class="text-sm leading-6 text-neutral-600">탈퇴하면 이 아이디로 다시 로그인할 수 없습니다. 구매 기록이 있으면 주문 연결을 위해 개인정보를 지운 기록만 남습니다.</p>
                    <input v-model="withdrawPassword" type="password" placeholder="비밀번호" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <button type="submit" class="h-11 w-full rounded-lg bg-brand text-sm font-bold text-white">탈퇴하기</button>
                </form>
            </section>
        </div>

        <div v-if="postcodeOpen" class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40 px-4">
            <section class="w-full max-w-lg overflow-hidden rounded-2xl bg-white p-6 shadow-xl">
                <div class="mb-4 flex items-center justify-between">
                    <h2 class="text-lg font-bold">우편번호 찾기</h2>
                    <button type="button" class="text-xl text-neutral-400" @click="postcodeOpen = false">×</button>
                </div>
                <div ref="postcodeBox" class="h-[460px] overflow-hidden rounded-lg border border-neutral-300"></div>
            </section>
        </div>
    </div>
</template>
