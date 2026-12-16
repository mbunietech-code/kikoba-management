@props(['name', 'options', 'selected' => null])
{{-- Member picker with type-to-search. options: [ ['id' => ..., 'label' => 'Name — UG-001'], ... ]. Supports x-model. --}}
<div x-data="{
        query: '',
        value: @js((string) $selected),
        options: @js(collect($options)->values()),
        get matches() {
            const words = this.query.toLowerCase().split(/\s+/).filter(Boolean);
            return this.options.filter(o => words.every(w => o.label.toLowerCase().includes(w)));
        },
        search() {
            if (this.matches.length === 1) this.value = this.matches[0].id;
            else if (! this.matches.some(o => o.id === this.value)) this.value = '';
        },
    }"
    x-modelable="value" {{ $attributes->class('grid gap-1.5') }}>
    <input type="search" x-model="query" x-on:input="search()" x-on:keydown.enter.prevent
           class="k-input" autocomplete="off"
           placeholder="{{ t('common.searchMembers') }}" aria-label="{{ t('common.searchMembers') }}">
    <select name="{{ $name }}" x-model="value" required class="k-input pr-8">
        <option value="">{{ t('savings.chooseMember') }}</option>
        <template x-for="option in matches" :key="option.id">
            <option :value="option.id" x-text="option.label" :selected="option.id === value"></option>
        </template>
    </select>
    <span x-show="matches.length === 0" x-cloak class="text-[12px] text-neutral-500">{{ t('common.noData') }}</span>
</div>
