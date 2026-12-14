<?php

namespace App\Modules\Logistics\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CountryCarrierRule extends Model
{
    protected $table = 'logistics_country_carrier_rules';
    protected $fillable = ['country_code', 'carrier_id', 'is_active'];
    protected $casts = ['is_active' => 'boolean'];
    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }
}
