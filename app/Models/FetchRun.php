<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FetchRun extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'stations_refreshed' => 'boolean',
        ];
    }

    public static function lastSuccess(): ?self
    {
        return static::where('status', 'success')->latest('id')->first();
    }

    public function readings(): HasMany
    {
        return $this->hasMany(PriceReading::class);
    }
}
