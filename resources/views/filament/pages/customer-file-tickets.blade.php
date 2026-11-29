<div class="{{ $box }}">
    <h3 class="an-panel-title">تیکت‌ها</h3>
    <p class="text-xs text-gray-500">«منتظر پاسخ» یعنی تیکت تازه است یا کاربر دوباره پیام داده. تیکت‌های منتظر پاسخ باز نمایش داده می‌شوند؛ بقیه را برای دیدن گفتگو باز کنید.</p>
    @forelse ($tickets as $t)
        <details class="mt-3 rounded-lg border p-3 dark:border-gray-700" @if ($t['waiting']) open @endif wire:key="t-{{ $t['id'] }}">
            <summary class="flex cursor-pointer flex-wrap justify-between gap-2 text-sm">
                <span class="font-medium">#{{ $t['id'] }} — {{ $t['subject'] }}</span>
                <span class="{{ $t['waiting'] ? 'text-warning-600' : 'text-gray-500' }}">{{ $t['waiting'] ? 'منتظر پاسخ' : $t['status_label'] }} · {{ $t['department'] }} · {{ $d($t['date']) }}</span>
            </summary>
            @forelse ($t['messages'] as $m)
                <div class="mt-2 rounded p-2 text-sm {{ $m['from_admin'] ? 'bg-primary-50 dark:bg-primary-950' : 'bg-gray-50 dark:bg-gray-800' }}">
                    <div class="text-xs text-gray-500">{{ $m['from_admin'] ? 'پشتیبانی' : 'کاربر' }} — {{ $d($m['date'], 'Y/m/d H:i') }}</div>
                    <p class="whitespace-pre-line">{{ $m['text'] }}</p>
                </div>
            @empty
                <p class="mt-2 text-sm text-gray-500">پیامی در این تیکت نیست.</p>
            @endforelse
            @can('customers.ticket_reply')
                <div class="mt-2">@if ($this->replyTicketAction->isVisible()) {{ ($this->replyTicketAction)(['ticket' => $t['id']]) }} @endif</div>
            @endcan
        </details>
    @empty
        <p class="mt-2 text-sm text-gray-500">این کاربر تا حالا تیکتی نفرستاده است.</p>
    @endforelse
</div>
