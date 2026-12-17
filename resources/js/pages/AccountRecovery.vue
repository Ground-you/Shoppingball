<script setup>
import { reactive, ref } from 'vue';
import axios from 'axios';
import StoreHeader from '../components/StoreHeader.vue';

const props = defineProps({
    shortcuts: { type: Array, default: () => [] },
    mode: { type: String, default: 'find' },
});

const form = reactive({ buyer_name: '', email: '', code: '', password: '', password_confirmation: '' });
const message = ref('');
const submitting = ref(false);

const submitFind = async () => {
    message.value = '';
    submitting.value = true;
    try {
        const { data } = await axios.post('/account/find', form);
        message.value = data.message;
    } catch (error) {
        message.value = Object.values(error.response?.data?.errors || {})[0]?.[0] || '다시 시도해 주세요.';
    } finally {
        submitting.value = false;
    }
};

const sendReset = async () => {
    message.value = '';
    try {
        const { data } = await axios.post('/account/reset-code', { email: form.email });
        message.value = data.message;
    } catch (error) {
        message.value = Object.values(error.response?.data?.errors || {})[0]?.[0] || '메일을 보내지 못했습니다.';
    }
};

const reset = async () => {
    message.value = '';
    submitting.value = true;
    try {
        const { data } = await axios.post('/account/reset', form);
        message.value = data.message;
        if (data.redirect) window.location.href = data.redirect;
    } catch (error) {
        message.value = error.response?.data?.message || Object.values(error.response?.data?.errors || {})[0]?.[0] || '비밀번호를 바꾸지 못했습니다.';
    } finally {
        submitting.value = false;
    }
};
</script>

<template>
    <div class="min-h-screen bg-neutral-100 text-ink">
        <StoreHeader :shortcuts="shortcuts" />
        <main class="mx-auto max-w-[420px] px-5 py-16">
            <section class="rounded-2xl border border-neutral-200 bg-white px-8 py-10">
                <h1 class="text-center text-2xl font-bold">{{ mode === 'find' ? '아이디 찾기' : '비밀번호 찾기' }}</h1>
                <p v-if="message" class="mt-4 text-center text-sm text-brand">{{ message }}</p>
                <form v-if="mode === 'find'" class="mt-6 space-y-3" @submit.prevent="submitFind">
                    <input v-model="form.buyer_name" placeholder="이름" class="h-12 w-full rounded-lg border border-neutral-300 px-4 text-sm outline-none focus:border-brand">
                    <input v-model="form.email" type="email" placeholder="가입 이메일" class="h-12 w-full rounded-lg border border-neutral-300 px-4 text-sm outline-none focus:border-brand">
                    <button class="h-12 w-full rounded-lg bg-brand font-bold text-white" :disabled="submitting">아이디 메일로 받기</button>
                </form>
                <form v-else class="mt-6 space-y-3" @submit.prevent="reset">
                    <input v-model="form.email" type="email" placeholder="가입 이메일" class="h-12 w-full rounded-lg border border-neutral-300 px-4 text-sm outline-none focus:border-brand">
                    <button type="button" class="text-sm font-bold text-brand" @click="sendReset">인증번호 받기</button>
                    <input v-model="form.code" placeholder="인증번호 6자리" class="h-12 w-full rounded-lg border border-neutral-300 px-4 text-sm outline-none focus:border-brand">
                    <input v-model="form.password" type="password" placeholder="새 비밀번호" class="h-12 w-full rounded-lg border border-neutral-300 px-4 text-sm outline-none focus:border-brand">
                    <input v-model="form.password_confirmation" type="password" placeholder="새 비밀번호 확인" class="h-12 w-full rounded-lg border border-neutral-300 px-4 text-sm outline-none focus:border-brand">
                    <button class="h-12 w-full rounded-lg bg-brand font-bold text-white" :disabled="submitting">비밀번호 바꾸기</button>
                </form>
            </section>
            <a href="/login" class="mt-4 block text-center text-sm text-neutral-500">로그인으로</a>
        </main>
    </div>
</template>
