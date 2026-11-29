<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Pages\CustomerFile;
use App\Filament\Admin\Resources\LeadResource\Pages;
use App\Models\CrmCodeList;
use App\Models\LeadEntry;
use App\Models\LeadSource;
use App\Models\User;
use App\Models\UtmLink;
use App\Services\Leads\ReferralService;
use App\Support\Jalali;
use App\Support\Persian;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Colors\Color;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * The lead list (spec 05 §2): every entry from the sources the CRM
 * collects (adapters, file imports, «لید جدید»), with only the filters
 * the managers act on, and ارجاع to agents (05 §5). Advanced user
 * filtering is not here on purpose: leads come from sources, not from
 * querying users.
 */
class LeadResource extends Resource
{
    protected static ?string $model = LeadEntry::class;

    protected static ?string $modelLabel = 'لید';

    protected static ?string $pluralModelLabel = 'لیدها';

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('leads.view_all');
    }

    public static function canCreate(): bool
    {
        return false; // «لید جدید» is a header action into an existing source
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereNotNull('contact_id')->with(['source', 'contact.ownerOperator']);
    }

    /** 05 §2: open = no owner, or the entry arrived after the owner was assigned. */
    public static function scopeOpen(Builder $query): Builder
    {
        return $query->whereHas('contact', fn (Builder $q) => $q->whereNull('owner_operator_id')
            ->orWhereColumn('lead_contacts.owner_assigned_at', '<', 'lead_entries.captured_at'));
    }

    /** @param  list<int|string>  $values */
    private static function whereFacet(Builder $query, string $field, array $values): Builder
    {
        return $query->whereHas('facets', fn (Builder $f) => $f->where('field', $field)->whereIn('value', array_map('strval', $values)));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('captured_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('نام')->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('name', 'like', "%{$search}%")
                        ->orWhereHas('contact', fn (Builder $c) => $c->where('phone', 'like', ltrim(Persian::digits($search) ?? '', '0').'%'))),
                Tables\Columns\TextColumn::make('contact.phone')->label('موبایل'),
                Tables\Columns\TextColumn::make('source.name')->label('منبع لید')->badge()
                    ->color(fn (LeadEntry $r) => Color::hex($r->source?->color ?? '#64748B')),
                Tables\Columns\TextColumn::make('captured_at')->label('تاریخ ثبت')->sortable()
                    ->formatStateUsing(fn ($state) => Jalali::format($state, 'Y/m/d H:i')),
                Tables\Columns\TextColumn::make('contact.ownerOperator.name')->label('کارشناس')->placeholder('ارجاع نشده')
                    ->description(fn (LeadEntry $r) => $r->contact?->owner_assigned_at ? Jalali::format($r->contact->owner_assigned_at) : null),
                Tables\Columns\TextColumn::make('contact.last_purchase_at')->label('آخرین خرید')->placeholder('خرید نکرده')
                    ->formatStateUsing(fn ($state) => Jalali::format($state))
                    ->description(fn (LeadEntry $r) => implode('، ', (array) ($r->contact?->last_purchase_items ?? [])) ?: null),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('source_id')->label('منبع لید')
                    ->options(fn () => LeadSource::query()->where('driver', LeadSource::DRIVER_STORED)->orderBy('sort')->pluck('name', 'id')),
                Tables\Filters\SelectFilter::make('utm_link')->label('لینک UTM')->multiple()->searchable()
                    ->options(fn () => UtmLink::query()->orderByDesc('legacy_id')->pluck('display_name', 'legacy_id')->map(fn ($name, $id) => $name ?: 'لینک #'.$id))
                    ->query(fn (Builder $query, array $data) => $query->when($data['values'] ?? [], fn ($q, $ids) => self::whereFacet($q, 'link_id', $ids))),
                Tables\Filters\SelectFilter::make('identification_type')->label('نوع شناسایی')
                    ->options(fn () => CrmCodeList::labels('utm_identification'))
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $type) => self::whereFacet($q, 'identification_type', [$type]))),
                Tables\Filters\Filter::make('captured')->label('تاریخ ثبت')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('از تاریخ'),
                        Forms\Components\DatePicker::make('until')->label('تا تاریخ'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->where('captured_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->where('captured_at', '<', Carbon::parse($d)->addDay()))),
                Tables\Filters\SelectFilter::make('owner')->label('کارشناس')
                    ->options(fn () => ['none' => 'ارجاع نشده'] + User::query()->eligibleOperators()->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'none' => $query->whereHas('contact', fn ($c) => $c->whereNull('owner_operator_id')),
                        default => $query->whereHas('contact', fn ($c) => $c->where('owner_operator_id', (int) $data['value'])),
                    }),
                Tables\Filters\Filter::make('open')->label('ارجاع نشده')->toggle()->default()
                    ->query(fn (Builder $query) => self::scopeOpen($query)),
                Tables\Filters\TernaryFilter::make('purchased')->label('خرید')
                    ->trueLabel('خرید کرده')->falseLabel('خرید نکرده')
                    ->queries(
                        true: fn (Builder $query) => $query->whereHas('contact', fn ($c) => $c->where('paid_orders_count', '>', 0)),
                        false: fn (Builder $query) => $query->whereHas('contact', fn ($c) => $c->where('paid_orders_count', 0)),
                    ),
            ])
            ->actions([
                Tables\Actions\Action::make('file')->label('پرونده مشتری')->icon('heroicon-m-identification')
                    ->url(fn (LeadEntry $r) => CustomerFile::getUrl(['phone' => $r->contact?->phone])),
            ])
            ->bulkActions([
                self::referAction(),
            ]);
        // No checkIfRecordIsSelectableUsing: getEloquentQuery() already drops contact-less entries,
        // and that callback makes Filament load every matching row to count selectables (OOM on real data).
    }

    /** «ارجاع به کارشناس فروش»: single or round robin, with the 30-day duplicate confirm (05 §5). */
    public static function referAction(): Tables\Actions\BulkAction
    {
        return Tables\Actions\BulkAction::make('refer')
            ->label('ارجاع انتخاب‌شده‌ها')
            ->icon('heroicon-m-arrow-right-circle')
            ->visible(fn () => (bool) auth()->user()?->can('leads.assign'))
            ->modalHeading('ارجاع به کارشناس فروش')
            ->form([
                Forms\Components\Select::make('operators')->label('کارشناس')->multiple()->required()
                    ->options(fn () => User::query()->eligibleOperators()->pluck('name', 'id'))
                    ->helperText('با چند کارشناس، لیدها نوبتی بین آن‌ها پخش می‌شوند.'),
                Forms\Components\TextInput::make('note')->label('توضیح برای کارشناس (اختیاری)')->maxLength(255),
                Forms\Components\Checkbox::make('force')->label('ارجاع در هر صورت')
                    ->helperText('لیدهایی که در ۳۰ روز اخیر ارجاع شده‌اند هم دوباره ارجاع شوند.'),
            ])
            ->action(function (Collection $records, array $data) {
                try {
                    $result = app(ReferralService::class)->assignMany(
                        $records->pluck('id')->all(), array_map('intval', $data['operators']),
                        $data['note'] ?? null, (bool) ($data['force'] ?? false), auth()->id(), 'لیست لیدها');
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }
                $assigned = $result['assigned'];
                $duplicates = $result['duplicates'];

                if ($duplicates > 0) {
                    // A duplicate holds back its whole source (05 §5 step 4): say how many were not referred.
                    Notification::make()->title($result['skipped'].' لید ارجاع نشد: '.$duplicates.' مورد در ۳۰ روز اخیر ارجاع شده‌اند.')
                        ->body('برای ارجاع آن‌ها، دوباره با گزینه «ارجاع در هر صورت» ارجاع دهید.')->warning()->persistent()->send();
                }
                if ($assigned > 0) {
                    Notification::make()->title($assigned.' لید ارجاع شد و در CRM کارشناس قرار گرفت.')->success()->send();
                }
            })
            ->deselectRecordsAfterCompletion();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLeads::route('/'),
            'view' => Pages\ViewLead::route('/{record}'),
        ];
    }
}
