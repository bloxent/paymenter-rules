<?php

namespace Paymenter\Extensions\Others\BloxentRules\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Paymenter\Extensions\Others\BloxentRules\Facts;

/** When this, and if that, then those. */
class Rule extends Model
{
    protected $table = 'ext_bloxent_rules_rules';

    protected $guarded = [];

    protected $casts = ['all' => 'boolean', 'ifs' => 'array', 'thens' => 'encrypted:array', 'is_active' => 'boolean', 'since' => 'datetime'];

    protected static function booted(): void
    {
        // What was there before a rule was turned on is not touched by it.
        static::saving(function (self $one): void {
            in_array($one->event, Facts::AGAIN, true) || $one->every = 0;
            if ($one->is_active && (! $one->since || $one->isDirty(['is_active', 'event', 'days']))) {
                $one->since = now();
            }
        });
    }

    public function runs(): HasMany
    {
        return $this->hasMany(Run::class);
    }
}
