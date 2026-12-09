<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import axios from 'axios';
import { Editor, EditorContent } from '@tiptap/vue-3';
import StarterKit from '@tiptap/starter-kit';
import Paragraph from '@tiptap/extension-paragraph';
import Image from '@tiptap/extension-image';
import TextAlign from '@tiptap/extension-text-align';
import Placeholder from '@tiptap/extension-placeholder';
import { Color, FontSize, TextStyle } from '@tiptap/extension-text-style';
import { firstError } from '../sellerError';

const props = defineProps({
    modelValue: { type: String, default: '' },
    // 서버가 받을 수 있는 이미지 한 장의 최대 크기(byte). 0이면 검사하지 않는다.
    maxImageBytes: { type: Number, default: 5 * 1024 * 1024 },
});
const emit = defineEmits(['update:modelValue']);

const SIZE_PRESETS = [16, 20, 28, 40, 56];
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

const color = ref('#111111');
const sizeOpen = ref(false);
const customSize = ref(18);
const message = ref('');
const uploading = ref(false);
const fileInput = ref(null);

// 예전 에디터가 저장한 <div> 줄도 문단으로 읽어 들인다.
const LegacyParagraph = Paragraph.extend({
    parseHTML() {
        return [{ tag: 'p' }, { tag: 'div' }];
    },
});

const isEmpty = (instance) => instance.isEmpty;

const editor = new Editor({
    content: props.modelValue || '',
    extensions: [
        StarterKit.configure({
            paragraph: false,
            heading: { levels: [2, 3] },
            blockquote: false,
            code: false,
            codeBlock: false,
            horizontalRule: false,
            link: false,
        }),
        LegacyParagraph,
        Image.configure({ inline: true, allowBase64: false }),
        TextAlign.configure({ types: ['heading', 'paragraph'], alignments: ['left', 'center', 'right'] }),
        TextStyle,
        Color,
        FontSize,
        Placeholder.configure({ placeholder: '상품 설명을 입력하세요. 이미지는 위 이미지 버튼이나 끌어다 놓기, 붙여넣기로 넣을 수 있습니다.' }),
    ],
    editorProps: {
        attributes: { class: 'detail-editor-body', spellcheck: 'false' },
        handlePaste: (view, event) => handleFiles(event.clipboardData?.files),
        handleDrop: (view, event) => handleFiles(event.dataTransfer?.files),
    },
    onUpdate: ({ editor: instance }) => {
        emit('update:modelValue', isEmpty(instance) ? '' : instance.getHTML());
    },
    onSelectionUpdate: () => {
        sizeOpen.value = false;
    },
});

// 부모가 값을 바꿨을 때(예: 불러오기) 에디터에 반영한다. 직접 입력 중이면 건드리지 않는다.
watch(() => props.modelValue, (value) => {
    if (editor.isFocused) {
        return;
    }
    const current = isEmpty(editor) ? '' : editor.getHTML();
    if ((value || '') !== current) {
        editor.commands.setContent(value || '', { emitUpdate: false });
    }
});

onBeforeUnmount(() => editor.destroy());

const run = (callback) => {
    message.value = '';
    sizeOpen.value = false;
    callback(editor.chain().focus()).run();
};

const applySize = (pixels) => {
    const size = Math.round(Number(pixels));
    if (!Number.isFinite(size) || size < 8 || size > 96) {
        message.value = '글자 크기는 8px부터 96px까지 입력할 수 있습니다.';
        return;
    }
    customSize.value = size;
    run((chain) => chain.setFontSize(`${size}px`));
};

const applyColor = (event) => {
    color.value = event.target.value;
    run((chain) => chain.setColor(color.value));
};

const clearFormat = () => run((chain) => chain.unsetAllMarks().unsetFontSize().unsetColor());

const uploadImage = async (file) => {
    if (!IMAGE_TYPES.includes(file.type)) {
        message.value = '이미지는 jpg, png, webp, gif 파일만 넣을 수 있습니다.';
        return false;
    }
    if (props.maxImageBytes && file.size > props.maxImageBytes) {
        message.value = `"${file.name}"은(는) ${(file.size / 1024 / 1024).toFixed(1)}MB로 서버 한도(${(props.maxImageBytes / 1024 / 1024).toFixed(0)}MB)를 넘습니다. 이미지를 줄여서 다시 올려 주세요.`;
        return false;
    }

    const body = new FormData();
    body.append('image', file);

    uploading.value = true;
    try {
        const { data } = await axios.post('/seller/products/detail-images', body);
        editor.chain().focus().setImage({ src: data.url, alt: '' }).run();
        return true;
    } catch (error) {
        message.value = firstError(error, '이미지를 넣지 못했습니다.');
        return false;
    } finally {
        uploading.value = false;
    }
};

const uploadAll = async (files) => {
    message.value = '';
    for (const file of files) {
        // 한 장이라도 실패하면 이유를 보여 주고 멈춘다.
        if (!(await uploadImage(file))) {
            break;
        }
    }
};

function handleFiles(list) {
    const files = Array.from(list || []).filter((file) => file.type.startsWith('image/'));
    if (!files.length) {
        return false;
    }
    uploadAll(files);
    return true;
}

const onPick = (event) => {
    const files = Array.from(event.target.files || []);
    event.target.value = '';
    if (files.length) {
        uploadAll(files);
    }
};

const btn = (active) => [
    'h-8 rounded-md px-2 text-sm hover:bg-neutral-200',
    active ? 'bg-neutral-900 !text-white hover:bg-neutral-900' : '',
];
</script>

<template>
    <div class="detail-editor">
        <div class="flex flex-wrap items-center gap-1 rounded-t-lg border border-neutral-200 bg-neutral-50 p-2" @mousedown.prevent>
            <button type="button" :class="btn(false)" title="실행 취소" :disabled="!editor.can().undo()" @click="run((c) => c.undo())">↶</button>
            <button type="button" :class="btn(false)" title="다시 실행" :disabled="!editor.can().redo()" @click="run((c) => c.redo())">↷</button>
            <span class="mx-1 h-5 w-px bg-neutral-300"></span>
            <button type="button" :class="[btn(editor.isActive('bold')), 'font-bold']" title="굵게" @click="run((c) => c.toggleBold())">굵게</button>
            <button type="button" :class="[btn(editor.isActive('italic')), 'italic']" title="기울임" @click="run((c) => c.toggleItalic())">기울임</button>
            <button type="button" :class="[btn(editor.isActive('underline')), 'underline']" title="밑줄" @click="run((c) => c.toggleUnderline())">밑줄</button>
            <button type="button" :class="[btn(editor.isActive('strike')), 'line-through']" title="취소선" @click="run((c) => c.toggleStrike())">취소선</button>
            <span class="mx-1 h-5 w-px bg-neutral-300"></span>
            <button type="button" :class="btn(editor.isActive('heading', { level: 2 }))" title="큰 제목" @click="run((c) => c.toggleHeading({ level: 2 }))">제목1</button>
            <button type="button" :class="btn(editor.isActive('heading', { level: 3 }))" title="작은 제목" @click="run((c) => c.toggleHeading({ level: 3 }))">제목2</button>
            <button type="button" :class="btn(editor.isActive('bulletList'))" title="글머리 목록" @click="run((c) => c.toggleBulletList())">목록</button>
            <button type="button" :class="btn(editor.isActive('orderedList'))" title="번호 목록" @click="run((c) => c.toggleOrderedList())">번호</button>
            <span class="mx-1 h-5 w-px bg-neutral-300"></span>

            <div class="relative">
                <button type="button" class="h-8 rounded-md border border-neutral-200 bg-white px-2 text-sm" @click="sizeOpen = !sizeOpen">글자 크기</button>
                <div v-if="sizeOpen" class="absolute left-0 z-20 mt-1 w-44 rounded-lg border border-neutral-200 bg-white p-2 shadow-lg" @mousedown.stop>
                    <button
                        v-for="preset in SIZE_PRESETS"
                        :key="preset"
                        type="button"
                        class="block h-8 w-full rounded-md px-2 text-left text-sm hover:bg-neutral-50"
                        @click="applySize(preset)"
                    >{{ preset }}px</button>
                    <div class="mt-2 border-t border-neutral-100 pt-2">
                        <p class="px-1 text-[11px] text-neutral-500">직접 입력 (8~96)</p>
                        <div class="mt-1 flex items-center gap-1">
                            <input v-model.number="customSize" type="number" min="8" max="96" class="h-8 w-full rounded-md border border-neutral-200 px-2 text-sm outline-none focus:border-brand" @keydown.enter.prevent="applySize(customSize)">
                            <span class="text-xs text-neutral-400">px</span>
                            <button type="button" class="h-8 shrink-0 rounded-md px-2 text-sm font-bold text-brand" @click="applySize(customSize)">적용</button>
                        </div>
                    </div>
                </div>
            </div>

            <label class="flex h-8 cursor-pointer items-center gap-1 rounded-md border border-neutral-200 bg-white px-2 text-sm">
                색
                <input :value="color" type="color" class="h-5 w-5 cursor-pointer" @input="applyColor">
            </label>
            <span class="mx-1 h-5 w-px bg-neutral-300"></span>
            <button type="button" :class="btn(editor.isActive({ textAlign: 'left' }))" title="왼쪽 정렬" @click="run((c) => c.setTextAlign('left'))">왼쪽</button>
            <button type="button" :class="btn(editor.isActive({ textAlign: 'center' }))" title="가운데 정렬" @click="run((c) => c.setTextAlign('center'))">가운데</button>
            <button type="button" :class="btn(editor.isActive({ textAlign: 'right' }))" title="오른쪽 정렬" @click="run((c) => c.setTextAlign('right'))">오른쪽</button>
            <button type="button" :class="btn(false)" title="서식 지우기" @click="clearFormat">서식 지우기</button>
            <span class="mx-1 h-5 w-px bg-neutral-300"></span>
            <button type="button" class="h-8 rounded-md px-2 text-sm font-bold text-brand hover:bg-neutral-200 disabled:opacity-50" :disabled="uploading" @click="fileInput?.click()">
                {{ uploading ? '올리는 중...' : '이미지' }}
            </button>
            <input ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple class="hidden" @change="onPick">
        </div>

        <EditorContent :editor="editor" class="detail-editor-frame rounded-b-lg border border-t-0 border-neutral-200 focus-within:border-brand" />
        <p v-if="message" class="mt-1 text-xs text-brand" role="alert">{{ message }}</p>
    </div>
</template>

<style>
.detail-editor-frame .detail-editor-body {
    min-height: 13rem;
    padding: 0.75rem;
    font-size: 0.875rem;
    line-height: 1.6;
    outline: none;
}
.detail-editor-frame .detail-editor-body p.is-editor-empty:first-child::before {
    content: attr(data-placeholder);
    float: left;
    height: 0;
    color: #a3a3a3;
    pointer-events: none;
}
.detail-editor-frame .detail-editor-body [style*="font-size"] {
    line-height: 1.4;
}
.detail-editor-frame .detail-editor-body h2 {
    font-size: 1.5rem;
    font-weight: 700;
    line-height: 1.35;
    margin: 0.6em 0 0.3em;
}
.detail-editor-frame .detail-editor-body h3 {
    font-size: 1.2rem;
    font-weight: 700;
    line-height: 1.4;
    margin: 0.6em 0 0.3em;
}
.detail-editor-frame .detail-editor-body p {
    min-height: 1.6em;
}
.detail-editor-frame .detail-editor-body ul,
.detail-editor-frame .detail-editor-body ol {
    list-style: none;
    padding-left: 0.25rem;
    counter-reset: item;
}
.detail-editor-frame .detail-editor-body li {
    --n: 14px;
    --ms: 11.9px;
    display: flex;
    align-items: baseline;
    gap: 0.5rem;
    counter-increment: item;
}
.detail-editor-frame .detail-editor-body li > p {
    flex: 1;
    min-width: 0;
    margin: 0;
    font-size: 0.875rem;
}
/* 목록 기호는 항목 첫 글자 구간의 크기에 맞춰 커지되(상한·하한 있음) 그 글자와 같은 기준선에 놓는다. */
.detail-editor-frame .detail-editor-body li::before {
    flex: none;
    box-sizing: border-box;
    min-width: 1.5rem;
    text-align: center;
    font-size: var(--ms);
    line-height: 1;
    /* 기호가 글자보다 작을 때 글자 가운데 높이에 오도록 올린다 */
    transform: translateY(calc((var(--n) - var(--ms)) * -0.17));
}
.detail-editor-frame .detail-editor-body ul > li::before {
    content: "\2022";
    width: 1.5rem;
}
.detail-editor-frame .detail-editor-body ol > li::before {
    content: counter(item) ".";
    font-weight: 600;
}
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 8px"]) { --n: 8px; --ms: 10px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 9px"]) { --n: 9px; --ms: 10px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 10px"]) { --n: 10px; --ms: 10px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 11px"]) { --n: 11px; --ms: 10px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 12px"]) { --n: 12px; --ms: 10.2px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 13px"]) { --n: 13px; --ms: 11.0px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 14px"]) { --n: 14px; --ms: 11.9px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 15px"]) { --n: 15px; --ms: 12.8px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 16px"]) { --n: 16px; --ms: 13.6px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 17px"]) { --n: 17px; --ms: 14.4px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 18px"]) { --n: 18px; --ms: 15.3px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 19px"]) { --n: 19px; --ms: 16.1px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 20px"]) { --n: 20px; --ms: 17.0px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 21px"]) { --n: 21px; --ms: 17.8px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 22px"]) { --n: 22px; --ms: 18.7px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 23px"]) { --n: 23px; --ms: 19.6px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 24px"]) { --n: 24px; --ms: 20.4px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 25px"]) { --n: 25px; --ms: 21.2px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 26px"]) { --n: 26px; --ms: 22.1px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 27px"]) { --n: 27px; --ms: 22.9px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 28px"]) { --n: 28px; --ms: 23.8px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 29px"]) { --n: 29px; --ms: 24.6px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 30px"]) { --n: 30px; --ms: 25.5px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 31px"]) { --n: 31px; --ms: 26.3px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 32px"]) { --n: 32px; --ms: 27.2px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 33px"]) { --n: 33px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 34px"]) { --n: 34px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 35px"]) { --n: 35px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 36px"]) { --n: 36px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 37px"]) { --n: 37px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 38px"]) { --n: 38px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 39px"]) { --n: 39px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 40px"]) { --n: 40px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 41px"]) { --n: 41px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 42px"]) { --n: 42px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 43px"]) { --n: 43px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 44px"]) { --n: 44px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 45px"]) { --n: 45px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 46px"]) { --n: 46px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 47px"]) { --n: 47px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 48px"]) { --n: 48px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 49px"]) { --n: 49px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 50px"]) { --n: 50px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 51px"]) { --n: 51px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 52px"]) { --n: 52px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 53px"]) { --n: 53px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 54px"]) { --n: 54px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 55px"]) { --n: 55px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 56px"]) { --n: 56px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 57px"]) { --n: 57px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 58px"]) { --n: 58px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 59px"]) { --n: 59px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 60px"]) { --n: 60px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 61px"]) { --n: 61px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 62px"]) { --n: 62px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 63px"]) { --n: 63px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 64px"]) { --n: 64px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 65px"]) { --n: 65px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 66px"]) { --n: 66px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 67px"]) { --n: 67px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 68px"]) { --n: 68px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 69px"]) { --n: 69px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 70px"]) { --n: 70px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 71px"]) { --n: 71px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 72px"]) { --n: 72px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 73px"]) { --n: 73px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 74px"]) { --n: 74px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 75px"]) { --n: 75px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 76px"]) { --n: 76px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 77px"]) { --n: 77px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 78px"]) { --n: 78px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 79px"]) { --n: 79px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 80px"]) { --n: 80px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 81px"]) { --n: 81px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 82px"]) { --n: 82px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 83px"]) { --n: 83px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 84px"]) { --n: 84px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 85px"]) { --n: 85px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 86px"]) { --n: 86px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 87px"]) { --n: 87px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 88px"]) { --n: 88px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 89px"]) { --n: 89px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 90px"]) { --n: 90px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 91px"]) { --n: 91px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 92px"]) { --n: 92px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 93px"]) { --n: 93px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 94px"]) { --n: 94px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 95px"]) { --n: 95px; --ms: 28px; }
.detail-editor-frame .detail-editor-body li:has(> p > span:first-child[style*="font-size: 96px"]) { --n: 96px; --ms: 28px; }
.detail-editor-frame .detail-editor-body img {
    display: inline-block;
    max-width: 100%;
    height: auto;
    margin: 4px 0;
    vertical-align: bottom;
    cursor: pointer;
}
.detail-editor-frame .detail-editor-body img.ProseMirror-selectednode {
    outline: 2px solid #1a6dff;
    outline-offset: 2px;
}
</style>
