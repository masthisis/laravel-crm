@php
    use App\Support\Jalali;
    use App\Support\Persian;
    $d = fn ($v, $f = 'Y/m/d') => $v ? Jalali::format($v, $f) : '—';
    $money = fn ($v) => $v === null ? '—' : Persian::toman($v);
    $box = 'an-panel';
    $th = 'text-right';
    $td = '';
@endphp

<x-filament-panels::page>
    {{-- Search (spec 07 §1) --}}
    <form wire:submit="search" class="{{ $box }}">
        <label class="text-sm font-medium">شماره موبایل یا نام مشتری</label>
        <div class="mt-2 flex gap-2">
            <input type="text" wire:model="term" autofocus
                   placeholder="با هر نگارشی: ۰۹۱۲…، ۹۱۲…، ‎+98912… یا با ارقام فارسی."
                   class="w-full an-input">
            <x-filament::button type="submit">جستجو</x-filament::button>
        </div>
        <p class="mt-1 text-xs text-gray-500">موبایل با هر نگارشی، چند رقم اول شماره، یا نام و نام خانوادگی. </p>
        @if ($searchError)
            <p class="mt-2 text-sm text-danger-600">{{ $searchError }}</p>
        @endif
        @if ($results !== [])
            <ul class="mt-3 divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($results as $r)
                    <li wire:key="r-{{ $r['user_id'] }}">
                        <button type="button" wire:click="openUser({{ $r['user_id'] }})" class="flex w-full justify-between px-2 py-2 text-right hover:bg-gray-50 dark:hover:bg-gray-800">
                            <span>{{ $r['name'] }}</span>
                            <span dir="ltr" class="text-gray-500">{{ $r['phone'] }}</span>
                        </button>
                    </li>
                @endforeach
            </ul>
        @elseif ($term !== '' && ! $searchError && $subject === null)
            <p class="mt-2 text-sm text-gray-500">مشتری‌ای با این مشخصات پیدا نشد.</p>
        @endif
    </form>

    @isset($openError)
        <div class="{{ $box }} text-danger-600">{{ $openError }}</div>
    @endisset

    @if ($subject)
        {{-- Header --}}
        @php $h = $header; @endphp
        <div class="{{ $box }}">
            @if (! $h['ok'])
                <p class="text-danger-600">{{ $h['error'] }} <x-filament::link wire:click="$refresh" tag="button">دریافت دوباره اطلاعات</x-filament::link></p>
            @else
                @php $h = $h['data']; @endphp
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h2 class="text-xl font-bold">{{ $h['name'] }}
                            @if ($h['blocked']) <span class="rounded bg-danger-100 px-2 text-xs text-danger-700">مسدود</span> @endif
                        </h2>
                        <p class="mt-1 text-sm text-gray-500" dir="ltr">{{ implode(' · ', $h['phones']) }}</p>
                        @unless ($h['has_account'])
                            <p class="mt-1 text-sm text-warning-600">بدون حساب کاربری</p>
                        @endunless
                    </div>
                    @include('filament.pages.customer-file-actions', ['h' => $h])
                </div>
                <dl class="mt-4 grid grid-cols-2 gap-3 text-sm md:grid-cols-4">
                    <div><dt class="text-gray-500">عضویت</dt><dd>{{ $d($h['signup']) }}</dd></div>
                    <div><dt class="text-gray-500">آخرین ورود</dt><dd>{{ $d($h['lastlogin'], 'Y/m/d H:i') }}</dd></div>
                    <div><dt class="text-gray-500">کارشناس مسئول</dt><dd>{{ $h['crm_owner'] ?? '—' }} @if ($h['owner_assigned_at']) <span class="text-gray-500">({{ $d($h['owner_assigned_at']) }})</span> @endif</dd></div>
                    <div><dt class="text-gray-500">یادآوری</dt><dd>{{ $d($h['reminder_at'], 'Y/m/d H:i') }} @if ($h['reminder_operator']) — {{ $h['reminder_operator'] }} @endif</dd></div>
                    <div><dt class="text-gray-500">احراز هویت</dt><dd>{{ $h['kyc'] ? 'احراز هویت شده' : 'احراز هویت نشده' }}</dd></div>
                    <div><dt class="text-gray-500">آیدی تلگرام</dt><dd>{{ $h['telegram'] ?: 'ندارد' }}</dd></div>
                    @if ($amounts && $h['has_account'])
                        <div><dt class="text-gray-500">کیف پول</dt><dd>{{ $money($h['wallet']) }}</dd></div>
                        <div><dt class="text-gray-500">کیف پول معرفی</dt><dd>{{ $money($h['wallet_referral']) }}</dd></div>
                    @endif
                </dl>
            @endif
        </div>

        {{-- Tabs --}}
        <x-filament::tabs>
            @foreach ($tabs as $key => $label)
                <x-filament::tabs.item :active="$tab === $key" wire:click="showTab('{{ $key }}')">{{ $label }}</x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>

        @php
            $failed = collect($content)->first(fn ($s) => ! $s['ok']);
        @endphp
        @if ($failed)
            <div class="{{ $box }} text-danger-600">{{ $failed['error'] }}
                <x-filament::link wire:click="$refresh" tag="button">دریافت دوباره اطلاعات</x-filament::link>
            </div>
        @else
            @include('filament.pages.customer-file-'.($tab === 'summary' ? 'summary' : $tab), array_map(fn ($s) => $s['data'], $content) + compact('d', 'money', 'box', 'th', 'td', 'amounts'))
        @endif
    @endif
</x-filament-panels::page>
