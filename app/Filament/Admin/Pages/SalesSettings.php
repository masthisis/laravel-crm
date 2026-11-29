<?php

namespace App\Filament\Admin\Pages;

use App\Support\CrmSettings;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * «تنظیمات فروش» (sales manager): when commission starts, its default
 * percent, and the «در انتظار پرداخت» days of the agent board.
 *
 * @property Form $form
 */
class SalesSettings extends Page implements HasForms
{
    use InteractsWithForms;

    public const KEYS = ['commission_start_at', 'commission_default_percent', 'waiting_days', 'waiting_late_days'];

    protected static ?string $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationLabel = 'تنظیمات فروش';

    protected static ?string $title = 'تنظیمات فروش';

    protected static ?int $navigationSort = 14;

    protected static string $view = 'filament.admin.pages.sales-settings';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('commission.manage');
    }

    public function mount(): void
    {
        $this->form->fill(collect(self::KEYS)->mapWithKeys(fn (string $k) => [$k => CrmSettings::current($k)])->all());
    }

    public function form(Form $form): Form
    {
        return $form->statePath('data')->schema([
            Forms\Components\Section::make('پورسانت')->schema([
                Forms\Components\DatePicker::make('commission_start_at')->label('شروع محاسبه پورسانت')
                    ->helperText('فقط فاکتورهای پرداخت‌شده از این تاریخ پورسانت دارند. خالی = محاسبه خاموش است.'),
                Forms\Components\TextInput::make('commission_default_percent')->label('درصد پیش‌فرض')->numeric()->minValue(0)->maxValue(100)->suffix('٪')
                    ->helperText('وقتی نه قانون پورسانت، نه منبع و نه نوع لید درصدی ندارند.'),
            ])->columns(2),
            Forms\Components\Section::make('ارجاع روز')->schema([
                Forms\Components\TextInput::make('waiting_days')->label('مهلت «در انتظار پرداخت» (روز)')->numeric()->minValue(1)
                    ->helperText('بعد از این مدت لید به «تماس گرفته نشده» برمی‌گردد.'),
                Forms\Components\TextInput::make('waiting_late_days')->label('قرمز شدن کارت از روز')->numeric()->minValue(1),
            ])->columns(2),
        ]);
    }

    public function save(): void
    {
        CrmSettings::save(array_intersect_key($this->form->getState(), array_flip(self::KEYS)), auth()->id());
        Notification::make()->title('تنظیمات ذخیره شد.')->success()->send();
        $this->mount();
    }
}
