<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\UserResource\Pages;
use App\Models\CommissionEarning;
use App\Models\CrmReferral;
use App\Models\LeadAssignment;
use App\Models\User;
use App\Services\Leads\ReferralService;
use App\Support\Jalali;
use App\Support\Roles;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Hash;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $modelLabel = 'کاربر';

    protected static ?string $pluralModelLabel = 'کاربران';

    protected static ?string $navigationGroup = 'مدیریت';

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('users.manage');
    }

    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')->required()->maxLength(255),
                Forms\Components\TextInput::make('email')->email()->unique(ignoreRecord: true)
                    ->requiredWithout('username')->nullable(),
                Forms\Components\TextInput::make('username')->label('نام کاربری')->maxLength(64)->unique(ignoreRecord: true)
                    ->nullable()->extraInputAttributes(['dir' => 'ltr'])
                    ->helperText('ورود با نام کاربری یا ایمیل. کاربران CRM قدیمی با همان نام کاربری و رمز قبلی وارد می‌شوند.'),
                Forms\Components\TextInput::make('password')
                    ->password()->revealable()
                    ->required(fn (string $operation) => $operation === 'create')
                    ->dehydrated(fn ($state) => filled($state))
                    ->dehydrateStateUsing(fn ($state) => Hash::make($state)),
                Forms\Components\Select::make('roles')
                    ->relationship('roles', 'name')
                    ->getOptionLabelFromRecordUsing(fn ($record) => Roles::label($record->name))
                    ->label('نقش‌ها')
                    ->multiple()->preload()->searchable()
                    ->helperText('مدیر فروش و مدیر CRM: پنل مدیریت؛ کارشناس فروش و کارشناس پشتیبانی: پنل کارشناس؛ توسعه‌دهنده: فقط ورود اولیه داده‌ها'),
                Forms\Components\TextInput::make('exten')
                    ->label('داخلی')
                    ->maxLength(16)
                    ->unique(ignoreRecord: true)
                    ->nullable()
                    ->helperText('داخلی تلفن کارشناس؛ ارجاع‌ها، تماس‌ها و کدهای تخفیف قدیمی با همین داخلی به او وصل می‌شوند.'),
                Forms\Components\Toggle::make('may_receive_referrals')
                    ->label('دریافت ارجاع')
                    ->default(true)
                    ->helperText('خاموش = در فهرست کارشناسان «ارجاع» نمی‌آید.'),
                Forms\Components\Toggle::make('is_active')
                    ->label('فعال')
                    ->default(true)
                    ->helperText('کاربران غیرفعال نمی‌توانند وارد شوند. برای تعیین تکلیف لیدهای بازشان، غیرفعال‌سازی را از جدول انجام دهید.'),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable(),
                Tables\Columns\TextColumn::make('email')->searchable()->placeholder('—'),
                Tables\Columns\TextColumn::make('username')->label('نام کاربری')->searchable()->placeholder('—'),
                Tables\Columns\TextColumn::make('exten')->label('داخلی')->searchable(),
                Tables\Columns\TextColumn::make('roles.name')->label('نقش‌ها')->badge()->formatStateUsing(fn ($state) => Roles::label($state)),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('فعال')
                    ->boolean(),
                Tables\Columns\TextColumn::make('created_at')->formatStateUsing(fn ($state) => $state ? Jalali::format($state, 'Y/m/d H:i') : null),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('deactivate')
                    ->label('غیرفعال‌سازی')
                    ->icon('heroicon-m-user-minus')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (User $record) => $record->is_active && $record->id !== auth()->id())
                    ->form(fn (User $record) => [
                        Forms\Components\Placeholder::make('open_referrals')
                            ->label('ارجاع روز')
                            ->content(fn () => CrmReferral::query()->where('reagent_code', $record->operatorCode() ?? '-')->where('status', CrmReferral::STATUS_OPEN)->count().' لید'),
                        Forms\Components\Select::make('to_operators')
                            ->label('ارجاع به کارشناس فروش')
                            ->options(fn () => User::query()->eligibleOperators()->whereKeyNot($record->id)->pluck('name', 'id'))
                            ->multiple()->searchable()
                            ->helperText('خالی = لیدها «ارجاع نشده» می‌شوند و در لیست لیدها برای ارجاع دوباره می‌مانند.'),
                    ])
                    ->action(function (User $record, array $data) {
                        $count = app(ReferralService::class)
                            ->handOver($record, array_map('intval', $data['to_operators'] ?? []), auth()->id());

                        $record->update(['is_active' => false]); // User::booted() also revokes the call-app tokens

                        Notification::make()
                            ->title("{$record->name} غیرفعال شد".($count > 0 ? " — {$count} لید" : ''))
                            ->success()->send();
                    }),
                Tables\Actions\Action::make('reactivate')
                    ->label('فعال‌سازی مجدد')
                    ->icon('heroicon-m-user-plus')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (User $record) => ! $record->is_active)
                    ->action(function (User $record) {
                        $record->update(['is_active' => true]);

                        Notification::make()->title("{$record->name} دوباره فعال شد.")->success()->send();
                    }),
                Tables\Actions\DeleteAction::make()
                    ->visible(fn (User $record) => self::isDeletable($record)),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    // Same guard as the row delete: users with assignment or commission history are kept (deactivate them).
                    Tables\Actions\DeleteBulkAction::make()
                        ->action(function (Collection $records) {
                            $deletable = $records->filter(fn (User $u) => $u->id !== auth()->id() && self::isDeletable($u));
                            $deletable->each->delete();
                            $kept = $records->count() - $deletable->count();
                            Notification::make()->title($deletable->count().' کاربر حذف شد'.($kept > 0 ? " — {$kept} کاربر سابقه ارجاع یا پورسانت دارد و حذف نشد (غیرفعال کنید)" : ''))
                                ->{$kept > 0 ? 'warning' : 'success'}()->send();
                        }),
                ]),
            ]);
    }

    /** A user with assignment or commission history is kept for the records; deactivate instead. */
    private static function isDeletable(User $user): bool
    {
        return LeadAssignment::query()->where('operator_id', $user->id)->doesntExist()
            && CommissionEarning::query()->where('agent_id', $user->id)->doesntExist();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
