<?php

namespace Paymenter\Extensions\Others\BloxentRules\Models;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How long a product, or a whole category, stays on and is kept without being paid. */
class Grace extends Model
{
    protected $table = 'ext_bloxent_rules_graces';

    protected $guarded = [];

    protected $casts = ['off' => 'integer', 'end' => 'integer'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
