<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One post drafted by the agents, on its way to a person's approval. See App\Services\Agents. */
class ContentItem extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = [
        'facts'       => 'array',
        'hashtags'    => 'array',
        'variants'    => 'array',
        'issues'      => 'array',
        'image_ai'    => 'boolean',
        'cost'        => 'float',
        'reviewed_at' => 'datetime',
        'posted_at'   => 'datetime',
        'scheduled_for' => 'datetime',
        'reel_plan'   => 'array',
    ];
}
