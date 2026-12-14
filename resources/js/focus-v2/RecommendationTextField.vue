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
        <textarea :id="id" v-model="text" :disabled="disabled" :maxlength="maxLength" :aria-label="label"
            :placeholder="placeholder" rows="4" @blur="emit('blur')" />
        <div v-if="$slots.default" class="recommendation-text-toolbar"><slot /></div>
    </div>
</template>

<style scoped>
.recommendation-text-field{display:block;width:100%;min-width:0;box-sizing:border-box;border-radius:16px;background:#F7F7F7;padding:12px}
.recommendation-text-field textarea{display:block;width:100%;min-width:0;min-height:100px;max-height:240px;box-sizing:border-box;resize:vertical;padding:0;border:0;border-radius:0;background:transparent;color:#2A1F1A;font:inherit;font-size:16px;line-height:1.5;outline:none;box-shadow:none;-webkit-appearance:none;touch-action:pan-y;user-select:text;-webkit-user-select:text}
.recommendation-text-field textarea:focus{border:0;outline:none;box-shadow:none}
.recommendation-text-field textarea::placeholder{color:#858585}
.recommendation-text-toolbar{display:flex;align-items:center;justify-content:flex-end;min-height:44px;margin-top:4px}
</style>
