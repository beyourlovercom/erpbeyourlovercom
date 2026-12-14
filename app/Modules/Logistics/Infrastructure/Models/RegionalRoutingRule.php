<?php

namespace App\Modules\Logistics\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class RegionalRoutingRule extends Model
{
    protected $table = 'logistics_regional_routing_rules';
    protected $fillable = ['country_code','province_state','postal_prefix','action','is_active'];
    protected $casts = ['is_active'=>'boolean'];
}
