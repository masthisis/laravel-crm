<x-filament-panels::page>
    @php
        $pbx = \App\Services\Phone\PbxService::enabled();
        $sms = app(\App\Services\Sms\SmsService::class)->enabled();
        $fa = fn ($n) => \App\Support\Persian::toPersian((string) $n);
        $work = collect($columns)->whereNotIn('key', ['bought', 'lost']);
        $outcomes = collect($columns)->whereIn('key', ['bought', 'lost']);
        $cfg = [
            'columns' => collect($columns)->map(fn ($c) => ['key' => $c['key'], 'label' => $c['label']])->values()->all(),
            'empty' => 'داده‌ای یافت نشد.',
            'lockClosed' => \App\Services\Leads\AgentBoardService::WHY_CLOSED,
            'needDate' => 'تاریخ یاداوری را وارد کنید',
            'needReason' => 'دوره و دلیل را انتخاب کنید',
            'needNote' => 'عنوان و متن یادداشت را وارد کنید',
            'needTemplate' => 'یک الگو را انتخاب کنید',
            'badCode' => 'کد تخفیف فقط شامل حروف انگلیسی، عدد، خط تیره و زیرخط (۲ تا ۳۰ نویسه) باشد.',
            'smsOn' => 'پیامک',
            'labels' => \App\Services\Sms\SmsPlaceholders::labels(),
        ];
        // Icons are defined ONCE here and referenced by every card (<use>), instead of 4 inline SVGs per card.
        $icons = [];
        foreach (['arrows-right-left' => 'move', 'identification' => 'file', 'pencil-square' => 'note', 'phone' => 'call', 'chat-bubble-left' => 'sms', 'lock-closed' => 'lock', 'magnifying-glass' => 'search'] as $file => $id) {
            $svg = @file_get_contents(base_path("vendor/blade-ui-kit/blade-heroicons/resources/svg/m-{$file}.svg"));
            if ($svg !== false && preg_match('/<svg[^>]*>(.*)<\/svg>/s', $svg, $m)) {
                $icons[$id] = trim($m[1]);
            }
        }
    @endphp

    <svg width="0" height="0" style="position:absolute" aria-hidden="true">
        @foreach ($icons as $id => $inner)
            <symbol id="ic-{{ $id }}" viewBox="0 0 20 20" fill="currentColor">{!! $inner !!}</symbol>
        @endforeach
    </svg>

    <div class="agb-root" x-data="agentBoard(@js($cfg))" x-on:keydown.escape.window="menu = null">
        {{-- Toolbar: one row --}}
        <div class="agb-bar">
            <div class="agb-seg" role="group" aria-label="بازه">
                @foreach (['today' => 'امروز', 'week' => 'این هفته', 'all' => 'همه'] as $k => $label)
                    <button type="button" wire:click="$set('period', '{{ $k }}')" @class(['is-on' => $period === $k]) aria-pressed="{{ $period === $k ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </div>
            <button type="button" wire:click="$toggle('due_only')" @class(['agb-due', 'is-on' => $due_only, 'has-due' => $due > 0]) aria-pressed="{{ $due_only ? 'true' : 'false' }}">
                پیگیری‌های امروز <b>{{ $fa($due) }}</b>
            </button>
            <label class="agb-search">
                <svg class="agb-ic"><use href="#ic-search"/></svg>
                <input type="search" wire:model.live.debounce.500ms="search" placeholder="جستجوی شماره یا نام" aria-label="جستجوی شماره یا نام">
            </label>
            <button type="button" class="agb-why" x-on:click="$dispatch('open-modal', { id: 'board-rules' })">چرا نمی‌توانم این کارت را جابه‌جا کنم؟</button>
        </div>

        {{-- The board: one set of drag handlers for every card --}}
        <div class="agb" :class="{ 'is-dragging': drag }"
             x-on:dragstart="start($event)" x-on:dragend="end()" x-on:dragover="hover($event)" x-on:drop="drop($event)" x-on:click="click($event)">
            <div class="agb-work">
                @foreach ($work as $column)
                    @include('filament.agent.pages.partials.board-column', ['column' => $column, 'compact' => false])
                @endforeach
            </div>
            <div class="agb-rail">
                @foreach ($outcomes as $column)
                    @include('filament.agent.pages.partials.board-column', ['column' => $column, 'compact' => true])
                @endforeach
            </div>
        </div>

        {{-- One shared «انتقال به» menu for every card --}}
        <div class="agb-menu" x-show="menu" x-cloak x-transition.opacity.duration.100ms
             :style="menu ? `top:${menu.top}px; right:${menu.right}px` : ''" x-on:click.outside="menu = null" role="menu">
            @foreach ($cfg['columns'] as $c)
                @continue($c['key'] === 'bought')
                <button type="button" role="menuitem" x-show="allowed('{{ $c['key'] }}')" x-on:click="pick('{{ $c['key'] }}')">{{ $c['label'] }}</button>
            @endforeach
        </div>

        {{-- پیگیری مجدد --}}
        <x-filament::modal id="board-follow" width="sm" :close-button="false">
            <x-slot name="heading">پیگیری مجدد</x-slot>
            <label class="agb-lbl" for="board-follow-at">تاریخ یاداوری</label>
            <x-jalali-date :time="true" x-model="dlg.at" id="board-follow-at" class="agb-field" />
            <p class="agb-err" x-show="dlg.err" x-text="dlg.err"></p>
            <x-slot name="footer">
                <div class="flex gap-2">
                    <x-filament::button x-on:click="saveFollow()" x-bind:disabled="busy">ثبت وضعیت یادآوری</x-filament::button>
                    <x-filament::button color="gray" x-on:click="shut('follow')">انصراف</x-filament::button>
                </div>
            </x-slot>
        </x-filament::modal>

        {{-- عدم خرید --}}
        <x-filament::modal id="board-reject" :close-button="false">
            <x-slot name="heading">عدم خرید</x-slot>
            <label class="agb-lbl" for="board-reject-course">دوره</label>
            <select id="board-reject-course" x-model="dlg.course" class="agb-field">
                <option value="">— انتخاب کنید —</option>
                @foreach (\App\Models\CrmCodeList::labels('reject_course') as $code => $label)
                    <option value="{{ $code }}">{{ $label }}</option>
                @endforeach
            </select>
            <label class="agb-lbl" for="board-reject-reason">دلیل</label>
            <select id="board-reject-reason" x-model="dlg.reason" class="agb-field">
                <option value="">— انتخاب کنید —</option>
                @foreach (\App\Models\CrmCodeList::labels('reject_reason') as $code => $label)
                    <option value="{{ $code }}">{{ $label }}</option>
                @endforeach
            </select>
            <p class="agb-err" x-show="dlg.err" x-text="dlg.err"></p>
            <x-slot name="footer">
                <div class="flex gap-2">
                    <x-filament::button color="danger" x-on:click="saveReject()" x-bind:disabled="busy">ثبت عدم خرید</x-filament::button>
                    <x-filament::button color="gray" x-on:click="shut('reject')">انصراف</x-filament::button>
                </div>
            </x-slot>
        </x-filament::modal>

        {{-- یادداشت --}}
        <x-filament::modal id="board-note" :close-button="false">
            <x-slot name="heading">افزودن یادداشت</x-slot>
            <x-lead-notes />
            <label class="agb-lbl" for="board-note-subject">عنوان</label>
            <input id="board-note-subject" type="text" maxlength="255" x-model="dlg.subject" class="agb-field">
            <label class="agb-lbl" for="board-note-content">متن یادداشت</label>
            <textarea id="board-note-content" rows="4" x-model="dlg.content" class="agb-field"></textarea>
            <p class="agb-err" x-show="dlg.err" x-text="dlg.err"></p>
            <x-slot name="footer">
                <div class="flex gap-2">
                    <x-filament::button x-on:click="saveNote()" x-bind:disabled="busy">ثبت</x-filament::button>
                    <x-filament::button color="gray" x-on:click="shut('note')">انصراف</x-filament::button>
                </div>
            </x-slot>
        </x-filament::modal>

        @if ($sms)
        {{-- ارسال پیام: the agent only picks an approved template; the preview is read-only --}}
        <x-filament::modal id="board-sms" :close-button="false">
            <x-slot name="heading">ارسال پیام</x-slot>
            <p x-show="dlg.loading" class="agb-empty">در حال بارگذاری...</p>
            <p class="agb-err" x-show="dlg.sms && !dlg.sms.can" x-text="dlg.sms && dlg.sms.why"></p>
            <div class="agb-tpls" role="radiogroup" aria-label="الگوی پیام" x-on:change="dlg.err = ''" x-show="dlg.sms && dlg.sms.can" x-cloak>
                <template x-for="t in (dlg.sms ? dlg.sms.templates : [])" :key="t.id">
                    <label class="agb-tpl" :class="{ 'is-on': dlg.tid === t.id }">
                        <input type="radio" name="board-sms-tpl" :value="t.id" x-model.number="dlg.tid">
                        <span class="agb-tpl-body">
                            <b x-text="t.title"></b>
                            <span class="agb-tpl-text" x-text="smsText(t)"></span>
                            <small x-text="fa(smsParts(smsText(t))) + ' پارت'"></small>
                        </span>
                    </label>
                </template>
                <p class="agb-empty" x-show="dlg.sms && dlg.sms.can && !dlg.sms.templates.length">داده‌ای یافت نشد.</p>
            </div>
            <template x-if="smsNeedsCode()">
                <div>
                    <label class="agb-lbl" for="board-sms-code">کد تخفیف</label>
                    <input id="board-sms-code" type="text" dir="ltr" maxlength="30" autocomplete="off" list="board-sms-codes" x-model="dlg.code" x-on:input="dlg.err = ''" class="agb-field">
                    <datalist id="board-sms-codes"><template x-for="c in dlg.sms.suggestions" :key="c"><option :value="c"></option></template></datalist>
                </div>
            </template>
            <p class="agb-err" x-show="dlg.err" x-text="dlg.err"></p>
            <x-slot name="footer">
                <div class="flex gap-2">
                    <x-filament::button x-on:click="sendSms()" x-bind:disabled="busy || !dlg.tid">ارسال</x-filament::button>
                    <x-filament::button color="gray" x-on:click="shut('sms')">انصراف</x-filament::button>
                </div>
            </x-slot>
        </x-filament::modal>
        @endif

        {{-- چرا نمی‌توانم این کارت را جابه‌جا کنم؟ --}}
        <x-filament::modal id="board-rules" width="md">
            <x-slot name="heading">چرا نمی‌توانم این کارت را جابه‌جا کنم؟</x-slot>
            <ul class="agb-rules">
                <li>ستون «خرید» فقط با پرداخت فاکتور با کد شما پر می‌شود؛ کارت را به آن نمی‌توان کشید.</li>
                <li>کارت‌های «خرید» و «عدم خرید» بسته‌اند و جابه‌جا نمی‌شوند.</li>
                <li>«شماره ها» را نمی‌توان به «تماس گرفته نشده»، «در انتظار پرداخت» یا «عدم خرید» برد.</li>
                <li>«در انتظار پرداخت»: با پرداخت فاکتور با کد شما به «خرید» می‌رود و اگر ۱۴ روز پرداخت نشود به «تماس گرفته نشده» برمی‌گردد.</li>
                <li>کارت ایجنت دیگر را نمی‌توان جابه‌جا کرد.</li>
                <li>برای «عدم خرید» دوره و دلیل ثبت می‌شود.</li>
            </ul>
        </x-filament::modal>
    </div>
</x-filament-panels::page>
