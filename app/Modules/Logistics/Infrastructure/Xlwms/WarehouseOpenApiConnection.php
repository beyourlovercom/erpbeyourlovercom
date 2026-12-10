<?php

namespace App\Modules\Logistics\Infrastructure\Xlwms;

use Illuminate\Database\Eloquent\Model;

/** Server-only encrypted credential storage. Never serialize this model to Inertia. */
final class WarehouseOpenApiConnection extends Model
{
    protected $table = 'warehouse_openapi_connections';

    protected static function booted(): void
    {
        static::saving(function (self $row): void {
            if (\App\Modules\Shell\Application\ApiProtection::enforced()
                && (!$row->exists || $row->isDirty(['warehouse_id','provider','app_key_encrypted','app_secret_encrypted','oms_warehouse_code']))
                && !app(\App\Modules\Shell\Application\ApiProtection::class)->permitsWarehouseWrite($row->exists ? (int)$row->id : null)) {
                throw new \DomainException('API credential configuration is locked.');
            }
        });
        static::deleting(function (): void {
            if (\App\Modules\Shell\Application\ApiProtection::enforced()) {
                throw new \DomainException('API credential configuration is locked.');
            }
        });
    }

    protected $fillable = [
        'warehouse_id', 'provider', 'app_key_encrypted', 'app_secret_encrypted',
        'oms_warehouse_code', 'last_verified_at',
    ];

    protected $hidden = ['app_key_encrypted', 'app_secret_encrypted'];

    protected $casts = [
        'app_key_encrypted' => 'encrypted',
        'app_secret_encrypted' => 'encrypted',
        'last_verified_at' => 'datetime',
    ];
}
