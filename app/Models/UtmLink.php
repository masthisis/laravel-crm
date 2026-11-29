<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A UTM link built in the dashboard (legacy utm_link, origin 'dashboard').
 * Its leads are the `utm_link` source entries whose `link_id` facet is
 * this link's legacy id.
 */
class UtmLink extends Model
{
    protected $fillable = ['legacy_id', 'display_name', 'destination_url', 'generated_url', 'utm_source', 'utm_medium',
        'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'legacy_created_at'];

    protected function casts(): array
    {
        return [
            'legacy_created_at' => 'datetime',
        ];
    }

    /** @return Builder<LeadEntry> this link's lead entries */
    public function entries(): Builder
    {
        return LeadEntry::query()->whereHas('facets', fn (Builder $q) => $q->where('field', 'link_id')->where('value', (string) $this->legacy_id));
    }
}
