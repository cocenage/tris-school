<script setup>
import { computed } from 'vue';

const props = defineProps({
    modelValue: { type: String, default: '' },
    id: { type: String, default: undefined },
    disabled: Boolean,
    maxLength: { type: Number, default: 2000 },
    label: { type: String, default: 'Рекомендации' },
    placeholder: { type: String, default: 'Написать рекомендации…' },
});
const emit = defineEmits(['update:modelValue', 'change', 'blur']);
const text = computed({
    get: () => props.modelValue || '',
    set: value => { emit('update:modelValue', value); emit('change'); },
});
</script>

<template>
    <div class="recommendation-text-field">
        <div v-if="$slots.media" class="recommendation-media-grid"><slot name="media" /></div>
        <div class="recommendation-text-row">
        <textarea :id="id" v-model="text" :disabled="disabled" :maxlength="maxLength" :aria-label="label"
            :placeholder="placeholder" rows="4" @blur="emit('blur')" />
        <div v-if="$slots.default" class="recommendation-text-toolbar"><slot /></div>
        </div>
    </div>
</template>

<style scoped>
.recommendation-text-field{display:block;width:100%;min-width:0;box-sizing:border-box;background:transparent}
.recommendation-text-field textarea{display:block;flex:1 1 0;width:0;min-width:0;min-height:88px;max-height:192px;box-sizing:border-box;resize:none;padding:10px 0;border:0;border-radius:0;background:transparent;color:#2A1F1A;font:inherit;font-size:16px;line-height:1.5;outline:none;box-shadow:none;-webkit-appearance:none;touch-action:pan-y;user-select:text;-webkit-user-select:text}
.recommendation-text-field textarea:focus{border:0;outline:none;box-shadow:none}
.recommendation-text-field textarea::placeholder{color:#858585}
.recommendation-text-row{display:flex;align-items:flex-end;gap:8px;min-width:0}
.recommendation-text-toolbar{display:flex;align-items:center;justify-content:flex-end;flex:none;min-height:44px}
.recommendation-media-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin-bottom:8px}
.recommendation-media-grid:empty{display:none}
</style>
