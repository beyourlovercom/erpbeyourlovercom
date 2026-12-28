<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CODES=['US-NY','US-LA','US-SM','DE','CA'];
    private const REASON='provider_managed_inventory_v2';

    public function up(): void
    {
        DB::transaction(function(){
            $warehouses=DB::table('warehouses')->whereIn('code',self::CODES)->orderBy('id')->lockForUpdate()->pluck('id');
            $holds=DB::table('inventory_reservations')->whereIn('warehouse_id',$warehouses)->where('status','reserved')->orderBy('id')->lockForUpdate()->get(['id']);
            // Keep every original reservation and item, and retain exact quantity audit.
            DB::table('inventory_reservations')->whereIn('id',$holds->pluck('id'))->where('status','reserved')->update([
                'status'=>'released','released_at'=>now(),'release_reason'=>self::REASON,'updated_at'=>now()
            ]);
            foreach(DB::table('warehouse_inventory')->whereIn('warehouse_id',$warehouses)->where('quantity_reserved','>',0)->orderBy('id')->lockForUpdate()->get() as $row){
                DB::table('inventory_adjustments')->insert([
                    'warehouse_id'=>$row->warehouse_id,'product_id'=>$row->product_id,'warehouse_inventory_id'=>$row->id,
                    'quantity_before'=>$row->quantity_on_hand,'quantity_after'=>$row->quantity_on_hand,
                    'reserved_before'=>$row->quantity_reserved,'reserved_after'=>0,'actor_user_id'=>null,
                    'reason'=>self::REASON,'created_at'=>now(),'updated_at'=>now(),
                ]);
                // Do not update physical QOH, provider availability or provider clock.
                DB::table('warehouse_inventory')->where('id',$row->id)->update(['quantity_reserved'=>0]);
            }
        });
    }

    public function down(): void
    {
        if(DB::table('inventory_reservations')->where('release_reason',self::REASON)->exists()
            || DB::table('inventory_adjustments')->where('reason',self::REASON)->exists()){
            throw new RuntimeException('Cannot reactivate historical provider-managed holds; restore verified pre-cutover backup only before new dispatch.');
        }
    }
};
