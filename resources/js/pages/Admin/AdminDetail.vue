<script setup>
import AdminShell from '../../components/AdminShell.vue';
import AdminAction from '../../components/AdminAction.vue';

defineProps({
    account: { type: Object, required: true },
    section: { type: String, default: '' },
    title: { type: String, required: true },
    back: { type: Object, default: null },
    tabs: { type: Array, default: () => [] },
    actions: { type: Array, default: () => [] },
    sections: { type: Array, default: () => [] },
});

const money = (value) => `${Number(value || 0).toLocaleString('ko-KR')}원`;
</script>

<template>
    <AdminShell :account="account" :section="section">
        <a v-if="back" :href="back.href" class="text-sm text-neutral-500 hover:underline">← {{ back.label }}</a>
        <div class="mt-1 flex flex-wrap items-end justify-between gap-3">
            <h1 class="text-[22px] font-bold">{{ title }}</h1>
            <div class="flex flex-wrap gap-2">
                <AdminAction v-for="(action, index) in actions" :key="index" :action="action" />
            </div>
        </div>
        <div v-if="tabs.length" class="mt-4 flex flex-wrap gap-1 border-b border-neutral-200">
            <a v-for="tab in tabs" :key="tab.label" :href="tab.href" class="-mb-px border-b-2 px-3 py-2 text-sm" :class="tab.active ? 'border-brand font-bold text-brand' : 'border-transparent text-neutral-600'">{{ tab.label }}</a>
        </div>

        <section v-for="(block, index) in sections" :key="index" class="mt-4 rounded-2xl border border-neutral-200 bg-white p-5">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-bold">{{ block.title }}</h2>
                <div class="flex flex-wrap gap-2">
                    <AdminAction v-for="(action, i) in block.actions || []" :key="i" :action="action" />
                </div>
            </div>
            <dl v-if="block.kv" class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                <div v-for="item in block.kv" :key="item.label" class="flex gap-3">
                    <dt class="w-28 shrink-0 text-neutral-500">{{ item.label }}</dt>
                    <dd class="min-w-0 whitespace-pre-line break-words">
                        <a v-if="item.href" :href="item.href" class="text-brand hover:underline" :target="item.external ? '_blank' : null" rel="noopener">{{ item.value }}</a>
                        <img v-else-if="item.image" :src="item.image" alt="" class="max-h-48 rounded">
                        <template v-else>{{ item.value ?? '-' }}</template>
                    </dd>
                </div>
            </dl>
            <p v-if="block.text" class="mt-3 whitespace-pre-line break-words text-sm text-neutral-700">{{ block.text }}</p>
            <div v-if="block.columns" class="mt-3 overflow-x-auto">
                <table class="w-full min-w-[560px] text-left text-sm">
                    <thead class="text-[12px] text-neutral-500">
                        <tr><th v-for="column in block.columns" :key="column.key" class="whitespace-nowrap py-2 pr-3 font-medium">{{ column.label }}</th><th /></tr>
                    </thead>
                    <tbody>
                        <tr v-if="!block.rows.length"><td :colspan="block.columns.length + 1" class="py-6 text-center text-neutral-500">내용이 없습니다.</td></tr>
                        <tr v-for="row in block.rows" :key="row.id" class="border-t border-neutral-100 align-top">
                            <td v-for="column in block.columns" :key="column.key" class="py-2 pr-3">
                                <a v-if="column.type === 'link' && row[`${column.key}Href`]" :href="row[`${column.key}Href`]" class="font-bold text-brand hover:underline">{{ row[column.key] }}</a>
                                <span v-else-if="column.type === 'money'">{{ money(row[column.key]) }}</span>
                                <span v-else-if="column.type === 'badge' && row[column.key]" class="rounded-full bg-neutral-100 px-2 py-0.5 text-[12px] font-bold">{{ row[column.key].text }}</span>
                                <span v-else class="whitespace-pre-line break-words">{{ row[column.key] ?? '-' }}</span>
                            </td>
                            <td class="py-2"><div class="flex flex-wrap justify-end gap-1"><AdminAction v-for="(action, i) in row._actions || []" :key="i" :action="action" /></div></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AdminShell>
</template>
