<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\CrmLeadTypeResource\Pages;
use App\Models\CrmLeadType;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** «انواع لید»: the type a referral carries, its badge name and its fallback commission rate (09 §1). */
class CrmLeadTypeResource extends Resource
{
    protected static ?string $model = CrmLeadType::class;

    protected static ?string $modelLabel = 'نوع لید';

    protected static ?string $pluralModelLabel = 'انواع لید';

    protected static ?string $navigationIcon = 'heroicon-o-tag';

    protected static ?int $navigationSort = 13;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('commission.manage');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('slug')->label('کد')->required()->maxLength(64)->unique(ignoreRecord: true)
                ->disabledOn('edit')->extraInputAttributes(['dir' => 'ltr']),
            Forms\Components\TextInput::make('name')->label('نام')->required()->maxLength(255),
            Forms\Components\TextInput::make('commission_percent')->label('درصد پورسانت')->numeric()->minValue(0)->maxValue(100)->suffix('٪')
                ->helperText('وقتی منبع فروش درصد ندارد. خالی = درصد پیش‌فرض.'),
            Forms\Components\TextInput::make('sort')->label('ترتیب')->numeric()->default(0),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('نام')->searchable(),
                Tables\Columns\TextColumn::make('slug')->label('کد')->searchable(),
                Tables\Columns\TextColumn::make('commission_percent')->label('درصد پورسانت')->suffix('٪')->placeholder('پیش‌فرض'),
            ])
            ->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageCrmLeadTypes::route('/')];
    }
}
