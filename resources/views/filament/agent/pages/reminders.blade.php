<x-filament-panels::page>
    <link rel="stylesheet" href="{{ asset('css/crm-agenda.css') }}?v=2">
    @php
        $fa = fn ($n) => \App\Support\Persian::toPersian((string) $n);
        $cfg = ['needDate' => 'تاریخ یاداوری را وارد کنید', 'needNote' => 'عنوان و متن یادداشت را وارد کنید'];
    @endphp

    <div class="ag-root" x-data="{
            cfg: @js($cfg), busy: false, notes: {}, dlg: { phone: '', name: '', subject: '', content: '', at: '', note: '', err: '', notes: [] },
            open(id, row, name) {
                this.dlg = { phone: row, name: name, subject: '', content: '', at: '', note: '', err: '', notes: this.notes[row] || [] };
                $dispatch('open-modal', { id });
                if (id === 'ag-note' && !this.notes[row]) this.$wire.leadNotes(row).then((l) => { this.notes[row] = l; if (this.dlg.phone === row) this.dlg.notes = l; });
            },
            async saveNote() {
                if (!this.dlg.subject.trim() || !this.dlg.content.trim()) { this.dlg.err = this.cfg.needNote; return; }
                this.busy = true;
                const r = await this.$wire.addNote(this.dlg.phone, this.dlg.subject, this.dlg.content);
                this.busy = false;
                if (!r.ok) { this.dlg.err = r.error; return; }
                if (r.note && this.notes[this.dlg.phone]) this.notes[this.dlg.phone] = [r.note, ...this.notes[this.dlg.phone]];
                this.$dispatch('close-modal', { id: 'ag-note' });
            },
            async saveResched() {
                if (!this.dlg.at) { this.dlg.err = this.cfg.needDate; return; }
                this.busy = true;
                const r = await this.$wire.reschedule(this.dlg.phone, this.dlg.at, this.dlg.note);
                this.busy = false;
                if (!r.ok) { this.dlg.err = r.error; return; }
                this.$dispatch('close-modal', { id: 'ag-resched' });
            },
        }">

        {{-- The one question: who must I call today, and what is overdue? The counts answer it first. --}}
        <div class="ag-strip" role="group" aria-label="یاداوری های روزانه">
            @foreach ($sections as $key => $s)
                <button type="button" wire:click="showOnly('{{ $key }}')" @class(['ag-count', 'is-'.$key, 'is-on' => $only === $key, 'has-rows' => $s['count'] > 0]) aria-pressed="{{ $only === $key ? 'true' : 'false' }}">
                    <b>{{ $fa($s['count']) }}</b><span>{{ $s['label'] }}</span>
                </button>
            @endforeach
        </div>

        <div class="ag-bar">
            <label class="ag-search">
                <input type="search" wire:model.live.debounce.400ms="search" placeholder="جستجو" aria-label="جستجو">
            </label>
            <details class="ag-range" @if ($date_start || $date_end) open @endif>
                <summary>بازه</summary>
                <div class="ag-range-body">
                    <label><span>از تاریخ</span><x-jalali-date wire:model.live="date_start" /></label>
                    <label><span>تا تاریخ</span><x-jalali-date wire:model.live="date_end" /></label>
                </div>
            </details>
        </div>

        <div class="ag-body" wire:loading.class="is-busy" wire:target="search,date_start,date_end,only,expand,markDone,reschedule">
            @if ($total === 0)
                <div class="crm-empty">داده‌ای یافت نشد.</div>
            @endif

            @foreach ($sections as $key => $s)
                @continue($total === 0 || ($only !== '' && $only !== $key))
                @continue($s['count'] === 0 && $key !== 'today')
                <section class="ag-sec is-{{ $key }}" aria-label="{{ $s['label'] }}">
                    <h2 class="ag-sec-h">{{ $s['label'] }} <span>{{ $fa($s['count']) }}</span></h2>
                    @forelse ($s['rows'] as $r)
                        @php
                            $late = $r['at']->lt(now());
                            $fileUrl = $r['customer_id']
                                ? \App\Filament\Agent\Pages\CustomerFile::getUrl(['user' => $r['customer_id']], panel: 'agent')
                                : \App\Filament\Agent\Pages\CustomerFile::getUrl(['phone' => $r['phone']], panel: 'agent');
                            $title = $r['name'] ?: $r['phone'];
                        @endphp
                        <article class="ag-row" wire:key="rem-{{ $r['phone'] }}">
                            <div class="ag-time {{ $key !== 'upcoming' && $late ? 'is-late' : '' }}">
                                <time datetime="{{ $r['at']->toIso8601String() }}">{{ $fa($r['at']->format('H:i')) }}</time>
                                @if ($key !== 'today')<small>{{ $fa(\App\Support\Jalali::format($r['at'])) }}</small>@endif
                            </div>
                            <div class="ag-who">
                                <a href="{{ $fileUrl }}" class="ag-name" @if (! $r['name']) dir="ltr" @endif>{{ $title }}</a>
                                <div class="ag-sub">
                                    @if ($r['name'])<span dir="ltr">{{ $r['phone'] }}</span>@endif
                                    @if ($r['why'])<span class="ag-why">{{ $r['why'] }}</span>@endif
                                </div>
                            </div>
                            <div class="ag-acts">
                                @if ($pbx)
                                    <x-filament::button size="sm" wire:click="dial('{{ $r['phone'] }}')">تماس</x-filament::button>
                                    <a href="{{ $fileUrl }}" class="ag-btn">مشاهده</a>
                                @else
                                    <x-filament::button size="sm" tag="a" :href="$fileUrl">مشاهده</x-filament::button>
                                @endif
                                <button type="button" class="ag-btn" x-on:click="open('ag-note', @js($r['phone']), @js($title))">افزودن یادداشت</button>
                                <button type="button" class="ag-btn" x-on:click="open('ag-resched', @js($r['phone']), @js($title))">یادآوری</button>
                                <button type="button" class="ag-btn" wire:click="markDone('{{ $r['phone'] }}')">انجام شد</button>
                            </div>
                        </article>
                    @empty
                        <div class="crm-empty">داده‌ای یافت نشد.</div>
                    @endforelse
                    @if ($s['count'] > count($s['rows']))
                        <button type="button" class="ag-more" wire:click="expand('{{ $key }}')">نمایش همه</button>
                    @endif
                </section>
            @endforeach
        </div>

        {{-- افزودن یادداشت --}}
        <x-filament::modal id="ag-note" width="md" :close-button="false">
            <x-slot name="heading">افزودن یادداشت</x-slot>
            <p class="ag-dlg-who" x-text="dlg.name"></p>
            <x-lead-notes />
            <label class="ag-lbl" for="ag-subject">عنوان</label>
            <input id="ag-subject" type="text" maxlength="255" x-model="dlg.subject" class="ag-field">
            <label class="ag-lbl" for="ag-content">متن یادداشت</label>
            <textarea id="ag-content" rows="4" x-model="dlg.content" class="ag-field"></textarea>
            <p class="ag-err" x-show="dlg.err" x-text="dlg.err"></p>
            <x-slot name="footer">
                <div class="flex gap-2">
                    <x-filament::button x-on:click="saveNote()" x-bind:disabled="busy">ثبت</x-filament::button>
                    <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'ag-note' })">انصراف</x-filament::button>
                </div>
            </x-slot>
        </x-filament::modal>

        {{-- یادآوری مجدد --}}
        <x-filament::modal id="ag-resched" width="sm" :close-button="false">
            <x-slot name="heading">یادآوری</x-slot>
            <p class="ag-dlg-who" x-text="dlg.name"></p>
            <label class="ag-lbl">تاریخ یاداوری</label>
            <x-jalali-date :time="true" x-model="dlg.at" class="ag-field" />
            <label class="ag-lbl" for="ag-rnote">متن یادداشت</label>
            <input id="ag-rnote" type="text" maxlength="255" x-model="dlg.note" class="ag-field">
            <p class="ag-err" x-show="dlg.err" x-text="dlg.err"></p>
            <x-slot name="footer">
                <div class="flex gap-2">
                    <x-filament::button x-on:click="saveResched()" x-bind:disabled="busy">ثبت وضعیت یادآوری</x-filament::button>
                    <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'ag-resched' })">انصراف</x-filament::button>
                </div>
            </x-slot>
        </x-filament::modal>
    </div>
</x-filament-panels::page>
