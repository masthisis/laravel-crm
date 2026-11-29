<x-filament-panels::page>
    <form wire:submit.prevent="calculate" class="grid grid-cols-2 gap-4 md:grid-cols-4">
        <div>
            <label class="text-sm font-medium text-gray-950 dark:text-white ">ارجاع از</label>
            <x-jalali-date wire:model="referral_from" class="mt-1 w-full an-input" />
        </div>
        <div>
            <label class="text-sm font-medium text-gray-950 dark:text-white ">ارجاع تا</label>
            <x-jalali-date wire:model="referral_to" class="mt-1 w-full an-input" />
        </div>
        <div>
            <label class="text-sm font-medium text-gray-950 dark:text-white ">خرید از</label>
            <x-jalali-date wire:model="purchase_from" class="mt-1 w-full an-input" />
        </div>
        <div>
            <label class="text-sm font-medium text-gray-950 dark:text-white ">خرید تا</label>
            <x-jalali-date wire:model="purchase_to" class="mt-1 w-full an-input" />
        </div>
        <div>
            <label class="text-sm font-medium text-gray-950 dark:text-white ">تعریف خرید</label>
            <select wire:model="purchase_kind" class="mt-1 w-full an-input">
                <option value="order">سفارش پرداخت‌شده</option>
                <option value="subscription">اشتراک اپلیکیشن</option>
            </select>
        </div>
        <div>
            <label class="text-sm font-medium text-gray-950 dark:text-white ">نما</label>
            <select wire:model="report_view" class="mt-1 w-full an-input">
                <option value="history">سابقه ارجاع</option>
                <option value="owner">مسئول هنگام خرید</option>
            </select>
        </div>
        <div>
            <label class="text-sm font-medium text-gray-950 dark:text-white ">گروه‌بندی</label>
            <select wire:model="grouping" class="mt-1 w-full an-input">
                <option value="agent">به تفکیک کارشناس</option>
                <option value="source">به تفکیک منبع لید</option>
                @if ($this->operatorId() === null)
                    <option value="source_agent">به تفکیک منبع لید و کارشناس</option>
                @endif
                <option value="weekly">هفتگی</option>
                <option value="monthly">ماهانه (شمسی)</option>
            </select>
        </div>
        <div class="flex items-end">
            <x-filament::button type="submit">محاسبه گزارش</x-filament::button>
        </div>
    </form>

    @if ($calculated)
        <div class="mt-6 overflow-x-auto">
            @if (count($rows) === 0)
                <p class="crm-empty">داده‌ای یافت نشد.</p>
            @else
                <table class="crm-table">
                    <thead>
                        <tr>
                            <th>{{ match ($grouping) { 'agent' => 'کارشناس', 'source' => 'منبع لید', 'source_agent' => 'منبع لید / کارشناس', default => 'دوره' } }}</th>
                            <th>لیدهای ارجاع‌شده</th>
                            <th>تبدیل‌شده</th>
                            <th>خریداران</th>
                            <th>نرخ تبدیل</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td>
                                    @if ($row['color'] ?? null)
                                        <span style="display:inline-block;width:.6rem;height:.6rem;border-radius:9999px;margin-inline-end:.5rem;background:{{ $row['color'] }}"></span>
                                    @endif
                                    {{ $row['label'] }}
                                </td>
                                <td>{{ $row['referred'] }}</td>
                                <td>{{ $row['converted'] }}</td>
                                <td>{{ $row['buyers'] }}</td>
                                <td>{{ $row['rate'] }}٪</td>
                            </tr>
                        @endforeach
                        @php
                            $totalReferred = array_sum(array_column($rows, 'referred'));
                            $totalConverted = array_sum(array_column($rows, 'converted'));
                        @endphp
                        <tr>
                            <td class="font-semibold">جمع کل</td>
                            <td class="font-semibold">{{ $totalReferred }}</td>
                            <td class="font-semibold">{{ $totalConverted }}</td>
                            <td class="font-semibold">{{ array_sum(array_column($rows, 'buyers')) }}</td>
                            <td class="font-semibold">{{ $totalReferred > 0 ? round($totalConverted / $totalReferred * 100, 1) : 0 }}٪</td>
                        </tr>
                    </tbody>
                </table>
            @endif
        </div>
    @endif
</x-filament-panels::page>
