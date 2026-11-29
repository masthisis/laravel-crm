<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Clusters\PanelSettings;
use App\Services\Legacy\LegacyConnectionTester;
use App\Services\Sms\SmsIrProvider;
use App\Support\CrmSettings;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * «تنظیمات توسعه‌دهنده» (developer only): the connection to alireza3_new
 * with a test button, and the other technical settings. Saved values
 * override .env; secrets are stored encrypted and never shown again.
 *
 * @property Form $form
 */
class DeveloperSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $cluster = PanelSettings::class;

    protected static ?string $navigationIcon = 'heroicon-o-wrench-screwdriver';

    protected static ?string $navigationLabel = 'تنظیمات توسعه‌دهنده';

    protected static ?string $title = 'تنظیمات توسعه‌دهنده';

    protected static ?string $slug = 'developer';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.admin.pages.developer-settings';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('system.settings');
    }

    public function mount(): void
    {
        $this->form->fill(collect(CrmSettings::FIELDS)->keys()->mapWithKeys(fn (string $k) => [$k => CrmSettings::current($k)])->all());
    }

    public function form(Form $form): Form
    {
        $secret = fn (string $key, string $label) => Forms\Components\TextInput::make($key)->label($label)->password()->revealable()
            ->placeholder(CrmSettings::isSet($key) ? 'تنظیم شده؛ خالی = بدون تغییر' : 'تنظیم نشده');

        return $form->statePath('data')->schema([
            Forms\Components\Section::make('اتصال به پایگاه داده قدیمی (alireza3_new)')
                ->description('کاربر فقط‌خواندنی. با «آزمایش اتصال» قبل از ذخیره بررسی کنید.')
                ->schema([
                    Forms\Components\Toggle::make('legacy_enabled')->label('اتصال فعال باشد')->columnSpanFull(),
                    Forms\Components\TextInput::make('legacy_host')->label('میزبان')->required(),
                    Forms\Components\TextInput::make('legacy_port')->label('پورت')->numeric()->required(),
                    Forms\Components\TextInput::make('legacy_database')->label('نام پایگاه داده')->required(),
                    Forms\Components\TextInput::make('legacy_username')->label('نام کاربری')->required(),
                    $secret('legacy_password', 'رمز عبور'),
                    Forms\Components\TextInput::make('legacy_timeout')->label('حداکثر زمان هر کوئری (ثانیه)')->numeric()->minValue(1)->maxValue(120),
                ])->columns(2),
            Forms\Components\Section::make('کاربر پاسخ تیکت')
                ->description('فقط INSERT روی rayan_ticket_sub و UPDATE روی rayan_ticket_group. خالی = دکمه پاسخ تیکت نمایش داده نمی‌شود.')
                ->schema([
                    Forms\Components\TextInput::make('legacy_write_username')->label('نام کاربری'),
                    $secret('legacy_write_password', 'رمز عبور'),
                ])->columns(2),
            Forms\Components\Section::make('هماهنگ‌سازی')->schema([
                Forms\Components\TextInput::make('status_lookback_days')->label('بازه بررسی تغییر وضعیت (روز)')->numeric()->minValue(1)
                    ->helperText('تأیید و پرداخت فقط روی ردیف‌های ساخته‌شده در این بازه دیده می‌شود.'),
                Forms\Components\TextInput::make('webinar_product_id')->label('شناسه محصول وبینار در اپلیکیشن')->numeric(),
                $secret('event_secret', 'کلید امضای رویدادها (اختیاری)'),
            ])->columns(3),
            Forms\Components\Section::make('اپلیکیشن (PWA)')->schema([
                Forms\Components\TextInput::make('pwa_url')->label('نشانی اپلیکیشن')->url(),
                Forms\Components\TextInput::make('pwa_api_url')->label('نشانی API اپلیکیشن')->url(),
                $secret('pwa_impersonation_secret', 'کلید ورود به‌جای کاربر'),
            ])->columns(3),
            Forms\Components\Section::make('پیامک (sms.ir)')
                ->description('«آزمایش پیامک» فقط اعتبار حساب را می‌خواند و پیامکی نمی‌فرستد. الگوهای پیامکی در «مدیریت ← الگوهای پیامکی» تعریف می‌شوند.')
                ->schema([
                    $secret('sms_api_key', 'کلید API'),
                    Forms\Components\TextInput::make('sms_base_url')->label('نشانی سرویس')->url(),
                    Forms\Components\TextInput::make('sms_daily_limit')->label('سقف روزانه هر کارشناس')->numeric()->minValue(0),
                ])->columns(3),
        ]);
    }

    public function save(): void
    {
        CrmSettings::save($this->form->getState(), auth()->id());
        Notification::make()->title('تنظیمات ذخیره شد.')->success()->send();
        $this->mount();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('testConnection')
                ->label('آزمایش اتصال')
                ->icon('heroicon-m-signal')
                ->color('gray')
                ->action(fn () => $this->testConnection()),
            Action::make('testSms')
                ->label('آزمایش پیامک')
                ->icon('heroicon-m-chat-bubble-left-ellipsis')
                ->color('gray')
                ->action(function () {
                    $key = filled($this->data['sms_api_key'] ?? null) ? $this->data['sms_api_key'] : config('crm.sms.api_key');
                    if (blank($key)) {
                        Notification::make()->title('کلید API پیامک تنظیم نشده است.')->danger()->send();

                        return;
                    }
                    $r = app(SmsIrProvider::class)->credit((string) $key, (string) (($this->data['sms_base_url'] ?? null) ?: config('crm.sms.base_url')));
                    Notification::make()->title('سرویس پیامک')->body($r['message'])->{$r['ok'] ? 'success' : 'danger'}()->persistent()->send();
                }),
        ];
    }

    /** Tries the values in the form (not yet saved); a blank password means the saved one. */
    public function testConnection(): void
    {
        $d = $this->data;
        $base = config('database.connections.legacy');
        $read = ['host' => $d['legacy_host'] ?? null, 'port' => $d['legacy_port'] ?? null, 'database' => $d['legacy_database'] ?? null,
            'username' => $d['legacy_username'] ?? null, 'password' => filled($d['legacy_password'] ?? null) ? $d['legacy_password'] : $base['password']] + $base;

        $tester = app(LegacyConnectionTester::class);
        $result = $tester->test($read);
        Notification::make()->title('کاربر فقط‌خواندنی')->body($result['message'])->{$result['ok'] ? 'success' : 'danger'}()->persistent()->send();

        if (filled($d['legacy_write_username'] ?? null)) {
            $write = ['username' => $d['legacy_write_username'],
                'password' => filled($d['legacy_write_password'] ?? null) ? $d['legacy_write_password'] : config('database.connections.legacy_write.password')] + $read;
            $w = $tester->test($write, checkTables: false);
            Notification::make()->title('کاربر پاسخ تیکت')->body($w['message'])->{$w['ok'] ? 'success' : 'danger'}()->persistent()->send();
        }
    }
}
