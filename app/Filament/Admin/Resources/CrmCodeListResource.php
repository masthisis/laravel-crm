<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Clusters\PanelSettings;
use App\Filament\Admin\Resources\CrmCodeListResource\Pages;
use App\Models\CrmCodeList;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * «فهرست‌های مرجع» (developer): names of legacy codes and the code sets that
 * carry a rule (statuses counted as a purchase, product groups…).
 */
class CrmCodeListResource extends Resource
{
    protected static ?string $model = CrmCodeList::class;

    protected static ?string $cluster = PanelSettings::class;

    protected static ?string $modelLabel = 'مقدار مرجع';

    protected static ?string $pluralModelLabel = 'فهرست‌های مرجع';

    protected static ?string $navigationIcon = 'heroicon-o-list-bullet';

    protected static ?string $slug = 'code-lists';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('system.settings');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('list')->label('فهرست')->required()->maxLength(64)->extraInputAttributes(['dir' => 'ltr'])
                ->datalist(fn () => CrmCodeList::query()->distinct()->orderBy('list')->pluck('list')->all()),
            Forms\Components\TextInput::make('code')->label('کد')->required()->maxLength(64)->extraInputAttributes(['dir' => 'ltr']),
            Forms\Components\TextInput::make('label')->label('نام')->maxLength(255),
            Forms\Components\TextInput::make('alias')->label('نام دیگر در داده قدیمی')->maxLength(255),
            Forms\Components\TextInput::make('sort')->label('ترتیب')->numeric()->default(0),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('list')
            ->defaultGroup('list')
            ->columns([
                Tables\Columns\TextColumn::make('code')->label('کد')->searchable(),
                Tables\Columns\TextColumn::make('label')->label('نام')->searchable(),
                Tables\Columns\TextColumn::make('alias')->label('نام دیگر')->placeholder('—'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('list')->label('فهرست')
                    ->options(fn () => CrmCodeList::query()->distinct()->orderBy('list')->pluck('list', 'list')),
            ])
            ->actions([Tables\Actions\EditAction::make(), Tables\Actions\DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageCrmCodeLists::route('/')];
    }
}
