<script setup>
import { reactive } from 'vue';
import AdminShell from '../../components/AdminShell.vue';
import AdminAction from '../../components/AdminAction.vue';

const props = defineProps({
    account: { type: Object, required: true },
    section: { type: String, default: '' },
    title: { type: String, required: true },
    subtitle: { type: String, default: '' },
    tabs: { type: Array, default: () => [] },
    filters: { type: Array, default: () => [] },
    query: { type: Object, default: () => ({}) },
    columns: { type: Array, default: () => [] },
    rows: { type: Array, default: () => [] },
    total: { type: Number, default: 0 },
    page: { type: Number, default: 1 },
    lastPage: { type: Number, default: 1 },
    createAction: { type: Object, default: null },
    topActions: { type: Array, default: () => [] },
    exportUrl: { type: String, default: '' },
    notice: { type: String, default: '' },
});

const filter = reactive({ ...props.query });

const go = (extra = {}) => {
    const params = new URLSearchParams();
    Object.entries({ ...filter, ...extra }).forEach(([key, value]) => {
        if (value !== '' && value !== null && value !== undefined) params.set(key, value);
    });
    const qs = params.toString();
    window.location.href = window.location.pathname + (qs ? `?${qs}` : '');
};

const reset = () => {
    window.location.href = window.location.pathname + (props.query.tab ? `?tab=${props.query.tab}` : '');
};

const badge = (value) => {
    if (!value || !value.tone) return 'bg-neutral-100 text-neutral-700';
    return {
        ok: 'bg-emerald-50 text-emerald-700',
        warn: 'bg-amber-50 text-amber-700',
        bad: 'bg-red-50 text-red-600',
        info: 'bg-blue-50 text-blue-700',
    }[value.tone] || 'bg-neutral-100 text-neutral-700';
};

const money = (value) => (value === null || value === undefined || value === '' ? '-' : `${Number(value).toLocaleString('ko-KR')}원`);
</script>

<template>
    <AdminShell :account="account" :section="section">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-[22px] font-bold">{{ title }}</h1>
                <p v-if="subtitle" class="mt-1 text-sm text-neutral-500">{{ subtitle }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <AdminAction v-for="(action, index) in topActions" :key="index" :action="action" />
                <a v-if="exportUrl" :href="exportUrl" class="rounded-md border border-neutral-300 px-2.5 py-1 text-[12px] font-bold text-neutral-700 hover:bg-neutral-50">CSV 내려받기</a>
                <AdminAction v-if="createAction" :action="{ ...createAction, small: false }" />
            </div>
        </div>

        <p v-if="notice" class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-[13px] text-amber-800">{{ notice }}</p>

        <div v-if="tabs.length" class="mt-4 flex flex-wrap gap-1 border-b border-neutral-200">
            <a v-for="tab in tabs" :key="tab.label" :href="tab.href" class="-mb-px border-b-2 px-3 py-2 text-sm" :class="tab.active ? 'border-brand font-bold text-brand' : 'border-transparent text-neutral-600'">
                {{ tab.label }}
            </a>
        </div>

        <form v-if="filters.length" class="mt-4 flex flex-wrap items-end gap-2 rounded-2xl border border-neutral-200 bg-white p-3" @submit.prevent="go({ page: 1 })">
            <label v-for="item in filters" :key="item.name" class="block">
                <span class="mb-1 block text-[11px] text-neutral-500">{{ item.label }}</span>
                <select v-if="item.type === 'select'" v-model="filter[item.name]" class="h-9 rounded-lg border border-neutral-300 px-2 text-sm">
                    <option v-for="option in item.options" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
                <input v-else v-model="filter[item.name]" :type="item.type || 'text'" :placeholder="item.placeholder" class="h-9 rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
            </label>
            <button type="submit" class="h-9 rounded-lg bg-neutral-900 px-4 text-sm font-bold text-white">검색</button>
            <button type="button" class="h-9 rounded-lg border border-neutral-300 px-3 text-sm" @click="reset">초기화</button>
        </form>

        <div class="mt-4 overflow-x-auto rounded-2xl border border-neutral-200 bg-white">
            <table class="w-full min-w-[720px] text-left text-sm">
                <thead class="bg-neutral-50 text-[12px] text-neutral-500">
                    <tr>
                        <th v-for="column in columns" :key="column.key" class="whitespace-nowrap px-3 py-2.5 font-medium">{{ column.label }}</th>
                        <th class="px-3 py-2.5" />
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!rows.length">
                        <td :colspan="columns.length + 1" class="px-3 py-10 text-center text-neutral-500">표시할 내용이 없습니다.</td>
                    </tr>
                    <tr v-for="row in rows" :key="row.id" class="border-t border-neutral-100 align-top">
                        <td v-for="column in columns" :key="column.key" class="px-3 py-2.5">
                            <a v-if="column.type === 'link' && row[`${column.key}Href`]" :href="row[`${column.key}Href`]" class="font-bold text-brand hover:underline">{{ row[column.key] }}</a>
                            <span v-else-if="column.type === 'badge' && row[column.key]" class="whitespace-nowrap rounded-full px-2 py-0.5 text-[12px] font-bold" :class="badge(row[column.key])">{{ row[column.key].text }}</span>
                            <span v-else-if="column.type === 'money'" class="whitespace-nowrap">{{ money(row[column.key]) }}</span>
                            <img v-else-if="column.type === 'image' && row[column.key]" :src="row[column.key]" alt="" class="h-12 w-20 rounded object-cover">
                            <span v-else-if="column.type === 'long'" class="block max-w-[320px] whitespace-pre-line break-words text-[13px] text-neutral-700">{{ row[column.key] }}</span>
                            <span v-else class="break-words">{{ row[column.key] ?? '-' }}</span>
                        </td>
                        <td class="px-3 py-2.5">
                            <div class="flex flex-wrap justify-end gap-1">
                                <AdminAction v-for="(action, index) in row._actions || []" :key="index" :action="action" />
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="mt-3 flex items-center justify-between text-[13px] text-neutral-500">
            <span>총 {{ total.toLocaleString('ko-KR') }}건</span>
            <div v-if="lastPage > 1" class="flex items-center gap-2">
                <button type="button" class="rounded border border-neutral-300 px-3 py-1 disabled:opacity-40" :disabled="page <= 1" @click="go({ page: page - 1 })">이전</button>
                <span>{{ page }} / {{ lastPage }}</span>
                <button type="button" class="rounded border border-neutral-300 px-3 py-1 disabled:opacity-40" :disabled="page >= lastPage" @click="go({ page: page + 1 })">다음</button>
            </div>
        </div>
    </AdminShell>
</template>
