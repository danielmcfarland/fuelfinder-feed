<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Station extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'node_id';

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'temporary_closure' => 'boolean',
            'permanent_closure' => 'boolean',
            'raw' => 'array',
            'last_seen_at' => 'datetime',
        ];
    }
}
