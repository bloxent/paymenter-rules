<?php

namespace Paymenter\Extensions\Others\BloxentRules\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A signed message to another program. */
class Post extends Model
{
    protected $table = 'ext_bloxent_rules_posts';

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected $casts = ['url' => 'encrypted', 'secret' => 'encrypted', 'next_at' => 'datetime'];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(Rule::class);
    }
}
