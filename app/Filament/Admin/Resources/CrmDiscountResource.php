<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\CrmDiscountResource\Pages;
use App\Models\CrmDiscount;
use App\Models\User;
use App\Support\Jalali;
use App\Support\Roles;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Discount codes and their owner (L6): the codes come from the shared
 * rayan_discount table, but which agent owns a code (and earns its
 * commission) is set here. Once set here, the legacy sync keeps it.
 */
class CrmDiscountResource extends Resource
{
    protected static ?string $model = CrmDiscount::class;

    protected static ?string $modelLabel = 'کد تخفیف';

    protected static ?string $pluralModelLabel = 'کدهای تخفیف';

    protected static ?string $navigationIcon = 'heroicon-o-ticket';

    protected static ?int $navigationSort = 12;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('commission.manage');
    }

    public static function canCreate(): bool
    {
        return false; // codes are made where customers use them (the discount panel)
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('operatorid')
                ->label('کارشناس')
                ->placeholder('بدون کارشناس')
                ->options(fn () => User::query()->role(Roles::agents())->orderBy('name')->pluck('name', 'id'))
                ->searchable()
                ->helperText('پورسانت فروش با این کد به این کارشناس می‌رسد.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('code')->label('کد')->searchable(),
                Tables\Columns\TextColumn::make('owner.name')->label('کارشناس')->placeholder('بدون کارشناس'),
                Tables\Columns\IconColumn::make('owner_set_locally')->label('تعیین در CRM')->boolean(),
                Tables\Columns\IconColumn::make('is_active')->label('فعال')->boolean(),
                Tables\Columns\TextColumn::make('starts_at')->label('شروع')->formatStateUsing(fn ($state) => $state ? Jalali::format($state) : null),
                Tables\Columns\TextColumn::make('ends_at')->label('پایان')->formatStateUsing(fn ($state) => $state ? Jalali::format($state) : null),
            ])
            ->filters([
                Tables\Filters\Filter::make('no_owner')->label('بدون کارشناس')
                    ->query(fn (Builder $q) => $q->whereNull('operatorid')),
                Tables\Filters\TernaryFilter::make('is_active')->label('فعال'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->label('تعیین کارشناس')
                    ->mutateFormDataUsing(fn (array $data) => $data + ['owner_set_locally' => true]),
            ])
            ->defaultSort('legacy_id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageCrmDiscounts::route('/'),
        ];
    }
}
