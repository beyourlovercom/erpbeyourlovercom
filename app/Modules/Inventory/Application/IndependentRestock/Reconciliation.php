<?php

namespace App\Modules\Inventory\Application\IndependentRestock;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Reconciliation
{
    public function review(int $id,array $input,Authenticatable $actor): array
    {
        $order=DB::table('independent_restock_orders')->where('id',$id)->first();
        abort_unless($order,404);
        abort_unless($order->status==='arranged' && (int)($input['revision']??-1)===(int)$order->current_revision,409,'备货单已更新，请刷新。');
        $v1=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',1)->first();
        abort_unless($v1,409,'缺少 V1 版本。');
        $original=json_decode($v1->payload,true,512,JSON_THROW_ON_ERROR);
        // Preview validates actual carton data, without treating viewing as acknowledgement.
        $derived=app(ActualCartons::class)->derive(array_replace($input,['uncertainties_reviewed'=>true]),$original,true);
        $rows=self::differences($original,$derived);
        $token=hash_hmac('sha256',json_encode([$id,(int)$order->current_revision,(int)$actor->getAuthIdentifier(),hash('sha256',$v1->payload),$derived['cartons'],$derived['uncertain_fields'],(string)($input['transport_mode']??'')],JSON_THROW_ON_ERROR),(string)config('app.key'));
        return ['token'=>$token,'rows'=>$rows,'planned'=>array_sum(array_column($rows,'planned')),'actual'=>array_sum(array_column($rows,'actual')),'shortfall'=>array_sum(array_column($rows,'shortfall')),'excess'=>array_sum(array_column($rows,'excess')),'uncertain_fields'=>$derived['uncertain_fields']];
    }

    public function requireConfirmation(int $id,array $input,Authenticatable $actor): array
    {
        $review=$this->review($id,$input,$actor);
        if(($input['differences_confirmed']??false)!==true || !is_string($input['reconciliation_token']??null) || !hash_equals($review['token'],$input['reconciliation_token']))
            throw ValidationException::withMessages(['reconciliation_token'=>'请重新自动校对并确认当前 PI / PL 差异后再继续。']);
        unset($review['token']);
        return $review;
    }

    public static function differences(array $v1,array $v2): array
    {
        $a=array_column($v1['lines']??[],null,'product_id');
        $b=array_column($v2['lines']??[],null,'product_id');
        $rows=[];
        foreach(array_unique(array_merge(array_keys($a),array_keys($b))) as $id){
            $p=(int)($a[$id]['actual_qty']??0);$q=(int)($b[$id]['actual_qty']??0);
            if($p===0&&$q===0)continue;
            $rows[]=['product_id'=>(int)$id,'sku'=>$b[$id]['sku']??$a[$id]['sku']??(string)$id,'planned'=>$p,'actual'=>$q,'delta'=>$q-$p,'shortfall'=>max(0,$p-$q),'excess'=>max(0,$q-$p)];
        }
        return $rows;
    }
}
