@props(['label', 'model', 'options', 'placeholder' => 'Все', 'hint' => null, 'legacy' => '', 'value' => ''])
<div x-data="{
        open:false, query:'', active:-1, above:false, listHeight:192, viewportListener:null,
        init() {
            this.viewportListener = () => { if(this.open) this.positionList(); };
            window.visualViewport?.addEventListener('resize',this.viewportListener);
            window.visualViewport?.addEventListener('scroll',this.viewportListener);
        },
        destroy() {
            window.visualViewport?.removeEventListener('resize',this.viewportListener);
            window.visualViewport?.removeEventListener('scroll',this.viewportListener);
        },
        positionList() {
            const anchor=this.$refs.anchor.getBoundingClientRect();
            const scroll=this.$el.closest('[data-sheet-scroll]')?.getBoundingClientRect();
            const viewport=window.visualViewport;
            const top=Math.max(scroll?.top ?? 0,viewport?.offsetTop ?? 0);
            const bottom=Math.min(scroll?.bottom ?? window.innerHeight,viewport ? viewport.offsetTop+viewport.height : window.innerHeight);
            const below=Math.max(0,bottom-anchor.bottom-8);
            const above=Math.max(0,anchor.top-top-8);
            this.above=below<204 && above>below;
            this.listHeight=Math.max(0,Math.min(192,(this.above?above:below)-16));
        },
        model:@js($model),
        legacyModel:@js(match($model){'apartmentId'=>'apartment','employeeId'=>'employee',default=>null}),
        options:@js(array_values($options)),
        get selectedId() { return String($wire.$get(this.model) ?? '') },
        get legacyName() { return this.legacyModel ? ($wire.$get(this.legacyModel) || '') : '' },
        get selectedName() {
            return this.options.find(option => String(option.id) === this.selectedId)?.name || this.legacyName || (this.selectedId ? '#'+this.selectedId : '');
        },
        get matches() {
            const term = this.query.trim().toLocaleLowerCase();
            return this.options.filter(option => option.name.toLocaleLowerCase().includes(term));
        },
        get rows() {
            return [{id:'',name:@js($placeholder)},...this.matches];
        },
        begin() {
            if(this.open) return;
            this.query=''; this.active=-1; this.positionList(); this.open=true; this.$nextTick(()=>this.positionList());
        },
        close() { this.open=false; this.query=''; this.active=-1; },
        choose(id) {
            this.close();
            if(this.legacyModel && this.legacyName) $wire.$set(this.legacyModel,'',false);
            $wire.$set(this.model,String(id));
            this.$refs.input.blur();
        },
        step(direction) {
            this.begin();
            this.active = Math.max(0, Math.min(this.rows.length-1, this.active+direction));
            this.$nextTick(() => {
                const row=document.getElementById(this.$id('filter-list')+'-'+this.active);
                const list=this.$refs.list;
                if(!row || !list) return;
                const bounds=row.getBoundingClientRect(), area=list.getBoundingClientRect();
                if(bounds.top<area.top) list.scrollTop-=area.top-bounds.top;
                else if(bounds.bottom>area.bottom) list.scrollTop+=bounds.bottom-area.bottom;
            });
        }
    }" x-id="['filter-input','filter-list']" @click.outside="close()"
    @focusout="if(!$el.contains($event.relatedTarget)) close()"
    @keydown.escape="if(open){$event.stopPropagation();$event.preventDefault();close();$refs.input.blur()}"
    @resize.window="if(open) positionList()" @scroll.window.capture="if(open) positionList()"
    class="relative min-w-0" :class="open ? 'z-30' : 'z-0'">
    <label :for="$id('filter-input')" class="mb-2 flex items-baseline gap-2">
        <span class="text-[13px] font-medium leading-5 text-[#777777]">{{ $label }}</span>
        @if($hint)<span class="text-[12px] text-[#999999]">{{ $hint }}</span>@endif
    </label>
    <div x-ref="anchor" class="relative">
        <div class="overflow-hidden rounded-[24px] bg-[#F2F2F2]">
        <div class="flex min-h-12 items-center gap-2 px-4">
            <input x-ref="input" :id="$id('filter-input')" type="text" role="combobox"
                aria-autocomplete="list" :aria-expanded="open" :aria-controls="$id('filter-list')"
                :aria-activedescendant="open && active>=0 ? $id('filter-list')+'-'+active : null"
                autocomplete="off" maxlength="160"
                :value="open ? query : selectedName" :placeholder="open && selectedName ? selectedName : @js($placeholder)"
                @focus="begin()" @click="begin()"
                @input="query=$event.target.value;open=true;active=-1"
                @keydown.arrow-down.prevent="step(1)" @keydown.arrow-up.prevent="step(-1)"
                @keydown.enter="if(open){$event.preventDefault();if(active>=0)choose(rows[active].id)}"
                class="min-w-0 flex-1 border-0 bg-transparent p-0 text-[14px] leading-5 text-[#2A1F1A] outline-none placeholder:text-[#777777] focus:outline-none focus:ring-0">
            <button x-cloak x-show="selectedName || query" type="button" aria-label="Очистить {{ $label }}"
                @mousedown.prevent @click="choose('')" class="tris-mobile-press grid size-7 shrink-0 place-items-center rounded-full bg-[#E4E4E4] text-[#777777]">
                <x-heroicon-o-x-mark class="size-4"/>
            </button>
            <button type="button" aria-label="Выбрать: {{ $label }}" @mousedown.prevent
                @click="if(open){close();$refs.input.blur()}else{begin();$refs.input.focus()}"
                class="tris-mobile-press grid size-7 shrink-0 place-items-center text-[#777777]">
                <x-heroicon-o-chevron-down class="size-[18px] transition-transform duration-150" x-bind:class="open ? 'rotate-180' : ''"/>
            </button>
        </div>
        </div>
        <div x-cloak x-show="open && listHeight>0" x-transition.opacity.duration.120ms
            :class="above ? 'bottom-full mb-1' : 'top-full mt-1'"
            class="absolute inset-x-0 z-40 rounded-[24px] border border-[#E9E9E9] bg-white p-2 shadow-[0_8px_28px_rgba(0,0,0,0.13)]">
            <div x-ref="list" :id="$id('filter-list')" role="listbox" aria-label="{{ $label }}" class="overflow-y-auto overscroll-contain" :style="{maxHeight:listHeight+'px'}">
                <template x-for="(option,index) in rows" :key="option.id">
                    <div role="option" :id="$id('filter-list')+'-'+index" :aria-selected="selectedId===String(option.id) && !legacyName"
                        @mousedown.prevent @click="choose(option.id)"
                        :class="active===index ? 'bg-[#F2F2F2]' : ''"
                        class="flex min-h-11 cursor-pointer items-center gap-2 rounded-[16px] px-3 py-2 text-[14px]">
                        <span class="min-w-0 flex-1 break-words" x-text="option.name"></span>
                        <span x-show="selectedId===String(option.id) && !legacyName"><x-heroicon-o-check class="size-4 shrink-0"/></span>
                    </div>
                </template>
                <p x-show="matches.length===0" class="px-3 py-2 text-[13px] text-[#777777]">Ничего не найдено</p>
            </div>
        </div>
    </div>
</div>
