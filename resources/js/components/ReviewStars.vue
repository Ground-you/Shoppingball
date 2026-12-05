<script setup>
defineProps({
    value: { type: Number, default: 0 },
    size: { type: String, default: 'text-base' },
});
</script>

<template>
    <span class="inline-flex leading-none" :class="size" role="img" :aria-label="`별점 ${value}점`">
        <span v-for="n in 5" :key="n" :class="n <= Math.round(value) ? 'text-amber-500' : 'text-neutral-300'">★</span>
    </span>
</template>
