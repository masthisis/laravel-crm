<x-filament-panels::page>
    <link rel="stylesheet" href="{{ asset('css/crm-agenda.css') }}?v=2">
    @php $fa = fn ($n) => \App\Support\Persian::toPersian((string) $n); @endphp

    <div class="ag-root" x-on:keydown.escape.window="if (open) close()"
         x-data="{
            open: false, loading: false, t: null, text: '', busy: false, err: '', dirty: false,
            cm: { phone: '', subject: '', department: '', category: '', content: '', err: '' },
            async show(id) {
                this.open = true; this.loading = true; this.t = null; this.err = ''; this.text = '';
                this.t = await this.$wire.thread(id);
                this.loading = false;
                this.$nextTick(() => this.$refs.reply && this.$refs.reply.focus());
            },
            close() { this.open = false; if (this.dirty) { this.dirty = false; this.$wire.$refresh(); } },
            async send() {
                if (!this.text.trim()) { this.err = 'متن پاسخ را وارد کنید'; return; }
                this.busy = true;
                const r = await this.$wire.reply(this.t.id, this.text);
                this.busy = false;
                if (!r.ok) { this.err = r.error; return; }
                this.t.messages.push(r.message); this.text = ''; this.err = ''; this.dirty = true;
                this.$nextTick(() => { const l = this.$refs.log; l.scrollTop = l.scrollHeight; });
            },
            async compose() {
                if (!this.cm.phone.trim() || !this.cm.subject.trim() || !this.cm.content.trim()) { this.cm.err = 'شماره، عنوان و متن یادداشت را وارد کنید'; return; }
                this.busy = true;
                const r = await this.$wire.compose(this.cm.phone, this.cm.subject, this.cm.department || null, this.cm.category || null, this.cm.content);
                this.busy = false;
                if (!r.ok) { this.cm.err = r.error; return; }
                this.cm = { phone: '', subject: '', department: '', category: '', content: '', err: '' };
                this.$dispatch('close-modal', { id: 'ag-compose' });
            },
         }">

        {{-- The one question: what did I write and what needs a reply? --}}
        <div class="ag-bar">
            <div class="ag-kpis">
                <button type="button" wire:click="$toggle('needs_reply')" @class(['ag-kpi', 'is-alert' => $awaiting > 0, 'is-on' => $needs_reply]) aria-pressed="{{ $needs_reply ? 'true' : 'false' }}">
                    <b>{{ $fa($awaiting) }}</b><span>نیاز به پاسخ</span>
                </button>
                <div class="ag-kpi"><b>{{ $fa($today) }}</b><span>امروز</span></div>
            </div>
            <label class="ag-search">
                <input type="search" wire:model.live.debounce.400ms="search" placeholder="جستجو" aria-label="جستجو">
            </label>
            <x-filament::button x-on:click="$dispatch('open-modal', { id: 'ag-compose' })">افزودن یادداشت</x-filament::button>
        </div>

        <div class="ag-filters">
            <div class="ag-seg" role="group" aria-label="نوع">
                @foreach (['' => 'همه', 'note' => 'یادداشت', 'call' => 'وضعیت تماس'] as $k => $label)
                    <button type="button" wire:click="$set('kind', '{{ $k }}')" @class(['is-on' => $kind === $k]) aria-pressed="{{ $kind === $k ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </div>
            <select wire:model.live="department_id" aria-label="دپارتمان" class="ag-field"><option value="">دپارتمان</option>@foreach ($departments as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
            <select wire:model.live="category_id" aria-label="وضعیت" class="ag-field"><option value="">وضعیت</option>@foreach ($categories as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
            <label class="ag-date"><span>از تاریخ</span><x-jalali-date wire:model.live="date_start" class="ag-field" /></label>
            <label class="ag-date"><span>تا تاریخ</span><x-jalali-date wire:model.live="date_end" class="ag-field" /></label>
            @if ($leadFilter)<span class="ag-tag">{{ trim($leadFilter->name.' '.$leadFilter->family) ?: $leadFilter->phone }}</span>@endif
            @if ($filtered)<button type="button" class="ag-btn" wire:click="resetFilters">پاک کردن فیلترها</button>@endif
        </div>

        <div class="ag-body" wire:loading.class="is-busy" wire:target="search,kind,needs_reply,department_id,category_id,date_start,date_end,resetFilters,loadMore">
            @forelse ($notes as $n)
                @php
                    $waiting = $n->replies_count > 0 && $n->last_by !== null && (int) $n->last_by !== auth()->id();
                    $orphan = ! $n->customer_id || $n->customer === null;
                @endphp
                <article @class(['ag-note', 'is-waiting' => $waiting]) wire:key="note-{{ $n->id }}">
                    <div class="ag-note-main">
                        <button type="button" class="ag-subject" x-on:click="show({{ $n->id }})">{{ $n->subject }}</button>
                        @if ($n->last_message)<p class="ag-preview">{{ $n->last_message }}</p>@endif
                        <div class="ag-sub">
                            @if ($orphan)
                                <span>—</span>
                            @else
                                <a href="{{ \App\Filament\Agent\Pages\CustomerFile::getUrl(['user' => $n->customer_id], panel: 'agent') }}" class="ag-name">{{ $n->customer->name ?: $n->customer->phone }}</a>
                            @endif
                            @if ($n->leadContact)
                                <a href="{{ \App\Filament\Agent\Pages\Notes::getUrl(['lead' => $n->lead_contact_id]) }}" class="ag-name" title="{{ trim($n->leadContact->name.' '.$n->leadContact->family) ?: $n->leadContact->phone }}">یادداشت‌های لید</a>
                            @endif
                            @if ($n->status === \App\Models\CrmNote::STATUS_CALL_NOTE)<span class="ag-tag">وضعیت تماس</span>@endif
                            @if ($departments[$n->department_id] ?? null)<span>{{ $departments[$n->department_id] }}</span>@endif
                            @if ($categories[$n->category_id] ?? null)<span>{{ $categories[$n->category_id] }}</span>@endif
                        </div>
                    </div>
                    <div class="ag-note-side">
                        <time>{{ $fa(\App\Support\Jalali::format($n->created_at, 'Y/m/d H:i')) }}</time>
                        @if ($waiting)<span class="ag-flag">نیاز به پاسخ</span>@endif
                        @if ($n->replies_count > 1)<span class="ag-replies">{{ $fa($n->replies_count - 1) }} پاسخ</span>@endif
                    </div>
                </article>
            @empty
                <div class="crm-empty">داده‌ای یافت نشد.</div>
            @endforelse
            @if ($more)
                <button type="button" class="ag-more" wire:click="loadMore">نمایش بیشتر</button>
            @endif
        </div>

        {{-- Thread panel --}}
        <div class="ag-scrim" x-show="open" x-cloak x-transition.opacity.duration.150ms x-on:click="close()"></div>
        <aside class="ag-panel" x-show="open" x-cloak x-transition:enter.duration.150ms role="dialog" aria-modal="true" aria-label="گفتگو">
            <header class="ag-panel-h">
                <div>
                    <h2 x-text="t ? 'موضوع : ' + t.subject : ''"></h2>
                    <p x-show="t && t.customer"><a :href="t ? t.url : null" x-show="t && t.url" x-text="t && t.customer"></a><span x-show="t && !t.url" x-text="t && t.customer"></span></p>
                </div>
                <button type="button" class="ag-btn" x-on:click="close()">بستن</button>
            </header>
            <p class="ag-panel-load" x-show="loading">…</p>
            <div class="ag-log" x-ref="log">
                <template x-for="m in (t ? t.messages : [])" :key="m.id">
                    <div class="ag-msg" :class="m.mine ? 'is-mine' : ''">
                        <div class="ag-msg-h"><b x-text="m.who"></b><time x-text="m.at"></time></div>
                        <p x-text="m.text"></p>
                    </div>
                </template>
            </div>
            <form class="ag-reply" x-on:submit.prevent="send()" x-show="t && t.id">
                <textarea x-ref="reply" rows="3" x-model="text" class="ag-field" placeholder="پاسخ را بنویسید" aria-label="پاسخ"></textarea>
                <p class="ag-err" x-show="err" x-text="err"></p>
                <x-filament::button type="submit" x-bind:disabled="busy">ارسال پاسخ</x-filament::button>
            </form>
        </aside>

        {{-- افزودن یادداشت --}}
        <x-filament::modal id="ag-compose" width="md" :close-button="false">
            <x-slot name="heading">افزودن یادداشت</x-slot>
            <label class="ag-lbl" for="ag-c-phone">شماره</label>
            <input id="ag-c-phone" type="tel" dir="ltr" inputmode="tel" x-model="cm.phone" class="ag-field">
            <label class="ag-lbl" for="ag-c-subject">عنوان</label>
            <input id="ag-c-subject" type="text" maxlength="255" x-model="cm.subject" class="ag-field">
            <label class="ag-lbl" for="ag-c-dep">دپارتمان</label>
            <select id="ag-c-dep" x-model="cm.department" class="ag-field"><option value=""></option>@foreach ($departments as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
            <label class="ag-lbl" for="ag-c-cat">وضعیت</label>
            <select id="ag-c-cat" x-model="cm.category" class="ag-field"><option value=""></option>@foreach ($categories as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
            <label class="ag-lbl" for="ag-c-content">متن یادداشت</label>
            <textarea id="ag-c-content" rows="4" x-model="cm.content" class="ag-field"></textarea>
            <p class="ag-err" x-show="cm.err" x-text="cm.err"></p>
            <x-slot name="footer">
                <div class="flex gap-2">
                    <x-filament::button x-on:click="compose()" x-bind:disabled="busy">ثبت</x-filament::button>
                    <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'ag-compose' })">انصراف</x-filament::button>
                </div>
            </x-slot>
        </x-filament::modal>
    </div>
</x-filament-panels::page>
