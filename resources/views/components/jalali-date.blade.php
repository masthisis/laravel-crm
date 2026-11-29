{{-- Jalali date / date-time field. Usage: <x-jalali-date wire:model.live="x" /> or x-model="y"; :time="true" adds hour:minute.
     The bound value is always Gregorian ISO (Y-m-d or Y-m-dTH:i; format="filament" => "Y-m-d H:i:s") and input+change fire on pick,
     so wire:model(.live/.debounce), wire:change and Alpine x-model all work. class/id go on the visible field, the rest on the hidden value input.
     Needs public/js/jalali-picker.js + css/jalali-picker.css (both panel providers load them). --}}
@props(['time' => false, 'min' => null, 'max' => null, 'required' => false, 'disabled' => false, 'format' => 'iso', 'placeholder' => null])
<div class="jp-root" wire:ignore x-data="jalaliPicker(@js(['time' => (bool) $time, 'min' => $min ? substr((string) $min, 0, 10) : null, 'max' => $max ? substr((string) $max, 0, 10) : null, 'required' => (bool) $required, 'disabled' => (bool) $disabled, 'format' => $format]))"
     x-on:keydown="key($event)" x-on:focusout="if (open && $event.relatedTarget && ! $root.contains($event.relatedTarget)) close(false)">
    <input type="hidden" x-ref="iso" {{ $attributes->except(['class', 'id']) }}>
    <input type="text" x-ref="field" x-model="text" inputmode="numeric" autocomplete="off" @disabled($disabled)
           placeholder="{{ $placeholder ?? ($time ? '۱۴۰۵/۰۱/۰۱ ۰۹:۰۰' : '۱۴۰۵/۰۱/۰۱') }}"
           @if ($attributes->has('id')) id="{{ $attributes->get('id') }}" @endif
           {{ $attributes->only('class')->class(['jp-field']) }}
           x-bind:class="{ 'jp-invalid': invalid }" x-bind:aria-invalid="invalid"
           aria-haspopup="grid" x-bind:aria-expanded="open"
           x-on:click="show()" x-on:input="invalid = false" x-on:change="typed()"
           x-on:keydown.enter.prevent="typed(); if (open) close(false)">
    <div class="jp-pop" dir="rtl" x-ref="pop" x-show="open" x-cloak x-transition.opacity.duration.100ms
         x-on:click.stop x-on:mousedown.stop role="dialog" aria-label="انتخاب تاریخ">
        <div class="jp-head">
            <button type="button" class="jp-nav" x-on:click="shift(-1)" aria-label="ماه قبل">&rsaquo;</button>
            <select class="jp-month" x-on:change="vm = +$event.target.value; $nextTick(() => place())" aria-label="ماه">
                <template x-for="(n, i) in months" x-bind:key="i"><option x-bind:value="i + 1" x-bind:selected="i + 1 === vm" x-text="n"></option></template>
            </select>
            <input type="text" inputmode="numeric" class="jp-year" aria-label="سال" x-bind:value="fa(vy)"
                   x-on:change="setYear($event.target.value)" x-on:keydown.enter.stop.prevent="setYear($event.target.value)">
            <button type="button" class="jp-nav" x-on:click="shift(1)" aria-label="ماه بعد">&lsaquo;</button>
        </div>
        <div role="grid" x-bind:aria-label="title">
            <div class="jp-row" role="row">
                <template x-for="w in week" x-bind:key="w"><span class="jp-wd" role="columnheader" x-text="w"></span></template>
            </div>
            <template x-for="(row, ri) in weeks" x-bind:key="ri">
                <div class="jp-row" role="row">
                    <template x-for="c in row" x-bind:key="c.k">
                        <button type="button" role="gridcell" class="jp-day" x-text="c.label" x-on:click="pick(c)"
                                x-bind:class="{ 'jp-blank': c.blank, 'jp-sel': c.sel, 'jp-now': c.now }"
                                x-bind:disabled="c.blank || c.off" x-bind:tabindex="c.focus ? 0 : -1"
                                x-bind:aria-selected="c.blank ? null : (c.sel ? 'true' : 'false')" x-bind:aria-label="c.aria"
                                x-bind:aria-hidden="c.blank ? 'true' : null"></button>
                    </template>
                </div>
            </template>
        </div>
        @if ($time)
            <div class="jp-time" dir="ltr">
                <input type="text" inputmode="numeric" maxlength="2" aria-label="ساعت" x-bind:value="fa(String(hh).padStart(2, '0'))" x-on:change="setTime($event.target.value, mm)">
                <span>:</span>
                <input type="text" inputmode="numeric" maxlength="2" aria-label="دقیقه" x-bind:value="fa(String(mm).padStart(2, '0'))" x-on:change="setTime(hh, $event.target.value)">
            </div>
        @endif
        <div class="jp-foot">
            <button type="button" class="jp-link" x-on:click="goToday()">امروز</button>
            @unless ($required)
                <button type="button" class="jp-link" x-on:click="clear()" x-show="iso">حذف</button>
            @endunless
        </div>
    </div>
</div>
