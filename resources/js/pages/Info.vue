<script setup>
import StoreHeader from '../components/StoreHeader.vue';

defineProps({
    shortcuts: { type: Array, default: () => [] },
    buyer: { type: Object, default: null },
    title: { type: String, required: true },
    body: { type: Array, default: () => [] },
});
</script>

<template>
    <div class="min-h-screen bg-neutral-100 text-ink">
        <StoreHeader :shortcuts="shortcuts" :buyer="buyer" />
        <main class="mx-auto max-w-[720px] px-5 py-10">
            <a href="/" class="text-sm text-neutral-500">홈으로</a>
            <section class="mt-4 rounded-2xl border border-neutral-200 bg-white p-8">
                <h1 class="text-2xl font-bold">{{ title }}</h1>
                <p v-for="line in body" :key="line" class="mt-4 text-sm leading-6 text-neutral-600">{{ line }}</p>
            </section>
        </main>
    </div>
</template>
