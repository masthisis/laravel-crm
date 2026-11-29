<?php

namespace App\Filament\Concerns;

use App\Models\CrmCodeList;
use App\Models\CrmDepartment;
use App\Models\CrmNoteCategory;
use App\Models\Customer;
use App\Models\LeadContact;
use App\Services\Customers\CustomerActionRefused;
use App\Services\Customers\CustomerFileService;
use App\Services\Customers\CustomerIdentityResolver;
use App\Services\Customers\LegacyCustomerWriter;
use App\Services\Customers\PwaImpersonationClient;
use App\Services\Legacy\LegacyDisabled;
use App\Services\Legacy\LegacyQueryTimeout;
use App\Services\Legacy\Repositories\LegacySupportRepository;
use App\Services\Phone\PbxService;
use App\Services\Phone\WorkspaceService;
use App\Services\Sms\SmsService;
use App\Support\Persian;
use App\Support\PhoneNormalizer;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Livewire\Attributes\Url;

/**
 * پرونده مشتری, shared by the admin and agent panels (spec 07): search
 * by phone or name, then one file with lazily loaded tabs. A slow or
 * switched-off legacy DB fails one section, never the whole page.
 */
trait ShowsCustomerFile
{
    #[Url(as: 'user')]
    public ?int $userId = null;

    #[Url(as: 'phone')]
    public ?string $phone = null;

    #[Url]
    public string $tab = 'summary';

    public string $term = '';

    /** @var list<array<string, mixed>> */
    public array $results = [];

    public ?string $searchError = null;

    public const TABS = [
        'summary' => 'خلاصه',
        'purchases' => 'خرید و اشتراک',
        'crm' => 'CRM',
        'portfolio' => 'پرتفوی',
        'signals' => 'سیگنال‌ها',
        'tickets' => 'تیکت‌ها',
        'activity' => 'فعالیت',
    ];

    public static function getNavigationLabel(): string
    {
        return 'پرونده مشتری';
    }

    public function getTitle(): string
    {
        return 'پرونده مشتری';
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('customers.view');
    }

    public function search(): void
    {
        $this->results = [];
        $this->searchError = null;

        try {
            $this->results = $this->files()->search($this->term);
        } catch (LegacyQueryTimeout|LegacyDisabled $e) {
            $this->searchError = $e->getMessage();
        }

        // An exact mobile with no account still opens a phone-only file.
        if ($this->results === [] && $this->searchError === null && PhoneNormalizer::canonical($this->term) !== null) {
            $this->openPhone($this->term);
        }
    }

    public function openUser(int $userId): void
    {
        $this->userId = $userId;
        $this->phone = null;
        $this->tab = 'summary';
        $this->results = [];
    }

    public function openPhone(string $phone): void
    {
        $this->userId = null;
        $this->phone = PhoneNormalizer::canonical($phone);
        $this->tab = 'summary';
        $this->results = [];
    }

    public function showTab(string $tab): void
    {
        $this->tab = array_key_exists($tab, self::TABS) ? $tab : 'summary';
    }

    // ---------- Actions (spec 07 §4), each gated by its permission ----------

    public function impersonateAction(): Action
    {
        return Action::make('impersonate')
            ->label('ورود به اپلیکیشن (PWA)')
            ->icon('heroicon-m-arrow-top-right-on-square')
            ->color('warning')
            ->visible(fn () => $this->userId !== null && auth()->user()->can('customers.impersonate') && app(PwaImpersonationClient::class)->configured())
            ->requiresConfirmation()
            ->modalHeading('ورود به‌جای کاربر')
            ->modalDescription('هر کاری انجام دهید به نام کاربر ثبت می‌شود. ورود در تاریخچه پنل ثبت می‌شود.')
            ->action(function () {
                $phone = $this->files()->subject($this->userId, null)['phone'] ?? null;
                $this->runWrite(function () use ($phone) {
                    $url = app(PwaImpersonationClient::class)->link(auth()->user(), $this->userId, (string) $phone, request()->ip());
                    $this->js('window.open('.json_encode($url).', "_blank", "noopener")');

                    return $url;
                }, fn () => null);
            });
    }

    // ---------- The agent's routine actions (spec 04 §3.3): note, reminder, call ----------

    public function addNoteAction(): Action
    {
        return Action::make('addNote')
            ->label('افزودن یادداشت')
            ->icon('heroicon-m-pencil-square')
            ->visible(fn () => $this->userId !== null || $this->phone !== null)
            ->form(fn () => [
                Forms\Components\View::make('filament.pages.customer-file-lead-notes')->viewData(['notes' => $notes = app(WorkspaceService::class)->leadNotes(auth()->user(), $this->leadContactId())])
                    ->visible($notes !== []),
                Forms\Components\TextInput::make('subject')->label('عنوان')->required()->maxLength(255),
                Forms\Components\Select::make('department_id')->label('دپارتمان')->options(fn () => CrmDepartment::query()->pluck('name', 'id')),
                Forms\Components\Select::make('category_id')->label('وضعیت')->options(fn () => CrmNoteCategory::query()->pluck('name', 'id')),
                Forms\Components\Textarea::make('content')->label('متن یادداشت')->required()->rows(4),
            ])
            ->action(function (array $data) {
                app(WorkspaceService::class)->addNote($this->localCustomerId(), auth()->user(), $data['subject'], $data['content'],
                    $data['department_id'] ?? null, $data['category_id'] ?? null, leadContactId: $this->leadContactId());
                Notification::make()->title('یادداشت ثبت شد.')->success()->send();
            });
    }

    /** «ارسال پیام»: an admin-approved template to the file's number; ownership is the service's rule. */
    public function sendSmsAction(): Action
    {
        $sms = app(SmsService::class);
        $needsCode = fn (Forms\Get $get) => (bool) ($sms->templatesFor(auth()->user())->firstWhere('id', (int) $get('template_id'))['needs_discount_code'] ?? false);

        return Action::make('sendSms')
            ->label('ارسال پیام')
            ->icon('heroicon-m-chat-bubble-left')
            ->visible(fn () => $sms->enabled() && $this->smsPhone() !== null)
            ->modalSubmitActionLabel('ارسال')
            ->form(fn () => [
                Forms\Components\Select::make('template_id')->label('الگوی پیام')->required()->live()
                    ->options(fn () => $sms->templatesFor(auth()->user())->pluck('title', 'id'))
                    ->helperText(function (Forms\Get $get) use ($sms) {
                        $t = $sms->templatesFor(auth()->user())->firstWhere('id', (int) $get('template_id'));

                        return $t === null ? null : $t['preview'].' · '.Persian::toPersian((string) $t['parts']).' پارت';
                    }),
                Forms\Components\TextInput::make('discount_code')->label('کد تخفیف')->maxLength(30)->extraInputAttributes(['dir' => 'ltr'])
                    ->datalist($sms->discountSuggestions(auth()->user()))
                    ->visible($needsCode)->required($needsCode),
            ])
            ->action(function (array $data) use ($sms) {
                $result = $sms->send(auth()->user(), (int) $data['template_id'], (string) $this->smsPhone(), null, $data['discount_code'] ?? null);
                Notification::make()->title($result['message'])->{$result['ok'] ? 'success' : 'danger'}()->send();
            });
    }

    /** The number SMS goes to: the open file's own mobile (null = none). */
    protected function smsPhone(): ?string
    {
        return $this->guard(fn () => $this->files()->subject($this->userId, $this->phone))['phone'] ?? null;
    }

    public function setReminderAction(): Action
    {
        return Action::make('setReminder')
            ->label('یادآوری')
            ->icon('heroicon-m-bell')
            ->visible(fn () => $this->userId !== null || $this->phone !== null)
            ->modalSubmitActionLabel('ثبت وضعیت یادآوری')
            ->form([
                Forms\Components\DateTimePicker::make('reminder_at')->label('تاریخ یاداوری')->required()->minDate(now()->startOfDay()),
                Forms\Components\TextInput::make('reminder_note')->label('متن یادداشت')->maxLength(255),
            ])
            ->action(function (array $data) {
                // One reminder per customer, as in legacy: a new one replaces the old (and reopens a done one).
                Customer::query()->whereKey($this->localCustomerId())->update([
                    'reminder_at' => $data['reminder_at'], 'reminder_operator_id' => auth()->id(),
                    'reminder_note' => filled($data['reminder_note'] ?? null) ? $data['reminder_note'] : null, 'reminder_done_at' => null,
                ]);
                Notification::make()->title('یادآوری ثبت شد.')->success()->send();
            });
    }

    public function dialAction(): Action
    {
        return Action::make('dial')
            ->label('تماس')
            ->icon('heroicon-m-phone')
            ->color('success')
            ->visible(fn () => PbxService::enabled() && auth()->user()?->operatorCode() !== null)
            ->action(function () {
                $phone = $this->userId !== null ? ($this->files()->subject($this->userId, null)['phone'] ?? null) : $this->phone;
                $result = app(PbxService::class)->callFromCrm(auth()->user(), (string) $phone);
                if (! ($result['ok'] ?? false)) {
                    Notification::make()->title('تماس برقرار نشد: '.($result['error'] ?? 'خطای پل تلفن'))->danger()->send();
                }
            });
    }

    /** The CRM's mirror row of this legacy account (id = legacy user id), created on first use. */
    /**
     * The local customer row notes and reminders hang on. A file opened by account resolves through the legacy
     * id; a file opened by a bare phone (an unknown caller) finds or creates the row on first use, so nobody has
     * to «register» a number before working with it.
     */
    protected function localCustomerId(): int
    {
        if ($this->userId === null) {
            return $this->customerForPhone()->id;
        }

        $phone = $this->files()->subject($this->userId, null)['phone'] ?? null;

        return app(CustomerIdentityResolver::class)->forLegacyUser($this->userId, $phone)->id;
    }

    /** The lead this file is about (null when the number is no lead, or the legacy read fails): notes attach to it. */
    protected function leadContactId(): ?int
    {
        $subject = $this->guard(fn () => $this->files()->subject($this->userId, $this->phone));

        return $subject === null ? null : LeadContact::forPhones($subject['phones'], $subject['user_id'])?->id;
    }

    private function customerForPhone(): Customer
    {
        return app(CustomerIdentityResolver::class)->ensureForPhone((string) $this->phone, auth()->id());
    }

    /** «ثبت کاربر» for a number with no account: give it a name, other numbers and an address. */
    public function registerAction(): Action
    {
        return Action::make('register')
            ->label('ثبت کاربر')
            ->icon('heroicon-m-user-plus')
            ->color('gray')
            ->visible(fn () => $this->userId === null && $this->phone !== null)
            ->fillForm(function () {
                $c = Customer::findByCanonicalPhone((string) $this->phone);

                return ['name' => $c !== null && $c->name !== $this->phone ? $c->name : '', 'phone2' => $c?->phone2, 'phone3' => $c?->phone3, 'address' => $c?->address];
            })
            ->form([
                Forms\Components\TextInput::make('name')->label('نام')->required()->maxLength(100),
                Forms\Components\TextInput::make('phone2')->label('شماره دوم')->maxLength(20)->extraInputAttributes(['dir' => 'ltr']),
                Forms\Components\TextInput::make('phone3')->label('شماره سوم')->maxLength(20)->extraInputAttributes(['dir' => 'ltr']),
                Forms\Components\TextInput::make('address')->label('آدرس')->maxLength(255),
            ])
            ->action(function (array $data) {
                $this->customerForPhone()->update([
                    'name' => $data['name'],
                    'phone2' => PhoneNormalizer::canonical($data['phone2'] ?? null),
                    'phone3' => PhoneNormalizer::canonical($data['phone3'] ?? null),
                    'address' => $data['address'] ?? null,
                ]);
                Notification::make()->title('اطلاعات ثبت شد.')->success()->send();
            });
    }

    public function replyTicketAction(): Action
    {
        return Action::make('replyTicket')
            ->label('پاسخ به تیکت')
            ->size('sm')
            ->visible(fn () => LegacyCustomerWriter::enabled() && auth()->user()->can('customers.ticket_reply'))
            ->form(fn () => [
                Forms\Components\Select::make('canned')->label('پاسخ آماده')->placeholder('افزودن پاسخ آماده…')
                    ->options(fn () => collect($this->guard(fn () => app(LegacySupportRepository::class)->cannedAnswers()) ?? [])->map(fn ($c) => $c['name'])->all()),
                Forms\Components\Textarea::make('text')->label('متن پیام')->rows(5)->maxLength(5000),
                Forms\Components\Select::make('status')->label('وضعیت تیکت بعد از ارسال')->options(fn () => CrmCodeList::labels('ticket_status'))->default(2)->required()
                    ->helperText('معمولاً «پاسخ داده شده». اگر مشکل حل شده و گفتگو تمام است «بسته شده» را انتخاب کنید. بدون متن هم می‌توانید فقط وضعیت را تغییر دهید.'),
            ])
            ->modalSubmitActionLabel('ارسال پاسخ و به‌روزرسانی وضعیت')
            ->action(function (array $data, array $arguments) {
                $text = (string) ($data['text'] ?? '');
                if (filled($data['canned'] ?? null)) {
                    $text = trim($text."\n".(app(LegacySupportRepository::class)->cannedAnswers()[(int) $data['canned']]['content'] ?? ''));
                }
                $this->runWrite(fn () => app(LegacyCustomerWriter::class)->replyTicket(auth()->user(), (int) $arguments['ticket'], $text, (int) $data['status'], request()->ip(), request()->userAgent()),
                    fn (array $details) => $details['replied'] ? 'پاسخ ثبت شد؛ کاربر آن را در بخش تیکت‌های اپ می‌بیند.' : 'وضعیت تیکت به‌روز شد.');
            });
    }

    /** Run a write and report it; a refusal or a legacy failure becomes an error notification. */
    protected function runWrite(callable $write, callable $message): void
    {
        try {
            $result = $write();
        } catch (CustomerActionRefused|LegacyQueryTimeout|LegacyDisabled $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        if (($text = $message($result)) !== null) {
            Notification::make()->title($text)->success()->send();
        }
    }

    /** A legacy read for a form default; null when legacy fails. */
    protected function guard(callable $read): mixed
    {
        try {
            return $read();
        } catch (LegacyQueryTimeout|LegacyDisabled) {
            return null;
        }
    }

    protected function files(): CustomerFileService
    {
        return app(CustomerFileService::class);
    }

    /**
     * Run one section; a legacy timeout or a disabled legacy DB becomes
     * an error box with "retry" for that section only.
     *
     * @return array{ok: bool, data?: mixed, error?: string}
     */
    protected function section(callable $load): array
    {
        try {
            return ['ok' => true, 'data' => $load()];
        } catch (LegacyQueryTimeout|LegacyDisabled $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        if ($this->userId === null && $this->phone === null) {
            return ['subject' => null];
        }

        $files = $this->files();
        $subject = $this->section(fn () => $files->subject($this->userId, $this->phone));
        if (! $subject['ok'] || $subject['data'] === null) {
            return ['subject' => null, 'openError' => $subject['error'] ?? 'مشتری‌ای با این مشخصات پیدا نشد.'];
        }

        $s = $subject['data'];
        $amounts = $files->canSeeAmounts(auth()->user(), $s);

        return [
            'subject' => $s,
            'tabs' => self::TABS,
            'amounts' => $amounts,
            'header' => $this->section(fn () => $files->header($s)),
            'content' => match ($this->tab) {
                'purchases' => [
                    'purchases' => $this->section(fn () => $files->purchases($s, $amounts)),
                    'subscription' => $this->section(fn () => $files->subscription($s)),
                    'installments' => $this->section(fn () => $files->installments($s, $amounts)),
                ],
                'crm' => ['crm' => $this->section(fn () => $files->crm($s, auth()->user()))],
                'portfolio' => ['portfolio' => $this->section(fn () => $files->portfolio($s))],
                'signals' => ['signals' => $this->section(fn () => $files->signals($s))],
                'tickets' => ['tickets' => $this->section(fn () => $files->tickets($s))],
                'activity' => ['activity' => $this->section(fn () => $files->activity($s))],
                default => [
                    'points' => $this->section(fn () => $files->talkingPoints($s)),
                    'subscription' => $this->section(fn () => $files->subscription($s)),
                ],
            },
        ];
    }
}
