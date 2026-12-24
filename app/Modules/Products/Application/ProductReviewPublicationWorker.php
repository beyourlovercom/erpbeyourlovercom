<?php
namespace App\Modules\Products\Application;
use App\Modules\Products\Infrastructure\Models\ProductReviewPublication;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Carbon;
final class ProductReviewPublicationWorker {
    public function __construct(private readonly ProductReviewOperations $operations,private readonly ProductReviewCenterService $center){}
    public function runDue(?\Carbon\CarbonInterface $now=null): int {
        if (!config('services.woocommerce.review_publication_enabled',false))return 0;
        $now=Carbon::instance($now??Carbon::now('UTC'))->copy()->utc();
        $today=$now->copy()->setTimezone(ProductReviewPublicationPlanner::TIMEZONE)->toDateString();
        $completed=$this->operations->reconcilePending(50,'publish');
        $jobs=ProductReviewPublication::query()->where('status','planned')->where('scheduled_at','<=',$now)->orderBy('scheduled_at')->limit(100)->get();
        foreach($jobs as $job){
            if((string)$job->publish_date!==$today){
                ProductReviewPublication::query()->whereKey($job->id)->where('status','planned')->update(['status'=>'missed','error_code'=>'NO_BACKFILL_SAME_DAY']);continue;
            }
            $actor=User::find($job->scheduled_by);
            try {
                if(!$actor||!$actor->is_active)throw new \RuntimeException('Publication authorization expired');
                $intent=$this->operations->begin((int)$job->product_review_record_id,'publish',$actor,fn($review)=>$this->center->publicationPayload($review,$actor),(int)$job->id);
                if($intent&&$this->operations->perform($intent))$completed++;
            }catch(\Throwable){
                // No intent was sent if the row is still planned; preserve any in-flight state.
                ProductReviewPublication::query()->whereKey($job->id)->where('status','planned')->update(['status'=>'blocked','error_code'=>'PUBLICATION_VALIDATION_FAILED']);
            }
        }
        return $completed;
    }
}
