<script setup>
import AdminShell from '../../components/AdminShell.vue';

defineProps({
    account: { type: Object, required: true },
    section: { type: String, default: '' },
    title: { type: String, default: '대시보드' },
    subtitle: { type: String, default: '' },
    tabs: { type: Array, default: () => [] },
    ranges: { type: Array, default: () => [] },
    cards: { type: Array, default: () => [] },
    charts: { type: Array, default: () => [] },
    tables: { type: Array, default: () => [] },
    exportUrl: { type: String, default: '' },
});

const max = (items) => Math.max(1, ...items.map((item) => Number(item.value) || 0));
const money = (value) => `${Number(value || 0).toLocaleString('ko-KR')}`;
const show = (card) => (card.format === 'money' ? `${money(card.value)}원` : card.format === 'percent' ? `${card.value}%` : money(card.value));
</script>

<template>
    <AdminShell :account="account" :section="section">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-[22px] font-bold">{{ title }}</h1>
                <p v-if="subtitle" class="mt-1 text-sm text-neutral-500">{{ subtitle }}</p>
            </div>
            <a v-if="exportUrl" :href="exportUrl" class="rounded-md border border-neutral-300 px-2.5 py-1 text-[12px] font-bold text-neutral-700 hover:bg-neutral-50">통계 파일 내려받기</a>
        </div>

        <div v-if="tabs.length" class="mt-4 flex flex-wrap gap-1 border-b border-neutral-200">
            <a v-for="tab in tabs" :key="tab.label" :href="tab.href" class="-mb-px border-b-2 px-3 py-2 text-sm" :class="tab.active ? 'border-brand font-bold text-brand' : 'border-transparent text-neutral-600'">{{ tab.label }}</a>
        </div>

        <div v-if="ranges.length" class="mt-3 flex flex-wrap gap-1.5">
            <a v-for="range in ranges" :key="range.label" :href="range.href" class="rounded-full border px-3 py-1 text-[12px]" :class="range.active ? 'border-brand bg-brand/10 font-bold text-brand' : 'border-neutral-300 text-neutral-600'">{{ range.label }}</a>
        </div>

        <div v-if="cards.length" class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <component :is="card.href ? 'a' : 'div'" v-for="card in cards" :key="card.label" :href="card.href" class="rounded-2xl border border-neutral-200 bg-white p-4">
                <p class="text-[12px] text-neutral-500">{{ card.label }}</p>
                <p class="mt-1 text-[22px] font-black" :class="card.alert ? 'text-brand' : ''">{{ show(card) }}</p>
                <p v-if="card.note" class="mt-1 text-[12px] text-neutral-500">{{ card.note }}</p>
            </component>
        </div>

        <div v-if="charts.length" class="mt-4 grid gap-4 lg:grid-cols-2">
            <section v-for="chart in charts" :key="chart.title" class="rounded-2xl border border-neutral-200 bg-white p-5">
                <h2 class="font-bold">{{ chart.title }}</h2>
                <p v-if="!chart.items.length" class="mt-4 text-sm text-neutral-500">표시할 자료가 없습니다.</p>
                <ul class="mt-3 space-y-2">
                    <li v-for="item in chart.items" :key="item.label" class="text-[13px]">
                        <div class="flex justify-between"><span class="truncate pr-2">{{ item.label }}</span><span class="shrink-0 font-bold">{{ chart.format === 'money' ? `${money(item.value)}원` : chart.format === 'percent' ? `${item.value}%` : money(item.value) }}</span></div>
                        <div class="mt-1 h-2 rounded-full bg-neutral-100"><div class="h-2 rounded-full bg-brand" :style="{ width: `${Math.max(2, (Number(item.value) / max(chart.items)) * 100)}%` }" /></div>
                    </li>
                </ul>
            </section>
        </div>

        <section v-for="table in tables" :key="table.title" class="mt-4 rounded-2xl border border-neutral-200 bg-white p-5">
            <h2 class="font-bold">{{ table.title }}</h2>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full min-w-[520px] text-left text-sm">
                    <thead class="text-[12px] text-neutral-500"><tr><th v-for="column in table.columns" :key="column.key" class="whitespace-nowrap py-2 pr-3 font-medium">{{ column.label }}</th></tr></thead>
                    <tbody>
                        <tr v-if="!table.rows.length"><td :colspan="table.columns.length" class="py-6 text-center text-neutral-500">내용이 없습니다.</td></tr>
                        <tr v-for="(row, index) in table.rows" :key="index" class="border-t border-neutral-100">
                            <td v-for="column in table.columns" :key="column.key" class="py-2 pr-3">
                                <a v-if="column.type === 'link' && row[`${column.key}Href`]" :href="row[`${column.key}Href`]" class="font-bold text-brand hover:underline">{{ row[column.key] }}</a>
                                <span v-else-if="column.type === 'money'">{{ money(row[column.key]) }}원</span>
                                <span v-else-if="column.type === 'percent'">{{ row[column.key] }}%</span>
                                <span v-else>{{ row[column.key] ?? '-' }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AdminShell>
</template>
