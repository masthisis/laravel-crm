<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\ReferralBatchResource\Pages;
use App\Models\ReferralBatch;
use App\Support\Jalali;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** Read-only log of bulk ارجاع runs. Label reuses «ارجاع‌ها» (fa.json); no legacy word for the log, needs confirmation. */
class ReferralBatchResource extends Resource
{
    protected static ?string $model = ReferralBatch::class;

    protected static ?string $modelLabel = 'ارجاع';

    protected static ?string $pluralModelLabel = 'ارجاع‌ها';

    protected static ?string $navigationIcon = 'heroicon-o-arrow-right-circle';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('leads.assign');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->recordUrl(null)
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('تاریخ')->formatStateUsing(fn ($state) => Jalali::format($state, 'Y/m/d H:i')),
                Tables\Columns\TextColumn::make('user.name')->label('ارجاع‌دهنده')->placeholder('—'),
                Tables\Columns\TextColumn::make('strategy')->label('نوع')
                    ->formatStateUsing(fn ($state) => $state === ReferralBatch::STRATEGY_SINGLE ? 'یک کارشناس' : 'نوبتی'),
                Tables\Columns\TextColumn::make('total')->label('تعداد'),
                Tables\Columns\TextColumn::make('per_agent')->label('کارشناس')
                    ->formatStateUsing(fn ($state) => collect((array) $state)->map(fn ($n, $k) => "{$k}: {$n}")->implode('، ')),
                Tables\Columns\TextColumn::make('source_note')->label('منبع')->placeholder('—'),
            ])
            ->actions([])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListReferralBatches::route('/')];
    }
}
