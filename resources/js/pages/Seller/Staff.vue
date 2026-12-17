<script setup>
import { reactive, ref } from 'vue';
import axios from 'axios';
import SellerShell from '../../components/SellerShell.vue';

defineProps({
    account: { type: Object, required: true },
    section: { type: String, default: 'staff' },
    members: { type: Array, default: () => [] },
});

const form = reactive({ member_name: '', login_email: '', password: '', password_confirmation: '' });
const message = ref('');

const add = async () => {
    message.value = '';
    try {
        const { data } = await axios.post('/seller/staff', form);
        window.location.href = data.redirect;
    } catch (error) {
        message.value = error.response?.data?.message || Object.values(error.response?.data?.errors || {})[0]?.[0] || '직원을 추가하지 못했습니다.';
    }
};

const toggle = async (member) => {
    await axios.patch(`/seller/staff/${member.id}`, { status: member.active ? 'LOCKED' : 'ACTIVE' });
    window.location.reload();
};
</script>

<template>
    <SellerShell :account="account" :section="section">
        <section class="rounded-2xl border border-neutral-200 bg-white p-6">
            <h1 class="text-[22px] font-bold">직원 계정</h1>
            <p class="mt-2 text-sm text-neutral-500">직원은 판매자 로그인으로 들어옵니다. 정산, 통계, 직원 관리는 대표만 볼 수 있습니다.</p>
            <article v-for="member in members" :key="member.id" class="mt-4 flex items-center justify-between border-t border-neutral-100 pt-3 text-sm">
                <div>
                    <p class="font-medium">{{ member.name }} · {{ member.role }}</p>
                    <p class="text-neutral-500">{{ member.email }} · {{ member.active ? '사용 중' : '잠김' }}</p>
                </div>
                <button v-if="!member.owner" type="button" class="font-bold text-brand" @click="toggle(member)">{{ member.active ? '잠그기' : '다시 열기' }}</button>
            </article>
        </section>
        <form class="mt-4 space-y-3 rounded-2xl border border-neutral-200 bg-white p-6" @submit.prevent="add">
            <h2 class="font-bold">직원 추가</h2>
            <p v-if="message" class="text-sm text-brand">{{ message }}</p>
            <input v-model="form.member_name" placeholder="이름" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
            <input v-model="form.login_email" type="email" placeholder="로그인 이메일" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
            <input v-model="form.password" type="password" placeholder="비밀번호" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
            <input v-model="form.password_confirmation" type="password" placeholder="비밀번호 확인" class="h-11 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
            <button class="h-11 rounded-lg bg-brand px-4 text-sm font-bold text-white">추가</button>
        </form>
    </SellerShell>
</template>
