<?php

namespace App\Filament\Admin\Resources\UtmLinkResource\Pages;

use App\Filament\Admin\Resources\UtmLinkResource;
use App\Services\Legacy\LegacyDisabled;
use App\Services\Legacy\LegacyQueryTimeout;
use App\Services\Legacy\LegacyUtmReader;
use Filament\Resources\Pages\ListRecords;

class ListUtmLinks extends ListRecords
{
    protected static string $resource = UtmLinkResource::class;

    /** @var array<int, int>|null visits per legacy link id, read live for the current page */
    private ?array $visits = null;

    public function visitCount(int $legacyId): ?int
    {
        if ($this->visits === null) {
            try {
                $this->visits = app(LegacyUtmReader::class)->visitCounts($this->getTableRecords()->pluck('legacy_id')->map(fn ($id) => (int) $id)->all());
            } catch (LegacyDisabled|LegacyQueryTimeout) {
                $this->visits = [];
            }
        }

        return $this->visits[$legacyId] ?? null;
    }
}
