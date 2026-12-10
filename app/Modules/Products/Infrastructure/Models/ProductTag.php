<?php

namespace App\Modules\Products\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class ProductTag extends Model
{
    protected $fillable = ['name', 'color', 'sequence', 'is_active'];

    protected $casts = ['sequence' => 'integer', 'is_active' => 'boolean'];

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_tag_relations');
    }
}
