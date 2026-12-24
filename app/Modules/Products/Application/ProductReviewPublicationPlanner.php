<?php
namespace App\Modules\Products\Application;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Products\Infrastructure\Models\ProductReviewRecord;
use App\Modules\Products\Infrastructure\Models\ProductReviewPublication;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
final class ProductReviewPublicationPlanner {
    public const TIMEZONE='Asia/Shanghai';
    public function schedule(int $productId, User $actor, ?Carbon $today=null): array {
        if (!($actor->can('marketing.operate')||$actor->can('products.operate'))) abort(403);
        $today=($today??Carbon::now(self::TIMEZONE))->copy()->setTimezone(self::TIMEZONE)->startOfDay();
        return DB::transaction(function() use($productId,$actor,$today) {
            // Serialise planning per product; database unique constraints enforce one review per remote product/day.
            \App\Modules\Products\Infrastructure\Models\Product::query()->lockForUpdate()->findOrFail($productId);
            $records=ProductReviewRecord::query()->where('product_id',$productId)->where('audit_status','verified_source')->where('deletion_status','active')->where('source_type','manual_source')->where('republish_consent',true)->whereNull('remote_review_id')->whereNotNull('reviewed_at')->whereBetween('rating',[1,5])->orderBy('reviewed_at')->orderBy('id')->lockForUpdate()->get();
            $planned=[];
            foreach($records as $r) {
                if(str_starts_with($r->source_reference,'legacy-csv:')||trim(strip_tags($r->original_content))===''||trim((string)$r->audit_note)===''||$r->original_hash!==$r->observed_hash)continue;
                $existing=ProductReviewPublication::query()->where('product_review_record_id',$r->id)->first();
                if($existing){$planned[]=$existing;continue;}
                $day=$today->copy()->addDay();
                while(ProductReviewPublication::query()->where(['connection_key'=>$r->connection_key,'remote_product_id'=>$r->remote_product_id,'publish_date'=>$day->toDateString()])->exists())$day->addDay();
                $slot=$day->copy()->setTime(9,0)->addMinutes(random_int(0,539))->utc();
                $job=ProductReviewPublication::create(['product_review_record_id'=>$r->id,'connection_key'=>$r->connection_key,'remote_product_id'=>$r->remote_product_id,'publish_date'=>$day->toDateString(),'scheduled_at'=>$slot,'scheduled_by'=>$actor->id,'status'=>'planned']);
                $planned[]=$job;
            }
            return $planned;
        });
    }
}
