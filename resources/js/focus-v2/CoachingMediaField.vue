<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import RecommendationMediaPicker from './RecommendationMediaPicker.vue';
import { mediaJson, uploadChunkedMedia } from './chunk-media.js';
import { focusErrorMessage } from './errors.js';

const props = defineProps({ baseUrl: {type:String,required:true}, disabled:Boolean });
const emit = defineEmits(['status']);
const materials=ref([]), busy=ref(true), loaded=ref(false), error=ref(''), progress=ref(null);
const blocked=computed(()=>!loaded.value||busy.value||materials.value.some(item=>!item.complete));
watch(blocked,value=>emit('status',{blocked:value}),{immediate:true,flush:'sync'});
async function refresh(){
    busy.value=true;
    try{
        const data=await mediaJson(props.baseUrl);
        materials.value=data.media??[];
        loaded.value=true;
    }catch(e){loaded.value=false;error.value=focusErrorMessage(e,'Не удалось загрузить список материалов.');}
    finally{busy.value=false;}
}
onMounted(refresh);
async function select(event){
    const files=Array.from(event.target.files||[]);event.target.value='';
    if(!files.length||busy.value||props.disabled)return;
    busy.value=true;error.value='';
    try{
        for(const file of files){
            if(materials.value.length>=10)throw new Error('Не более 10 материалов.');
            progress.value=0;
            const data=await uploadChunkedMedia(props.baseUrl,file,value=>progress.value=value);
            materials.value=data.media??[];
        }
    }catch(e){
        error.value=focusErrorMessage(e,'Не удалось загрузить файл. Удалите незавершённое вложение и повторите.');
        try{materials.value=(await mediaJson(props.baseUrl)).media??[];loaded.value=true;}catch{loaded.value=false;}
    }finally{progress.value=null;busy.value=false;}
}
async function remove(item){
    if(busy.value||props.disabled)return;
    busy.value=true;error.value='';
    try{materials.value=(await mediaJson(item.delete_url,{method:'DELETE'})).media??[];}
    catch(e){error.value=focusErrorMessage(e,'Не удалось удалить вложение.');}
    finally{busy.value=false;}
}
</script>

<template>
    <div class="space-y-2">
        <div v-if="materials.length" class="grid grid-cols-3 gap-2">
            <div v-for="item in materials" :key="item.id" class="relative min-w-0 overflow-hidden rounded-xl bg-[#F5F5F5]">
                <video v-if="item.complete&&item.mime?.startsWith('video/')" :src="item.url" controls playsinline preload="metadata" class="aspect-square w-full object-contain"></video>
                <a v-else-if="item.complete" :href="item.url" target="_blank" rel="noopener"><img :src="item.url" :alt="item.name" class="aspect-square w-full object-cover"></a>
                <div v-else class="flex aspect-square items-center justify-center p-2 text-center text-xs text-[#A72B2B]">Не загружено</div>
                <button type="button" class="absolute right-1.5 top-1.5 grid size-8 place-items-center rounded-full bg-black/45 text-white" :disabled="busy||disabled" aria-label="Удалить вложение" @click="remove(item)"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                <p class="truncate px-2 py-1 text-[11px] text-[#777]">{{ item.name }}</p>
            </div>
        </div>
        <div class="flex items-center justify-between gap-2">
            <span class="text-[12px] text-[#777]">{{ progress!==null?'Загружаем · '+progress+'%':busy?'Загрузка…':'Фото и видео · '+materials.length+'/10' }}</span>
            <RecommendationMediaPicker :count="materials.length" :disabled="busy||!loaded||disabled" @select="select" />
        </div>
        <p v-if="error" role="alert" class="text-[13px] text-[#A72B2B]">{{ error }} <button v-if="!loaded&&!busy" type="button" class="underline" @click="refresh">Повторить</button></p>
    </div>
</template>
