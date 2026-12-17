<script setup>
import { reactive, ref } from 'vue';
import axios from 'axios';
import AdminShell from '../../components/AdminShell.vue';
import { firstError } from '../../sellerError';

const props = defineProps({
    account: { type: Object, required: true },
    section: { type: String, default: '' },
    title: { type: String, required: true },
    subtitle: { type: String, default: '' },
    url: { type: String, required: true },
    submitLabel: { type: String, default: '저장' },
    fields: { type: Array, default: () => [] },
    reason: { type: Boolean, default: false },
    back: { type: Object, default: null },
});

const values = reactive({});
props.fields.forEach((field) => {
    values[field.name] = field.type === 'file' ? null : (field.value ?? (field.type === 'checkbox' ? false : (field.type === 'checks' ? [] : '')));
});
values._reason = '';
const message = ref('');
const ok = ref(false);
const busy = ref(false);

const pick = (name, event) => {
    values[name] = event.target.files?.[0] || null;
};

const submit = async () => {
    busy.value = true;
    message.value = '';
    ok.value = false;
    try {
        const hasFile = props.fields.some((field) => field.type === 'file');
        let payload = { ...values };
        if (hasFile) {
            payload = new FormData();
            Object.entries(values).forEach(([key, value]) => {
                if (value instanceof File) payload.append(key, value);
                else if (value !== null && value !== undefined) payload.append(key, typeof value === 'boolean' ? (value ? 1 : 0) : value);
            });
        }
        const { data } = await axios.post(props.url, payload);
        if (data?.redirect) {
            window.location.href = data.redirect;
            return;
        }
        ok.value = true;
        message.value = data?.message || '저장했습니다.';
        values._reason = '';
    } catch (error) {
        message.value = firstError(error, '저장하지 못했습니다.');
    } finally {
        busy.value = false;
    }
};
</script>

<template>
    <AdminShell :account="account" :section="section">
        <a v-if="back" :href="back.href" class="text-sm text-neutral-500 hover:underline">← {{ back.label }}</a>
        <h1 class="mt-1 text-[22px] font-bold">{{ title }}</h1>
        <p v-if="subtitle" class="mt-1 text-sm text-neutral-500">{{ subtitle }}</p>

        <form class="mt-4 max-w-[640px] space-y-4 rounded-2xl border border-neutral-200 bg-white p-6" @submit.prevent="submit">
            <p v-if="message" class="text-sm" :class="ok ? 'text-emerald-600' : 'text-brand'">{{ message }}</p>
            <label v-for="field in fields" :key="field.name" class="block">
                <span v-if="field.type !== 'checkbox'" class="mb-1 block text-[12px] text-neutral-500">{{ field.label }}</span>
                <textarea v-if="field.type === 'textarea'" v-model="values[field.name]" rows="5" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm outline-none focus:border-brand" :placeholder="field.placeholder" />
                <select v-else-if="field.type === 'select'" v-model="values[field.name]" class="h-10 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    <option v-for="option in field.options" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
                <span v-else-if="field.type === 'checkbox'" class="flex items-center gap-2 text-sm"><input v-model="values[field.name]" type="checkbox" class="accent-brand"> {{ field.label }}</span>
                <div v-else-if="field.type === 'checks'" class="flex flex-wrap gap-3">
                    <label v-for="option in field.options" :key="option.value" class="flex items-center gap-1 text-sm">
                        <input v-model="values[field.name]" type="checkbox" :value="option.value" class="accent-brand"> {{ option.label }}
                    </label>
                </div>
                <div v-else-if="field.type === 'file'">
                    <img v-if="field.preview" :src="field.preview" alt="" class="mb-2 max-h-24 rounded">
                    <input type="file" accept="image/*" class="block w-full text-sm" @change="pick(field.name, $event)">
                </div>
                <input v-else v-model="values[field.name]" :type="field.type || 'text'" class="h-10 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand" :placeholder="field.placeholder">
                <span v-if="field.help" class="mt-1 block text-[12px] text-neutral-500">{{ field.help }}</span>
            </label>
            <label v-if="reason" class="block">
                <span class="mb-1 block text-[12px] text-neutral-500">변경 사유 (활동 기록에 남습니다)</span>
                <input v-model="values._reason" type="text" required maxlength="200" class="h-10 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
            </label>
            <button type="submit" class="h-11 rounded-lg bg-brand px-6 text-sm font-bold text-white disabled:opacity-60" :disabled="busy">{{ submitLabel }}</button>
        </form>
    </AdminShell>
</template>
