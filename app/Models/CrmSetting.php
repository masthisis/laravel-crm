<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One technical setting set by the developer; see App\Support\CrmSettings. */
class CrmSetting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by'];

    protected function casts(): array
    {
        return [
            'value' => 'encrypted', // passwords and API keys live here
        ];
    }
}
