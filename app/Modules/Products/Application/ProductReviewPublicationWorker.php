<?php
namespace App\Modules\Products\Application;
use App\Modules\Products\Application\Contracts\WooCommerceReviewReader;
use App\Modules\Products\Infrastructure\Models\ProductReviewRecord;
use App\Modules\Products\Infrastructure\Models\ProductReviewPublication;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
final class ProductReviewPublicationWorker {
    public function __construct(private readonly WooCommerceReviewReader $gateway,private readonly ProductReviewCenterService $center){}
    public function runDue(?\Carbon\CarbonInterface $now=null): int {
        if (!config('services.woocommerce.review_publication_enabled',false))return 0;
        $now=Carbon::instance($now??Carbon::now('UTC'))->copy()->utc();
        $today=$now->copy()->setTimezone(ProductReviewPublicationPlanner::TIMEZONE)->toDateString();
        $ids=ProductReviewPublication::query()->where('status','planned')->where('scheduled_at','<=',$now)->orderBy('scheduled_at')->limit(100)->pluck('id');
        $completed=0;
        foreach($ids as $id){
            $job=DB::transaction(function() use($id,$today) {
                $j=ProductReviewPublication::query()->lockForUpdate()->findOrFail($id);
                if($j->status!=='planned')return null;
                if((string)$j->publish_date!==$today){$j->update(['status'=>'missed','error_code'=>'NO_BACKFILL_SAME_DAY']);return null;}
                $j->update(['status'=>'processing']);return $j;
            });
            if(!$job)continue;
            // A stale decision, permission change or lost mapping stops this specific job only.
            $review=ProductReviewRecord::findOrFail($job->product_review_record_id);
            $actor=User::find($job->scheduled_by);
            try {
                if(!$actor||!$actor->is_active||!($actor->can('marketing.operate')||$actor->can('products.operate'))||!$actor->can('sync.operate'))throw new \RuntimeException('Publication authorization expired');
                $payload=$this->center->publicationPayload($review,$actor);
                $response=$this->gateway->publishSourceReview($payload);
                DB::transaction(function() use($job,$review,$response,$now) {
                    $r=ProductReviewRecord::query()->lockForUpdate()->findOrFail($review->id);
                    if($r->remote_review_id && (int)$r->remote_review_id!==(int)$response['id'])throw new \RuntimeException('Remote review conflict');
                    $r->update(['remote_review_id'=>(int)$response['id'],'remote_status'=>'approved','actual_published_at'=>isset($response['published_at'])?Carbon::parse($response['published_at'],'UTC')->utc():null,'evidence_synced_at'=>$now]);
                    $job->update(['status'=>'completed','remote_review_id'=>(int)$response['id'],'completed_at'=>$now]);
                });$completed++;
            }catch(\Throwable){$job->update(['status'=>'unknown','error_code'=>'RECONCILE_BEFORE_RETRY']);}
        }
        return $completed;
    }
}
