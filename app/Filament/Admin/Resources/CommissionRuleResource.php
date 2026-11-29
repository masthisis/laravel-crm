<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\CommissionRuleResource\Pages;
use App\Models\CommissionRule;
use App\Models\LeadSource;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** Commission rate by (original, reengaged, sold) source combination; empty source = «هر منبع». */
class CommissionRuleResource extends Resource
{
    protected static ?string $model = CommissionRule::class;

    protected static ?string $modelLabel = 'قانون پورسانت';

    protected static ?string $pluralModelLabel = 'قوانین پورسانت';

    protected static ?string $navigationIcon = 'heroicon-o-calculator';

    protected static ?int $navigationSort = 11;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('commission.manage');
    }

    /** @return array<int, Forms\Components\Select> */
    public static function sourceSelects(): array
    {
        $select = fn (string $name, string $label) => Forms\Components\Select::make($name)
            ->label($label)->placeholder('هر منبع')
            ->options(fn () => LeadSource::query()->orderBy('name')->pluck('name', 'id'))
            ->searchable();

        return [
            $select('original_source_id', 'منبع اصلی'),
            $select('reengaged_source_id', 'منبع تعامل مجدد'),
            $select('sold_source_id', 'منبع فروش'),
        ];
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->label('نام')->required()->maxLength(255),
            Forms\Components\TextInput::make('rate')->label('درصد پورسانت')->required()->numeric()->minValue(0)->maxValue(100)->suffix('٪'),
            ...static::sourceSelects(),
            Forms\Components\TextInput::make('priority')->label('اولویت')->numeric()->default(0)->required()
                ->helperText('در برابری دقت، اولویت بالاتر برنده است.'),
            Forms\Components\Toggle::make('is_active')->label('فعال')->default(true)->inline(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('نام')->searchable(),
                Tables\Columns\TextColumn::make('originalSource.name')->label('منبع اصلی')->placeholder('هر منبع'),
                Tables\Columns\TextColumn::make('reengagedSource.name')->label('منبع تعامل مجدد')->placeholder('هر منبع'),
                Tables\Columns\TextColumn::make('soldSource.name')->label('منبع فروش')->placeholder('هر منبع'),
                Tables\Columns\TextColumn::make('rate')->label('درصد پورسانت')->suffix('٪'),
                Tables\Columns\TextColumn::make('priority')->label('اولویت')->sortable(),
                Tables\Columns\ToggleColumn::make('is_active')->label('فعال'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->defaultSort('priority', 'desc')
            ->emptyStateHeading('داده‌ای یافت نشد.');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCommissionRules::route('/'),
            'create' => Pages\CreateCommissionRule::route('/create'),
            'edit' => Pages\EditCommissionRule::route('/{record}/edit'),
        ];
    }
}
