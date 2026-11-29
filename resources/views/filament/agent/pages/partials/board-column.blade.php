@php
    $key = $column['key'];
@endphp
<section @class(['agb-col', 'is-outcome' => $compact, 'is-'.$key]) data-key="{{ $key }}" aria-label="{{ $column['label'] }}"
         :class="{ 'is-over': over === '{{ $key }}' && !refused.includes('{{ $key }}'), 'is-refused': drag && refused.includes('{{ $key }}') }">
    <header class="agb-head">
        <h3>{{ $column['label'] }}</h3>
        <span class="agb-count">{{ $fa($column['count']) }}</span>
    </header>

    <div class="agb-cards">
        @forelse ($column['cards'] as $card)
            @php
                $overdue = $card['follow_up_at'] !== null && $card['follow_up_at']->isPast();
                $title = $card['name'] ?: null;
                $refused = $card['lock'] ? collect($columns)->pluck('key')->all() : array_merge(['bought'], $card['type'] === 'oncall' ? ['none', 'lost', 'waiting'] : []);
                $fileUrl = $card['customer_id']
                    ? \App\Filament\Agent\Pages\CustomerFile::getUrl(['user' => $card['customer_id']], panel: 'agent')
                    : \App\Filament\Agent\Pages\CustomerFile::getUrl(['phone' => $card['phone']], panel: 'agent');
                $orig = $card['invoice']
                    ? \App\Support\Persian::toman($card['invoice']->total).' · '.\App\Support\Jalali::format($card['invoice']->paid_at ?? $card['invoice']->invoice_date)
                    : ($card['follow_up_at']
                        ? 'پیگیری '.\App\Support\Jalali::format($card['follow_up_at'], 'Y/m/d H:i')
                        : ($card['type'] === 'referral' ? 'ارجاع ' : '').\App\Support\Jalali::format($card['at']));
                $waitLate = $card['waiting_days'] !== null && $card['waiting_days'] >= \App\Services\Leads\AgentBoardService::waitingLateDays();
                $when = $card['waiting_days'] !== null ? $fa($card['waiting_days']).' روز' : $orig;
            @endphp
            <article @class(['agb-card', 'is-overdue' => $overdue, 'is-compact' => $compact])
                     data-t="{{ $card['type'] }}" data-i="{{ $card['id'] }}" data-refuse="{{ implode(',', $refused) }}" draggable="true"
                     @if ($card['lock']) title="{{ $card['lock'] }}" @endif>
                <a href="{{ $fileUrl }}" class="agb-name" @if (! $title) dir="ltr" @endif>{{ $title ?? $card['phone'] }}</a>

                @unless ($compact)
                    <div class="agb-line">
                        @if ($title)<span dir="ltr" class="agb-phone">{{ $card['phone'] }}</span>@endif
                        @if ($card['badge'])<span class="agb-src"><i style="background:{{ $card['badge']['color'] }}"></i>{{ $card['badge']['label'] }}</span>@endif
                    </div>
                @endunless

                @if ($card['lock'])
                    <div class="agb-lock"><svg class="agb-ic"><use href="#ic-lock"/></svg>{{ $card['lock'] }}</div>
                @endif

                <div @class(['agb-meta', 'is-money' => (bool) $card['invoice'], 'is-late' => ($overdue && ! $card['invoice']) || $waitLate]) data-when>{{ $when }}</div>

                @if ($sms && $card['type'] === 'referral')
                    @if ($card['last_sms_at'] ?? null)<div class="agb-meta" data-sms>پیامک {{ \App\Support\Jalali::format($card['last_sms_at']) }}</div>@endif
                @endif

                @if ($card['commission'])
                    <div class="agb-comm">پورسانت {{ $card['commission'] }}</div>
                @endif

                @if ($card['note'] && ! $compact)
                    <p class="agb-note">{{ $card['note'] }}</p>
                @endif

                @unless ($compact)
                    <div class="agb-actions">
                        @if ($pbx)
                            <button type="button" class="agb-act is-call" data-act="dial" data-phone="{{ $card['phone'] }}" aria-label="تماس"><svg class="agb-ic"><use href="#ic-call"/></svg><span>تماس</span></button>
                        @endif
                        <button type="button" class="agb-act" data-act="note" aria-label="یادداشت" title="یادداشت"><svg class="agb-ic"><use href="#ic-note"/></svg></button>
                        @if ($sms && $card['type'] === 'referral' && ! $card['lock'])
                            <button type="button" class="agb-act" data-act="sms" aria-label="ارسال پیام" title="ارسال پیام"><svg class="agb-ic"><use href="#ic-sms"/></svg></button>
                        @endif
                        <a class="agb-act" href="{{ $fileUrl }}" aria-label="پرونده مشتری" title="پرونده مشتری"><svg class="agb-ic"><use href="#ic-file"/></svg></a>
                        @unless ($card['lock'])
                            <button type="button" class="agb-act" data-act="move" aria-label="انتقال به" title="انتقال به"><svg class="agb-ic"><use href="#ic-move"/></svg></button>
                        @endunless
                    </div>
                @endunless
            </article>
        @empty
            <p class="agb-empty">داده‌ای یافت نشد.</p>
        @endforelse

        @if ($column['more'])
            <button type="button" class="agb-more" wire:click="expand('{{ $key }}')">نمایش همه</button>
        @endif
    </div>
</section>
