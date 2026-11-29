<div class="flex flex-wrap gap-2">
    {{-- Rendering an action directly ignores ->visible(); check it here. --}}
    @foreach (['dialAction', 'addNoteAction', 'sendSmsAction', 'setReminderAction', 'registerAction', 'impersonateAction'] as $name)
        @if ($this->{$name}->isVisible())
            {{ $this->{$name} }}
        @endif
    @endforeach
</div>
@unless (\App\Services\Customers\LegacyCustomerWriter::enabled())
    <p class="mt-1 text-xs text-gray-500">ویرایش اطلاعات، ثبت پرداخت قسط و پاسخ به تیکت از CRM فعال نیست (اتصال نوشتن به دیتابیس اصلی تنظیم نشده است)</p>
@endunless
