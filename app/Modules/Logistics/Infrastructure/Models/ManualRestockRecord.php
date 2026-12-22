<?php

namespace App\Modules\Logistics\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class ManualRestockRecord extends Model
{
    protected $fillable = [
        'department', 'ordered_on', 'sku', 'product_id', 'material_version_id', 'product_name', 'material_number', 'monthly_average',
        'order_quantity', 'remark', 'business_received_on', 'progress', 'revision',
        'created_by', 'updated_by',
    ];

    protected $casts = [
        'ordered_on' => 'date:Y-m-d',
        'business_received_on' => 'date:Y-m-d',
        'order_quantity' => 'integer',
        'revision' => 'integer',
        'product_id' => 'integer', 'material_version_id' => 'integer',
    ];
}
