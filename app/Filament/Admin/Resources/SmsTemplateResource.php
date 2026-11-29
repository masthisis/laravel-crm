<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\SmsTemplateResource\Pages;
use App\Models\CrmSmsMessage;
use App\Models\SmsTemplate;
use App\Services\Sms\SmsPlaceholders;
use App\Services\Sms\SmsService;
use Closure;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/** Admin-approved SMS templates (legacy «الگوهای پیامکی»); agents only pick one, never type text. */
class SmsTemplateResource extends Resource
{
    protected static ?string $model = SmsTemplate::class;

    protected static ?string $modelLabel = 'الگوی پیامکی';

    protected static ?string $pluralModelLabel = 'الگوهای پیامکی';

    protected static ?string $navigationGroup = 'مدیریت';

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-ellipsis';

    protected static ?int $navigationSort = 12;

    private static function allowed(): bool
    {
        return (bool) auth()->user()?->can('sms_templates.manage');
    }

    public static function canViewAny(): bool
    {
        return self::allowed();
    }

    public static function canCreate(): bool
    {
        return self::allowed();
    }

    public static function canEdit($record): bool
    {
        return self::allowed();
    }

    public static function canDelete($record): bool
    {
        return self::allowed() && ! $record->isUsed();
    }

    public static function canDeleteAny(): bool
    {
        return self::allowed();
    }

    /** Sample values for the live preview only. */
    private const SAMPLE = ['lead_name' => 'علی', 'agent_name' => 'کارشناس', 'agent_code' => '101', 'discount_code' => 'ARM20'];

    public static function form(Form $form): Form
    {
        $chips = collect(SmsPlaceholders::labels())->map(fn ($label, $key) => '<button type="button" class="an-btn-outline" style="margin-inline-end:.4rem" '
            .'x-on:click="const t=$el.closest(\'form\').querySelector(\'textarea\');const s=t.selectionStart??t.value.length;t.setRangeText(\'{'.$key.'}\',s,t.selectionEnd??s,\'end\');t.dispatchEvent(new Event(\'input\',{bubbles:true}));t.focus()">'
            .e($label).' <bdi dir="ltr">{'.$key.'}</bdi></button>')->implode('');

        return $form->schema([
            Forms\Components\TextInput::make('title')->label('عنوان')->required()->maxLength(150),
            Forms\Components\TextInput::make('provider_template_id')->label('شناسه الگو در سرویس پیامک')->required()->integer()->minValue(1)->extraInputAttributes(['dir' => 'ltr']),
            Forms\Components\Placeholder::make('chips')->label('متغیرها')->content(new HtmlString('<div>'.$chips.'</div>'))->columnSpanFull(),
            Forms\Components\Textarea::make('body_preview')->label('پیام')->required()->rows(4)->live(debounce: 400)->columnSpanFull()
                ->helperText('همان متن تأییدشده در سرویس پیامک؛ فقط برای پیش‌نمایش است.')
                ->rules([fn (Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($get) {
                    foreach (SmsPlaceholders::validateTemplate((string) $value, (array) $get('parameters')) as $error) {
                        $fail($error);
                    }
                }]),
            Forms\Components\Repeater::make('parameters')->label('پارامترها')->columnSpanFull()
                ->helperText('به ترتیب پارامترهای الگو در سرویس پیامک.')
                ->default([])->addActionLabel('افزودن')->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('name')->label('نام پارامتر')->required()->maxLength(60)->extraInputAttributes(['dir' => 'ltr']),
                    Forms\Components\Select::make('placeholder')->label('متغیر')->required()->options(SmsPlaceholders::labels()),
                ]),
            Forms\Components\Placeholder::make('preview')->label('پیش‌نمایش')->columnSpanFull()
                ->content(function (Get $get) {
                    $text = SmsPlaceholders::fill((string) $get('body_preview'), self::SAMPLE);

                    return new HtmlString('<div>'.e($text).'</div><div style="font-size:.8rem;opacity:.7;margin-top:.25rem">'
                        .'تعداد پیامک: '.CrmSmsMessage::partsFor($text).'</div>');
                }),
            Forms\Components\Toggle::make('is_active')->label('فعال')->default(true)->inline(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title')->label('عنوان')->searchable(),
                Tables\Columns\TextColumn::make('provider_template_id')->label('شناسه الگو در سرویس پیامک'),
                Tables\Columns\TextColumn::make('body_preview')->label('پیام')->limit(60),
                Tables\Columns\ToggleColumn::make('is_active')->label('فعال'),
            ])
            ->actions([
                Tables\Actions\Action::make('test')->label('ارسال آزمایشی')->color('gray')
                    ->modalSubmitActionLabel('ارسال')
                    ->form([Forms\Components\TextInput::make('mobile')->label('شماره موبایل')->required()->extraInputAttributes(['dir' => 'ltr'])])
                    ->action(function (SmsTemplate $record, array $data) {
                        $r = app(SmsService::class)->sendTest(auth()->user(), $record, (string) $data['mobile']);
                        Notification::make()->title($r['message'])->{$r['ok'] ? 'success' : 'danger'}()->send();
                    }),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make()->visible(fn (SmsTemplate $record) => ! $record->isUsed()),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('داده‌ای یافت نشد.');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSmsTemplates::route('/'),
            'create' => Pages\CreateSmsTemplate::route('/create'),
            'edit' => Pages\EditSmsTemplate::route('/{record}/edit'),
        ];
    }
}
