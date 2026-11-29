<?php

namespace App\Filament\Admin\Resources\LeadResource\Pages;

use App\Filament\Admin\Pages\CustomerFile;
use App\Filament\Admin\Resources\LeadResource;
use App\Models\CrmReferral;
use App\Models\LeadAssignment;
use App\Models\LeadContact;
use App\Models\LeadEntry;
use App\Models\LeadReferralContext;
use App\Models\User;
use App\Services\Customers\CustomerFileService;
use App\Services\Customers\CustomerIdentityResolver;
use App\Services\Leads\EngagementService;
use App\Services\Leads\ReferralService;
use App\Services\Legacy\LegacyDisabled;
use App\Services\Legacy\LegacyQueryTimeout;
use App\Services\Legacy\LegacyUtmReader;
use App\Services\Phone\WorkspaceService;
use App\Support\Jalali;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use RuntimeException;

/** The record page of a lead: one LeadContact seen through the entry that was clicked. */
class ViewLead extends ViewRecord
{
    protected static string $resource = LeadResource::class;

    private function contact(): LeadContact
    {
        return $this->getRecord()->contact;
    }

    public function getTitle(): string
    {
        return trim((string) $this->contact()->name) ?: $this->contact()->phone;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('edit')->label('ویرایش')->color('gray')
                ->visible(fn () => (bool) auth()->user()?->can('leads.assign'))
                ->fillForm(fn () => ['name' => $this->contact()->name])
                ->form([Forms\Components\TextInput::make('name')->label('نام')->maxLength(255)])
                ->action(function (array $data) {
                    $this->contact()->update(['name' => $data['name'] ?: null]);
                    Notification::make()->title('ذخیره شد.')->success()->send();
                }),
            Action::make('addNote')->label('افزودن یادداشت')->icon('heroicon-m-pencil-square')->color('gray')
                ->form([
                    Forms\Components\TextInput::make('subject')->label('عنوان')->required()->maxLength(255),
                    Forms\Components\Textarea::make('content')->label('متن یادداشت')->required()->rows(4),
                ])
                ->action(function (array $data) {
                    $customer = app(CustomerIdentityResolver::class)->ensureForPhone($this->contact()->phone, auth()->id());
                    if ($customer === null) {
                        Notification::make()->title('شماره نامعتبر است')->danger()->send();

                        return;
                    }
                    app(WorkspaceService::class)->addNote($customer->id, auth()->user(), $data['subject'], $data['content'], leadContactId: $this->contact()->id);
                    Notification::make()->title('یادداشت ثبت شد.')->success()->send();
                }),
            Action::make('refer')->label('ارجاع')->icon('heroicon-m-arrow-right-circle')
                ->visible(fn () => (bool) auth()->user()?->can('leads.assign'))
                ->form([
                    Forms\Components\Select::make('operator')->label('کارشناس')->required()
                        ->options(fn () => User::query()->eligibleOperators()->pluck('name', 'id')),
                    Forms\Components\TextInput::make('note')->label('توضیح برای کارشناس (اختیاری)')->maxLength(255),
                ])
                ->action(function (array $data) {
                    $latest = $this->contact()->entries()->orderByDesc('captured_at')->orderByDesc('id')->first();
                    try {
                        // Explicit reassign from the record page: duplicate window skipped.
                        app(ReferralService::class)->assignMany([$latest->id], [(int) $data['operator']], $data['note'] ?? null, true, auth()->id(), 'پرونده لید');
                    } catch (RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }
                    Notification::make()->title('لید ارجاع شد.')->success()->send();
                    $this->redirect(LeadResource::getUrl('view', ['record' => $this->getRecord()]));
                }),
        ];
    }

    /**
     * The organic first touch and this visit's touch the site recorded for
     * the clicked entry (source_attribution), read live; nothing is copied.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function touches(): array
    {
        /** @var LeadEntry $entry */
        $entry = $this->getRecord();
        if ($entry->source === null || ! ctype_digit((string) $entry->origin_ref)) {
            return [null, null];
        }

        try {
            $row = app(LegacyUtmReader::class)->attributionFor($entry->source->slug, (int) $entry->origin_ref);
        } catch (LegacyDisabled|LegacyQueryTimeout) {
            return [null, null];
        }
        if ($row === null) {
            return [null, null];
        }

        $touch = fn (string $p) => implode(' · ', array_filter([
            $row->{$p.'_channel'} ?? null, $row->{$p.'_source'} ?? null, $row->{$p.'_referrer_host'} ?? null, $row->{$p.'_path'} ?? null,
            filled($row->{$p.'_at'} ?? null) ? Jalali::format(Carbon::parse($row->{$p.'_at'}, 'UTC')->setTimezone(config('app.timezone')), 'Y/m/d H:i') : null,
        ], 'filled')) ?: null;

        return [$touch('ft'), $touch('vt')];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        $c = $this->contact();
        $engagement = app(EngagementService::class)->profile($c);
        $fmt = fn ($d) => Jalali::format($d, 'Y/m/d H:i');
        $mono = fn (TextEntry $e) => $e->extraAttributes(['dir' => 'ltr', 'style' => 'text-align:right']);

        $lines = fn (array $rows) => implode("\n", $rows) ?: 'داده‌ای یافت نشد.';

        $entries = $c->entries()->with(['source', 'facets'])->orderByDesc('captured_at')->get()->map(fn (LeadEntry $e) => implode(' · ', array_filter([
            $e->source?->name, $fmt($e->captured_at),
            $e->facets->map(fn ($f) => "{$f->field}: {$f->value}")->implode('، '),
        ])))->all();

        $assignments = LeadAssignment::query()->where('contact_id', $c->id)->with(['operator', 'referral.context'])->latest('id')->get()
            ->map(fn (LeadAssignment $a) => implode(' · ', array_filter([
                $a->operator?->name ?? $a->operator_code, $fmt($a->created_at), $a->note,
                $a->referral?->status === CrmReferral::STATUS_CLOSED ? 'بسته شده' : null,
                ($t = $a->referral?->context)?->trigger_label ? 'منبع ارجاع: '.$t->trigger_label : null,
            ])))->all();

        $notes = array_map(fn (array $n) => '<p class="mb-3"><b>'.e(implode(' · ', [$n['author'] ?? '—', $n['when'], $n['subject']])).'</b>'
            .($n['text'] !== '' ? '<br>'.e($n['text']) : '').'</p>', app(WorkspaceService::class)->leadNotes(auth()->user(), $c->id, 50));

        $customer = $c->customer_id;
        $purchases = [];
        $purchaseError = null;
        if ($customer !== null) {
            try {
                $files = app(CustomerFileService::class);
                $orders = $files->purchases($files->subject($customer, $c->phone), true)['orders'];
                $purchases = array_map(fn ($o) => implode(' · ', array_filter([
                    $o['status_label'], $fmt($o['date']), implode('، ', array_column($o['items'], 'name')), number_format((int) $o['total']),
                ])), $orders);
            } catch (LegacyQueryTimeout|LegacyDisabled $e) {
                $purchaseError = 'اطلاعات خرید در دسترس نیست';
            }
        }

        [$firstTouch, $visitTouch] = $this->touches();

        return $infolist->state([])->schema([
            Section::make($this->getTitle())->schema([
                $mono(TextEntry::make('phone')->label('موبایل')->state($c->phone)),
                TextEntry::make('owner')->label('کارشناس')->state($c->ownerOperator?->name)->placeholder('ارجاع نشده'),
                TextEntry::make('customer')->label('پرونده مشتری')->state($customer !== null ? 'مشاهده پرونده' : null)->placeholder('مشتری نشده')
                    ->url($customer !== null ? CustomerFile::getUrl(['user' => $customer]) : null),
            ])->columns(3),
            Section::make('تعامل')->schema([
                TextEntry::make('first')->label('اولین تعامل')->state($engagement['first'] ? $engagement['first']['label'].' · '.$fmt($engagement['first']['at']) : null)->placeholder('—'),
                TextEntry::make('latest')->label('تعامل مجدد')->state($engagement['latest'] ? $engagement['latest']['label'].' · '.$fmt($engagement['latest']['at']) : null)->placeholder('—'),
                TextEntry::make('trigger')->label('منبع ارجاع')->placeholder('—')
                    ->state(LeadReferralContext::query()->where('contact_id', $c->id)->latest('crm_referral_id')->value('trigger_label')),
            ])->columns(3),
            Section::make('کانال ورود')->schema([
                TextEntry::make('first_touch')->label('اولین ورود')->state($firstTouch)->placeholder('ثبت نشده'),
                TextEntry::make('visit_touch')->label('ورودی این بازدید')->state($visitTouch)->placeholder('ثبت نشده'),
            ])->columns(2),
            Section::make('ثبت‌ها')->schema([TextEntry::make('entries')->hiddenLabel()->state($lines($entries))->listWithLineBreaks()]),
            Section::make('یادداشت‌های لید')->schema([TextEntry::make('lead_notes')->hiddenLabel()->html()->state(new HtmlString($notes === [] ? 'داده‌ای یافت نشد.' : implode('', $notes)))]),
            Section::make('ارجاع‌ها')->schema([TextEntry::make('assignments')->hiddenLabel()->state($lines($assignments))->listWithLineBreaks()]),
            Section::make('خریدها')->schema([TextEntry::make('purchases')->hiddenLabel()
                ->state($purchaseError ?? ($customer === null ? 'داده‌ای یافت نشد.' : $lines($purchases)))]),
        ]);
    }
}
