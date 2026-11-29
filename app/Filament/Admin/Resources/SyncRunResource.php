<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Clusters\PanelSettings;
use App\Filament\Admin\Resources\SyncRunResource\Pages;
use App\Models\SyncRun;
use App\Support\Jalali;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class SyncRunResource extends Resource
{
    protected static ?string $model = SyncRun::class;

    protected static ?string $modelLabel = 'اجرای همگام‌سازی';

    protected static ?string $pluralModelLabel = 'اجراهای همگام‌سازی';

    protected static ?string $cluster = PanelSettings::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-path';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('system.settings'); // technical: developer only
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('connection_name')->label('اتصال')->badge(),
                Tables\Columns\TextColumn::make('trigger')->badge()
                    ->color(fn (SyncRun $record) => $record->trigger === 'schedule' ? 'gray' : 'info'),
                Tables\Columns\TextColumn::make('dry_run')
                    ->label('حالت')
                    ->badge()
                    ->formatStateUsing(fn (SyncRun $record) => $record->dry_run ? 'آزمایشی' : 'واقعی'),
                Tables\Columns\TextColumn::make('seen')->sortable(),
                Tables\Columns\TextColumn::make('imported')->color('success')->sortable(),
                Tables\Columns\TextColumn::make('skipped')->color('warning'),
                Tables\Columns\TextColumn::make('failed')->color(fn (SyncRun $record) => $record->failed > 0 ? 'danger' : 'gray'),
                Tables\Columns\TextColumn::make('last_ref')->label('نشانگر')->toggleable(),
                Tables\Columns\TextColumn::make('finished_at')->formatStateUsing(fn ($state) => $state ? Jalali::format($state, 'Y/m/d H:i') : null)->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('connection_name')->label('اتصال'),
            ])
            ->recordUrl(null)
            ->poll('30s')
            ->actions([
                Tables\Actions\Action::make('errors')
                    ->label('خطاها')
                    ->icon('heroicon-m-list-bullet')
                    ->color('gray')
                    ->visible(fn (SyncRun $record) => $record->getAttribute('errors') !== null)
                    ->modalHeading('خطاهای ردیف')
                    ->modalContent(fn (SyncRun $record) => view('filament.admin.sync-run-errors', [
                        'errors' => (array) $record->getAttribute('errors'),
                    ])),
            ])
            ->bulkActions([])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSyncRuns::route('/'),
        ];
    }
}
