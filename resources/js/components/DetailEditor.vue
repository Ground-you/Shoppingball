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
.detail-editor-frame .detail-editor-body ul {
    list-style: disc;
    padding-left: 1.25rem;
}
.detail-editor-frame .detail-editor-body ol {
    list-style: decimal;
    padding-left: 1.25rem;
}
.detail-editor-frame .detail-editor-body li > p {
    margin: 0;
}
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
