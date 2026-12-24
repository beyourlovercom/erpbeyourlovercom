<?php
namespace Tests\Feature\Products;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductExternalReference;
use App\Modules\Products\Infrastructure\Models\ProductReviewRecord;
use App\Modules\Products\Infrastructure\Models\ProductReviewPublication;
use App\Modules\Products\Application\ProductReviewPublicationPlanner;
use App\Modules\Products\Application\ProductReviewPublicationWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class ProductReviewPublicationTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void{parent::setUp();$this->withoutVite();config(['services.woocommerce.url'=>'https://shop.test','services.woocommerce.consumer_key'=>'ck_test','services.woocommerce.consumer_secret'=>'cs_test','services.woocommerce.connection_key'=>'shop.test']);Http::preventStrayRequests();}
    private function user(array $perms):User{$u=User::factory()->create(['is_active'=>true]);$role=Role::create(['key'=>'review-publish-'.uniqid(),'label'=>'Review']);foreach($perms as $p)$role->permissions()->firstOrCreate(['key'=>$p],['label'=>$p]);$u->roles()->attach($role);return $u;}
    private function product(string $sku,int $ref):Product{$p=Product::create(['sku'=>$sku,'name'=>$sku]);ProductExternalReference::create(['product_id'=>$p->id,'provider'=>'woocommerce','connection_key'=>'shop.test','reference'=>(string)$ref,'reference_type'=>'product']);return $p;}
    private function draft(Product $p,int $i,int $remote,bool $consent=true,string $state='verified_source'):ProductReviewRecord {
        return ProductReviewRecord::create(['product_id'=>$p->id,'connection_key'=>'shop.test','remote_product_id'=>$remote,'source_key'=>hash('sha256',$p->sku.$i),'source_reference'=>'fixture-'.$i,'source_type'=>'manual_source','reviewer_alias'=>'A***','original_content'=>'Original fixture '.$i,'rating'=>$i===1?1:5,'reviewed_at'=>'2026-01-01 10:00:00','original_hash'=>str_repeat('a',64),'observed_hash'=>str_repeat('a',64),'audit_status'=>$state,'audit_note'=>'Fixture source verified','republish_consent'=>$consent]);
    }
    public function test_two_products_independent_daily_plan_original_negative_first_and_idempotent():void {
        Http::fake();$u=$this->user(['marketing.view','marketing.operate','sync.operate']);$a=$this->product('FATIMA-FIXTURE',101);$b=$this->product('RUGOS-FIXTURE',102);
        for($i=1;$i<=10;$i++)$this->draft($a,$i,101);
        for($i=1;$i<=5;$i++)$this->draft($b,$i,102);
        $this->draft($a,11,101,false);$this->draft($a,12,101,true,'pending');
        $day=Carbon::parse('2026-12-24 12:00:00','Asia/Shanghai');
        $planner=app(ProductReviewPublicationPlanner::class);$aJobs=$planner->schedule($a->id,$u,$day);$bJobs=$planner->schedule($b->id,$u,$day);
        $this->assertCount(10,$aJobs);$this->assertCount(5,$bJobs);$this->assertDatabaseCount('product_review_publications',15);
        $this->assertSame(2,ProductReviewPublication::whereDate('publish_date','2026-12-25')->count());$this->assertSame(2,ProductReviewPublication::whereDate('publish_date','2026-12-29')->count());$this->assertSame(1,ProductReviewPublication::whereDate('publish_date','2026-12-30')->count());
        $this->assertSame(1,$aJobs[0]->review->rating);
        foreach(array_merge($aJobs,$bJobs) as $job){$h=$job->scheduled_at->setTimezone('Asia/Shanghai')->hour;$this->assertGreaterThanOrEqual(9,$h);$this->assertLessThan(18,$h);}
        $old=$aJobs[0]->scheduled_at->toISOString();$again=$planner->schedule($a->id,$u,$day);$this->assertSame($old,$again[0]->scheduled_at->toISOString());$this->assertDatabaseCount('product_review_publications',15);
        $this->actingAs($u)->get('/marketing/reviews')->assertOk();
        Http::assertNothingSent();
    }
    public function test_worker_disabled_then_exact_source_payload_and_no_duplicate():void {
        $u=$this->user(['marketing.operate','sync.operate']);$p=$this->product('WORKER-FIXTURE',201);$r=$this->draft($p,1,201);
        $today=Carbon::parse('2026-12-23 12:00:00','Asia/Shanghai');$job=app(ProductReviewPublicationPlanner::class)->schedule($p->id,$u,$today)[0];
        Http::fake(['https://shop.test/wp-json/wc/v3/byl-review-publication'=>fn($req)=>Http::response(array_merge(array_intersect_key($req->data(),array_flip(['operation_id','operation_kind','review_version','request_sha256','source_key','canonical_source_key','source_sha256','order_id'])),['id'=>555,'product_id'=>$req['product_id'],'source_key'=>$req['source_key'],'content_sha256'=>$req['content_sha256'],'status'=>'approved']))]);
        $worker=app(ProductReviewPublicationWorker::class);$this->assertSame(0,$worker->runDue($job->scheduled_at->copy()->addMinute()));Http::assertNothingSent();
        config(['services.woocommerce.review_publication_enabled'=>true]);
        $this->assertSame(1,$worker->runDue($job->scheduled_at->copy()->addMinute()));
        $this->assertSame('completed',$job->fresh()->status);$this->assertSame(555,(int)$r->fresh()->remote_review_id);
        Http::assertSent(fn($req)=>$req['original_content']===$r->original_content && $req['rating']===1 && $req['republish_consent']===true && str_starts_with($req['reviewed_at'],'2026-01-01'));
        $this->assertSame(0,$worker->runDue($job->scheduled_at->copy()->addMinutes(2)));Http::assertSentCount(1);
    }
    public function test_csv_import_is_pending_idempotent_and_atomic():void {
        $p=$this->product('CSV-FIXTURE',401);$u=$this->user(['marketing.view','marketing.operate']);Http::fake();
        $header="product_id,source_reference,reviewer_name,reviewer_email,original_content,rating,reviewed_at,republish_consent\n";
        $row=$p->id.',source-one,Alice,alice@example.test,"Original, negative fixture",1,2026-01-01,1'."\n";
        $file=fn($content)=>\Illuminate\Http\UploadedFile::fake()->createWithContent('reviews.csv',$content);
        $this->actingAs($u)->post('/marketing/reviews/import-drafts',['csv'=>$file($header.$row),'confirmed'=>true])->assertSessionHasNoErrors();
        $this->post('/marketing/reviews/import-drafts',['csv'=>$file($header.$row),'confirmed'=>true])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('product_review_records',1);
        $r=ProductReviewRecord::firstOrFail();$this->assertSame('Original, negative fixture',$r->original_content);$this->assertSame('pending',$r->audit_status);$this->assertTrue($r->republish_consent);$this->assertSame('alice@example.test',$r->reviewer_email_private);$this->assertArrayNotHasKey('reviewer_email_private',$r->toArray());
        $second=str_replace('source-one','source-two',$row);$bad=str_replace('source-one','source-three',str_replace(',1,2026-01-01',',9,2026-01-01',$row));
        $this->post('/marketing/reviews/import-drafts',['csv'=>$file($header.$second.$bad),'confirmed'=>true])->assertSessionHasErrors('csv');
        $this->assertDatabaseCount('product_review_records',1);Http::assertNothingSent();
    }
    public function test_product_panel_only_authorized():void{
        $p=$this->product('PANEL-FIXTURE',301);$r=$this->draft($p,1,301);Http::fake();
        $this->actingAs($this->user(['products.view']))->get('/products/'.$p->id.'/reviews')->assertForbidden();
        $this->actingAs($this->user(['products.view','marketing.operate']))->get('/products/'.$p->id.'/reviews')->assertOk()->assertJsonPath('data.0.id',$r->id)->assertJsonMissingPath('data.0.reviewer_email_private');
    }

    public function test_lost_publication_reply_recovers_exact_id_without_duplicate_write_or_pull_record():void {
        $u=$this->user(['marketing.operate','sync.operate']);$p=$this->product('LOST-FIXTURE',601);$r=$this->draft($p,1,601);
        $job=app(ProductReviewPublicationPlanner::class)->schedule($p->id,$u,Carbon::parse('2026-12-23 12:00:00','Asia/Shanghai'))[0];
        $published=null;$receiptReady=false;
        Http::fake(function($req)use(&$published,&$receiptReady,$r){
            if($req->method()==='POST'){
                $published=array_intersect_key($req->data(),array_flip(['operation_id','operation_kind','review_version','request_sha256','source_key','canonical_source_key','source_sha256','order_id','product_id','content_sha256']))+['id'=>777,'status'=>'approved','published_at'=>'2026-12-24T02:00:00Z'];
                return Http::response([],503);
            }
            if(str_contains($req->url(),'products/reviews'))return Http::response([['id'=>777,'product_id'=>601,'review'=>$r->original_content,'rating'=>1,'reviewer'=>'A','date_created_gmt'=>'2026-12-24T02:00:00','source_key'=>$r->source_key,'status'=>'approved']]);
            return $receiptReady?Http::response($published):Http::response([],404);
        });
        config(['services.woocommerce.review_publication_enabled'=>true]);
        $worker=app(ProductReviewPublicationWorker::class);
        $this->assertSame(0,$worker->runDue($job->scheduled_at->copy()->addMinute()));
        $op=\App\Modules\Products\Infrastructure\Models\ProductReviewOperation::firstOrFail();
        $this->assertSame('unknown',$op->status);$this->assertSame('unknown',$job->fresh()->status);$this->assertNull($r->fresh()->remote_review_id);
        $this->assertSame(0,$worker->runDue($job->scheduled_at->copy()->addMinutes(2)));
        Http::assertSentCount(1);
        $out=app(\App\Modules\Products\Application\ProductReviewCenterService::class)->pull($p->id,1,$u);
        $this->assertSame(0,$out['created']);$this->assertSame(1,$out['conflict']);$this->assertDatabaseCount('product_review_records',1);
        $op->forceFill(['updated_at'=>now()->subMinutes(6)])->save();$receiptReady=true;
        $this->assertSame(1,$worker->runDue($job->scheduled_at->copy()->addDay()));
        $this->assertSame('completed',$op->fresh()->status);$this->assertSame(777,(int)$r->fresh()->remote_review_id);
        $this->assertSame('2026-12-24T02:00:00+00:00',$r->fresh()->actual_published_at->utc()->toIso8601String());
        $this->assertSame(1,collect(Http::recorded())->filter(fn($pair)=>$pair[0]->method()==='POST')->count());
        Http::assertSentCount(4);$this->assertDatabaseCount('product_review_records',1);
    }
    public function test_interrupted_intent_queries_original_operation_even_after_day_changes():void{
        $u=$this->user(['marketing.operate','sync.operate']);$p=$this->product('CRASH-FIXTURE',602);$r=$this->draft($p,1,602);
        $job=app(ProductReviewPublicationPlanner::class)->schedule($p->id,$u,Carbon::parse('2026-12-23 12:00:00','Asia/Shanghai'))[0];
        $ops=app(\App\Modules\Products\Application\ProductReviewOperations::class);
        $center=app(\App\Modules\Products\Application\ProductReviewCenterService::class);
        $intent=$ops->begin($r->id,'publish',$u,fn($review)=>$center->publicationPayload($review,$u),$job->id);
        $op=$intent['operation'];$op->forceFill(['updated_at'=>now()->subMinutes(6)])->save();
        $receipt=array_intersect_key($intent['payload'],array_flip(['operation_id','operation_kind','review_version','request_sha256','source_key','canonical_source_key','source_sha256','order_id','product_id','content_sha256']))+['id'=>778,'status'=>'approved'];
        Http::fake(['https://shop.test/wp-json/wc/v3/byl-review-operations/*'=>Http::response($receipt)]);
        config(['services.woocommerce.review_publication_enabled'=>true]);
        $this->assertSame(1,app(ProductReviewPublicationWorker::class)->runDue($job->scheduled_at->copy()->addDay()));
        $this->assertSame(778,(int)$r->fresh()->remote_review_id);$this->assertNull($r->fresh()->actual_published_at);
        Http::assertSentCount(1);Http::assertSent(fn($req)=>$req->method()==='GET'&&str_ends_with($req->url(),$op->id));
    }
}
