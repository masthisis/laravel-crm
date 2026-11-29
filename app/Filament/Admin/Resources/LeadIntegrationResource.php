<?php

namespace App\Filament\Admin\Resources;

use App\Enums\IntegrationDriver;
use App\Filament\Admin\Clusters\PanelSettings;
use App\Filament\Admin\Resources\LeadIntegrationResource\Pages;
use App\Models\LeadIntegration;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

/**
 * Developer-facing registry of capture integrations. Every
 * integration carries a token that external systems use to push
 * leads into a specific source (webhook, embedded form, DB sync).
 */
class LeadIntegrationResource extends Resource
{
    protected static ?string $model = LeadIntegration::class;

    protected static ?string $modelLabel = 'یکپارچه‌سازی منبع';

    protected static ?string $pluralModelLabel = 'یکپارچه‌سازی‌های منبع';

    protected static ?string $cluster = PanelSettings::class;

    protected static ?string $navigationIcon = 'heroicon-o-command-line';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('system.settings'); // technical: developer only
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('lead_source_id')
                    ->relationship('source', 'name')
                    ->searchable()->preload()->required()
                    ->label('منبع مقصد'),
                Forms\Components\Select::make('driver')
                    ->options(collect(IntegrationDriver::cases())->reject(fn ($d) => $d === IntegrationDriver::DatabaseSync)->mapWithKeys(fn ($d) => [$d->value => $d->getLabel()])) // database_sync: no consumer, kept as an enum case for old rows
                    ->default(IntegrationDriver::Webhook->value)
                    ->required(),
                Forms\Components\Placeholder::make('token_security')
                    ->label('توکن')
                    ->content('به‌صورت خودکار ساخته می‌شود، به‌صورت هش SHA-256 ذخیره می‌شود و فقط یک‌بار — در اعلان پس از ذخیره — نمایش داده می‌شود. آن را در هدر X-Integration-Token ارسال کنید. برای تعویض توکن از «ساخت مجدد توکن» در جدول استفاده کنید.'),
                Forms\Components\Toggle::make('is_active')->default(true)->inline(),
                Forms\Components\Textarea::make('description')->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('source.name')->label('منبع')->searchable(),
                Tables\Columns\TextColumn::make('driver')->badge(),
                Tables\Columns\TextColumn::make('token')
                    ->label('توکن (هش)')
                    ->fontFamily('mono')->limit(18)
                    ->tooltip('فقط هش ذخیره می‌شود — برای دریافت توکن جدید آن را دوباره بسازید.'),
                Tables\Columns\IconColumn::make('is_active')->boolean(),
            ])
            ->actions([
                Tables\Actions\Action::make('embedCode')
                    ->label('کد فرم')
                    ->icon('heroicon-m-code-bracket')
                    ->visible(fn (LeadIntegration $record) => in_array($record->driver, [IntegrationDriver::FormEmbed, IntegrationDriver::Webhook], true))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('بستن')
                    ->infolist(fn (LeadIntegration $record) => self::codeEntries($record)),
                Tables\Actions\Action::make('regenerate')
                    ->label('ساخت مجدد توکن')
                    ->icon('heroicon-m-arrow-path')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('توکن قبلی بلافاصله از کار می‌افتد. توکن جدید فقط یک‌بار نمایش داده می‌شود.')
                    ->action(function (LeadIntegration $record) {
                        $plain = Str::random(48);
                        $record->update(['token' => hash('sha256', $plain)]);

                        Notification::make()
                            ->title('توکن یکپارچه‌سازی جدید — همین حالا کپی کنید')
                            ->body($plain)
                            ->persistent()
                            ->success()
                            ->send();
                    }),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    /** @return list<TextEntry> ready-to-copy endpoint snippets for the integration's driver */
    public static function codeEntries(LeadIntegration $record): array
    {
        if ($record->driver === IntegrationDriver::FormEmbed) {
            $url = route('leads.embed-form', $record);

            return [
                TextEntry::make('url')->label('نشانی فرم')->state($url)->copyable(),
                TextEntry::make('iframe')->label('کد تعبیه')->state('<iframe src="'.$url.'" width="100%" height="520" style="border:0"></iframe>')->copyable(),
            ];
        }

        return [
            TextEntry::make('endpoint')->label('نشانی')->state('POST '.url('/api/leads'))->copyable(),
            TextEntry::make('header')->label('هدر')->state('X-Integration-Token: <token>')->copyable(),
            TextEntry::make('body')->label('نمونه بدنه JSON')->state('{"name":"علی","phone":"09121234567","email":"ali@example.com","notes":"تماس عصر"}')->copyable(),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLeadIntegrations::route('/'),
            'create' => Pages\CreateLeadIntegration::route('/create'),
            'edit' => Pages\EditLeadIntegration::route('/{record}/edit'),
        ];
    }
}
