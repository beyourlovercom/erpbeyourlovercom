<?php
namespace Tests\Feature\Products;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductExternalReference;
use App\Modules\Products\Infrastructure\Models\ProductReviewRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class ProductReviewCenterTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {parent::setUp();$this->withoutVite();config(['services.woocommerce.url'=>'https://shop.test','services.woocommerce.consumer_key'=>'ck_test','services.woocommerce.consumer_secret'=>'cs_test','services.woocommerce.connection_key'=>'shop.test']);Http::preventStrayRequests();}
    private function user(array $permissions):User {$user=User::factory()->create(['is_active'=>true]);$role=Role::create(['key'=>'review-'.uniqid(),'label'=>'Review']);foreach($permissions as $p)$role->permissions()->firstOrCreate(['key'=>$p],['label'=>$p]);$user->roles()->attach($role);return $user;}
    private function product():Product {$p=Product::create(['sku'=>'REVIEW-1','name'=>'Fixture product']);ProductExternalReference::create(['product_id'=>$p->id,'provider'=>'woocommerce','connection_key'=>'shop.test','reference'=>'701','reference_type'=>'product']);return $p;}
    private function row(array $overrides=[]):array {return array_merge(['id'=>100,'product_id'=>701,'review'=>'<p>Actual fixture text</p>','rating'=>2,'reviewer'=>'John Example','reviewer_email'=>'test@example.test','date_created_gmt'=>'2026-12-20T08:00:00','status'=>'approved','verified'=>true],$overrides);}
    public function test_pull_idempotent_and_conflict_preserves_original():void {
        $p=$this->product();$u=$this->user(['products.operate','sync.operate']);
        Http::fake(['https://shop.test/wp-json/wc/v3/products/reviews*'=>Http::sequence()->push([$this->row(),$this->row(['id'=>101,'product_id'=>702])])->push([$this->row()])->push([$this->row(['review'=>'Different text'])])]);
        $this->actingAs($u)->post('/products/review-center/pull',['product_id'=>$p->id,'page'=>1])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/products/review-center/pull',['product_id'=>$p->id,'page'=>1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('product_review_records',1);
        $r=ProductReviewRecord::firstOrFail();$this->assertSame('J***',$r->reviewer_alias);$this->assertSame('pending',$r->audit_status);$this->assertNull($r->verified_order_id);$this->assertNotSame('test@example.test',$r->reviewer_email_digest);$this->assertArrayNotHasKey('reviewer_email_digest',$r->toArray());
        $this->post('/products/review-center/pull',['product_id'=>$p->id,'page'=>1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('conflict',$r->fresh()->audit_status);$this->assertSame('<p>Actual fixture text</p>',$r->fresh()->original_content);
        Http::assertSentCount(3);Http::assertSent(fn($request)=>$request->method()==='GET'&&$request['product']===701&&$request['orderby']==='id');
    }
    public function test_drafts_and_reviews_never_publish_or_rewrite():void {
        $p=$this->product();$u=$this->user(['products.operate']);Http::fake();
        $data=['product_id'=>$p->id,'source_reference'=>'verified-source-document:1','reviewer_name'=>'Alice','reviewer_email'=>'alice@example.test','rating'=>1,'original_content'=>'Fixture original negative feedback','reviewed_at'=>'2026-01-01 10:00:00'];
        $this->actingAs($u)->post('/products/review-center/draft',$data)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/products/review-center/draft',$data)->assertRedirect()->assertSessionHasNoErrors();
        $r=ProductReviewRecord::firstOrFail();
        $this->post('/products/review-center/draft',array_merge($data,['original_content'=>'Rewritten']))->assertSessionHasErrors('source_reference');
        $this->post('/products/review-center/'.$r->id.'/review',['decision'=>'verified_source','note'=>'Original source documentation reviewed'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('product_review_records',1);$this->assertSame('Fixture original negative feedback',$r->fresh()->original_content);$this->assertSame('verified_source',$r->fresh()->audit_status);$this->assertNull($r->fresh()->remote_review_id);$this->assertNull($r->fresh()->verified_order_id);
        $this->get('/products/review-center')->assertOk();Http::assertNothingSent();
    }
    public function test_existing_evidence_sync_gated_and_exact_payload():void {
        $p=$this->product();$u=$this->user(['products.operate','sync.operate']);
        Http::fake(['https://shop.test/wp-json/wc/v3/products/reviews*'=>Http::response([$this->row()]),'https://shop.test/wp-json/wc/v3/byl-review-evidence/100'=>fn($request)=>Http::response(array_merge(array_intersect_key($request->data(),array_flip(['operation_id','operation_kind','review_version','request_sha256','source_key','canonical_source_key'])),['id'=>100,'evidence_verified'=>true,'product_id'=>$request['product_id'],'source_sha256'=>$request['source_sha256'],'content_sha256'=>$request['content_sha256'],'order_id'=>$request['order_id']]))]);
        $this->actingAs($u)->post('/products/review-center/pull',['product_id'=>$p->id,'page'=>1])->assertSessionHasNoErrors();
        $r=ProductReviewRecord::firstOrFail();
        $this->post('/products/review-center/'.$r->id.'/sync-evidence',['confirmed'=>true])->assertSessionHasErrors('sync');
        Http::assertSentCount(1);
        $this->post('/products/review-center/'.$r->id.'/review',['decision'=>'verified_source','note'=>'Original source documentation verified'])->assertSessionHasNoErrors();
        config(['services.woocommerce.review_evidence_write'=>true]);
        $this->post('/products/review-center/'.$r->id.'/sync-evidence',['confirmed'=>true])->assertSessionHasNoErrors();
        Http::assertSentCount(2);
        Http::assertSent(fn($request)=>$request->method()==='PUT'&&$request['product_id']===701&&$request['content_sha256']===hash('sha256',$r->original_content)&&$request['order_id']===0&&!isset($request['review'])&&!isset($request['status']));
        $this->assertNotNull($r->fresh()->evidence_synced_at);
        $this->assertSame('approved',$r->fresh()->remote_status);
        $this->post('/products/review-center/'.$r->id.'/sync-evidence',['confirmed'=>true])->assertSessionHasNoErrors();
        Http::assertSentCount(2);$this->assertDatabaseCount('product_review_operations',1);

    }
    public function test_permission_and_missing_mapping():void {
        $p=Product::create(['sku'=>'NO-MAP','name'=>'No mapping']);Http::fake();
        $this->actingAs($this->user(['products.view']))->get('/products/review-center')->assertForbidden();
        $this->post('/products/review-center/draft',[])->assertForbidden();
        $this->actingAs($this->user(['products.operate']))->post('/products/review-center/pull',['product_id'=>$p->id,'page'=>1])->assertForbidden();
        $this->actingAs($this->user(['products.operate','sync.operate']))->post('/products/review-center/pull',['product_id'=>$p->id,'page'=>1])->assertSessionHasErrors('product_id');
        Http::assertNothingSent();
    }
}
