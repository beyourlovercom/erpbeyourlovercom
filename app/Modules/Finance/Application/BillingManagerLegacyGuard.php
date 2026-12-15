<?php
namespace App\Modules\Finance\Application;

use App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportBatch;

final class BillingManagerLegacyGuard
{
    public static function active():bool{return (bool)config('billing_manager.enabled',false);}
    public static function warehouse(string $code):void
    {
        if(self::active()&&in_array($code,config('billing_manager.codes'),true))throw new \RuntimeException('billing_manager_legacy_write_disabled');
    }
    public static function batch(int $id):void
    {
        if(!self::active())return;
        $batch=WarehouseBillImportBatch::query()->with('warehouse')->findOrFail($id);
        self::warehouse((string)$batch->warehouse?->code);
    }
    public static function domestic():void{self::warehouse('FACTORY');}
    public static function morePlus():void{self::warehouse('US-LA');}
}
