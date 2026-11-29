<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\LeadSourceResource\Pages;
use App\Models\LeadSource;
use App\Support\Jalali;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class LeadSourceResource extends Resource
{
    protected static ?string $model = LeadSource::class;

    protected static ?string $modelLabel = 'منبع';

    protected static ?string $pluralModelLabel = 'منابع';

    protected static ?string $navigationGroup = 'منابع';

    protected static ?string $navigationIcon = 'heroicon-o-megaphone';

    protected static ?int $navigationSort = 1;

    /** Sources and their commission are the sales manager's; the CRM manager only picks existing ones. */
    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('sources.manage');
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->required()->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn (Forms\Set $set, ?string $state) => $set('slug', Str::slug($state ?? ''))),
                Forms\Components\TextInput::make('slug')
                    ->required()->unique(ignoreRecord: true)->maxLength(255),
                Forms\Components\TextInput::make('commission_percent')->label('درصد پورسانت')->numeric()->minValue(0)->maxValue(100)->suffix('٪')
                    ->helperText('درصد پورسانتی که کارشناس از فروش لید هر منبع می‌گیرد. خالی = پیش‌فرض ('.config('crm.commission.default_percent', 2).'٪)'),
                Forms\Components\ColorPicker::make('color')->default('#6366f1'),
                Forms\Components\Toggle::make('is_active')->default(true)->inline(),
                Forms\Components\Textarea::make('description')->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('entries_count')->counts('entries')->label('لیدها'),
                Tables\Columns\TextColumn::make('commission_percent')->label('درصد پورسانت')->suffix('٪')->placeholder('پیش‌فرض'),
                Tables\Columns\IconColumn::make('is_active')->boolean(),
                Tables\Columns\TextColumn::make('created_at')->formatStateUsing(fn ($state) => $state ? Jalali::format($state, 'Y/m/d H:i') : null)->toggleable(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                // A source with leads is deactivated, never deleted.
                Tables\Actions\DeleteAction::make()->visible(fn (LeadSource $record) => $record->entries()->doesntExist()),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLeadSources::route('/'),
            'create' => Pages\CreateLeadSource::route('/create'),
            'edit' => Pages\EditLeadSource::route('/{record}/edit'),
        ];
    }
}
