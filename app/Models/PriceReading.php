<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceReading extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'price' => 'float',
            'price_updated_at' => 'datetime',
            'fetched_at' => 'datetime',
        ];
    }
}
