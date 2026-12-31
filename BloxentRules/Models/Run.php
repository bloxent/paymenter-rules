<?php

namespace Paymenter\Extensions\Others\BloxentRules\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One time a rule was needed. */
class Run extends Model
{
    protected $table = 'ext_bloxent_rules_runs';

    protected $guarded = [];

    protected $casts = ['due_at' => 'datetime', 'said' => 'array'];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(Rule::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
