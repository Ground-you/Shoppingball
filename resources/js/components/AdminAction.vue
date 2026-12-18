<script setup>
import { reactive, ref } from 'vue';
import axios from 'axios';
import { firstError } from '../sellerError';

const props = defineProps({
    action: { type: Object, required: true },
    small: { type: Boolean, default: true },
});
const emit = defineEmits(['done']);

const open = ref(false);
const busy = ref(false);
const message = ref('');
const values = reactive({});

const needsModal = () => (props.action.fields && props.action.fields.length) || props.action.reason;

const prepare = () => {
    message.value = '';
    (props.action.fields || []).forEach((field) => {
        values[field.name] = field.type === 'file' ? null : (field.value ?? (field.type === 'checkbox' ? false : (field.type === 'checks' ? [] : '')));
    });
    values._reason = '';
};

const send = async () => {
    busy.value = true;
    message.value = '';
    try {
        const hasFile = (props.action.fields || []).some((field) => field.type === 'file');
        let payload = { ...values };
        if (hasFile) {
            payload = new FormData();
            Object.entries(values).forEach(([key, value]) => {
                if (value instanceof File) payload.append(key, value);
                else if (value !== null && value !== undefined) payload.append(key, typeof value === 'boolean' ? (value ? 1 : 0) : value);
            });
        }
        const { data } = await axios.post(props.action.url, payload);
        open.value = false;
        if (data?.redirect) {
            window.location.href = data.redirect;
        } else if (data?.download) {
            window.location.href = data.download;
        } else {
            emit('done', data);
            window.location.reload();
        }
    } catch (error) {
        message.value = firstError(error, '처리하지 못했습니다.');
    } finally {
        busy.value = false;
    }
};

const click = () => {
    if (needsModal()) {
        prepare();
        open.value = true;
        return;
    }
    if (props.action.confirm && !window.confirm(props.action.confirm)) {
        return;
    }
    send();
};

const pickFile = (name, event) => {
    values[name] = event.target.files?.[0] || null;
};
</script>

<template>
    <button
        type="button"
        class="rounded-md border px-2.5 py-1 text-[12px] font-bold disabled:opacity-50"
        :class="action.danger ? 'border-red-200 text-red-600 hover:bg-red-50' : 'border-neutral-300 text-neutral-700 hover:bg-neutral-50'"
        :disabled="busy"
        @click="click"
    >
        {{ action.label }}
    </button>

    <teleport to="body">
        <div v-if="open" class="fixed inset-0 z-50 grid place-items-center bg-black/40 px-4" @click.self="open = false">
            <form class="max-h-[90vh] w-full max-w-[460px] overflow-y-auto rounded-2xl bg-white p-6" @submit.prevent="send">
                <h3 class="text-lg font-bold">{{ action.title || action.label }}</h3>
                <p v-if="action.confirm" class="mt-2 text-sm text-neutral-600">{{ action.confirm }}</p>
                <p v-if="message" class="mt-3 text-sm text-brand">{{ message }}</p>

                <div class="mt-4 space-y-3">
                    <label v-for="field in action.fields || []" v-show="field.type !== 'hidden'" :key="field.name" class="block">
                        <span v-if="field.type !== 'checkbox'" class="mb-1 block text-[12px] text-neutral-500">{{ field.label }}</span>
                        <textarea v-if="field.type === 'textarea'" v-model="values[field.name]" rows="4" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm outline-none focus:border-brand" :required="field.required" :placeholder="field.placeholder" />
                        <select v-else-if="field.type === 'select'" v-model="values[field.name]" class="h-10 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                            <option v-for="option in field.options" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </select>
                        <span v-else-if="field.type === 'checkbox'" class="flex items-center gap-2 text-sm">
                            <input v-model="values[field.name]" type="checkbox" class="accent-brand"> {{ field.label }}
                        </span>
                        <span v-else-if="field.type === 'checks'" class="flex flex-wrap gap-3">
                            <label v-for="option in field.options" :key="option.value" class="flex items-center gap-1 text-sm">
                                <input v-model="values[field.name]" type="checkbox" :value="option.value" class="accent-brand"> {{ option.label }}
                            </label>
                        </span>
                        <input v-else-if="field.type === 'file'" type="file" accept="image/*" class="block w-full text-sm" @change="pickFile(field.name, $event)">
                        <input v-else v-model="values[field.name]" :type="field.type || 'text'" class="h-10 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand" :required="field.required" :placeholder="field.placeholder">
                    </label>
                    <label v-if="action.reason" class="block">
                        <span class="mb-1 block text-[12px] text-neutral-500">작업 사유 (활동 기록에 남습니다)</span>
                        <input v-model="values._reason" type="text" required maxlength="200" class="h-10 w-full rounded-lg border border-neutral-300 px-3 text-sm outline-none focus:border-brand">
                    </label>
                </div>

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" class="h-10 rounded-lg border border-neutral-300 px-4 text-sm" @click="open = false">취소</button>
                    <button type="submit" class="h-10 rounded-lg bg-brand px-5 text-sm font-bold text-white disabled:opacity-60" :disabled="busy">확인</button>
                </div>
            </form>
        </div>
    </teleport>
</template>
