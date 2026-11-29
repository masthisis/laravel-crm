<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\UtmLinkResource\Pages;
use App\Models\UtmLink;
use App\Support\Jalali;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * «لینک‌های UTM»: the links admins built in the UTM dashboard, each with
 * its visits and leads. A row opens that link's leads in the lead list,
 * where they are filtered and referred like any other lead.
 */
class UtmLinkResource extends Resource
{
    protected static ?string $model = UtmLink::class;

    protected static ?string $modelLabel = 'لینک UTM';

    protected static ?string $pluralModelLabel = 'لینک‌های UTM';

    protected static ?string $navigationIcon = 'heroicon-o-link';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('leads.view_all');
    }

    public static function canCreate(): bool
    {
        return false; // links are built in the UTM dashboard
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->select('utm_links.*')
            ->selectSub(self::leadsOf()->selectRaw('COUNT(*)'), 'leads_count')
            ->selectSub(self::openLeadsOf()->selectRaw('COUNT(*)'), 'open_count')
            ->selectSub(self::leadsOf()->whereNotNull('c.owner_operator_id')->selectRaw('COUNT(*)'), 'assigned_count')
            ->selectSub(self::leadsOf()->where('c.paid_orders_count', '>', 0)->selectRaw('COUNT(*)'), 'bought_count');
    }

    /** Lead entries of the outer utm_links row (via the link_id facet), with their contact. */
    private static function leadsOf(): QueryBuilder
    {
        return DB::table('lead_entry_facets as f')
            ->join('lead_entries as e', 'e.id', '=', 'f.entry_id')
            ->join('lead_contacts as c', 'c.id', '=', 'e.contact_id')
            ->where('f.field', 'link_id')
            ->whereRaw('f.value = CAST(utm_links.legacy_id AS VARCHAR(20))');
    }

    /** Same rule as the lead list's «ارجاع نشده»: no owner, or the entry came after the owner was set. */
    private static function openLeadsOf(): QueryBuilder
    {
        return self::leadsOf()->where(fn (QueryBuilder $q) => $q->whereNull('c.owner_operator_id')->orWhereColumn('c.owner_assigned_at', '<', 'e.captured_at'));
    }

    public static function table(Table $table): Table
    {
        $distinct = fn (string $column) => fn () => UtmLink::query()->whereNotNull($column)->distinct()->orderBy($column)->pluck($column, $column);

        return $table
            ->defaultSort('legacy_created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('display_name')->label('نام لینک')->placeholder('—')
                    ->description(fn (UtmLink $r) => $r->destination_url)
                    ->searchable(['display_name', 'destination_url', 'generated_url']),
                Tables\Columns\TextColumn::make('utm_source')->label('source / medium / campaign')
                    ->formatStateUsing(fn (UtmLink $r) => implode(' / ', array_map(fn ($v) => $v ?: '—', [$r->utm_source, $r->utm_medium, $r->utm_campaign]))),
                Tables\Columns\TextColumn::make('legacy_created_at')->label('تاریخ ساخت')->sortable()
                    ->formatStateUsing(fn ($state) => Jalali::format($state)),
                Tables\Columns\TextColumn::make('visits')->label('بازدید')
                    ->state(fn (UtmLink $r, Pages\ListUtmLinks $livewire) => $livewire->visitCount((int) $r->legacy_id))->placeholder('—'),
                Tables\Columns\TextColumn::make('leads_count')->label('لید')->sortable(),
                Tables\Columns\TextColumn::make('open_count')->label('ارجاع نشده')->sortable(),
                Tables\Columns\TextColumn::make('assigned_count')->label('ارجاع شده'),
                Tables\Columns\TextColumn::make('bought_count')->label('خرید کرده'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('utm_source')->label('utm_source')->options($distinct('utm_source'))->searchable(),
                Tables\Filters\SelectFilter::make('utm_campaign')->label('utm_campaign')->options($distinct('utm_campaign'))->searchable(),
                Tables\Filters\Filter::make('created')->label('تاریخ ساخت')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('از تاریخ'),
                        Forms\Components\DatePicker::make('until')->label('تا تاریخ'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->where('legacy_created_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->where('legacy_created_at', '<', Carbon::parse($d)->addDay()))),
                Tables\Filters\Filter::make('has_open')->label('لید ارجاع نشده دارد')->toggle()->default()
                    ->query(fn (Builder $query) => $query->whereExists(self::openLeadsOf()->selectRaw('1'))),
            ])
            ->recordUrl(fn (UtmLink $r) => LeadResource::getUrl('index', ['tableFilters' => [
                'utm_link' => ['values' => [(string) $r->legacy_id]],
            ]]));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUtmLinks::route('/'),
        ];
    }
}
