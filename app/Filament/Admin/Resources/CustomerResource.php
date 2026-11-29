<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Pages\CustomerFile;
use App\Filament\Admin\Resources\CustomerResource\Pages;
use App\Models\CrmInvoice;
use App\Models\Customer;
use App\Models\User;
use App\Support\Jalali;
use App\Support\Persian;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Browsable customer list over the local customers mirror. List only:
 * edits happen in پرونده مشتری. The owner is the agent on the customer's
 * lead contact (lead_contacts.customer_id + owner_operator_id).
 */
class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static ?string $modelLabel = 'مشتری';

    protected static ?string $pluralModelLabel = 'مشتریان';

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('customers.view');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('leadContacts.ownerOperator')
            ->addSelect([
                // Paid invoices only (status 2); crm_invoices.customer_id is indexed.
                'last_purchase_at' => CrmInvoice::query()
                    ->selectRaw('max(paid_at)')
                    ->whereColumn('customer_id', 'customers.id')
                    ->where('status', CrmInvoice::STATUS_PAID),
            ])
            ->addSelect('customers.*');
    }

    protected static function fileUrl(Customer $record): string
    {
        return CustomerFile::getUrl(['user' => $record->id]);
    }

    /** Whether the owner filter is offered (the agent list is already scoped to one owner). */
    protected static function ownerFilters(): array
    {
        return [
            Tables\Filters\SelectFilter::make('owner')->label('کارشناس')
                ->options(fn () => User::query()->eligibleOperators()->pluck('name', 'id')->all())
                ->query(fn (Builder $query, array $data) => ($data['value'] ?? '') === ''
                    ? $query
                    : $query->whereHas('leadContacts', fn (Builder $c) => $c->where('owner_operator_id', (int) $data['value']))),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(25)
            ->paginationPageOptions([25, 50, 100])
            ->recordUrl(fn (Customer $r) => static::fileUrl($r))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('نام')->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->where(fn (Builder $q) => $q->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', '%'.ltrim(Persian::digits($search) ?? '', '0').'%'))),
                Tables\Columns\TextColumn::make('phone')->label('موبایل')->extraAttributes(['dir' => 'ltr'])->placeholder('—'),
                Tables\Columns\TextColumn::make('owner')->label('کارشناس')->placeholder('—')
                    ->state(fn (Customer $r) => $r->leadContacts->pluck('ownerOperator.name')->filter()->first()),
                Tables\Columns\TextColumn::make('last_purchase_at')->label('آخرین خرید')->placeholder('—')
                    ->formatStateUsing(fn ($state) => Jalali::format($state)),
                Tables\Columns\TextColumn::make('reminder_at')->label('یادآوری')->placeholder('—')
                    ->formatStateUsing(fn ($state) => Jalali::format($state, 'Y/m/d H:i')),
                Tables\Columns\TextColumn::make('created_at')->label('تاریخ ثبت')->sortable()
                    ->formatStateUsing(fn ($state) => Jalali::format($state)),
            ])
            ->filters([
                ...static::ownerFilters(),
                Tables\Filters\Filter::make('has_reminder')->label('دارای یادآوری')->toggle()
                    ->query(fn (Builder $query) => $query->whereNotNull('reminder_at')),
            ])
            ->actions([
                Tables\Actions\Action::make('file')->label('پرونده مشتری')->icon('heroicon-m-identification')
                    ->url(fn (Customer $r) => static::fileUrl($r)),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListCustomers::route('/')];
    }
}
