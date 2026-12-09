<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One of the shop's AI stylists: an invented face posts can come from. See App\Services\Agents\Personas. */
class Persona extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = ['last_used_at' => 'datetime', 'real' => 'boolean', 'consent_at' => 'datetime', 'photos' => 'array'];
}
