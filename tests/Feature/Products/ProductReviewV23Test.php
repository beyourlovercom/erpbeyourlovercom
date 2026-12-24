<?php
namespace Tests\Feature\Products;
use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductExternalReference;
use App\Modules\Products\Infrastructure\Models\ProductProviderSnapshot;
use App\Modules\Products\Infrastructure\Models\ProductReviewRecord;
use App\Modules\Products\Application\ProductReviewImportTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
final class ProductReviewV23Test extends TestCase {
 use RefreshDatabase;
 protected function setUp():void{parent::setUp();$this->withoutVite();config(['services.woocommerce.url'=>'https://shop.test','services.woocommerce.consumer_key'=>'ck_test','services.woocommerce.consumer_secret'=>'cs_test','services.woocommerce.connection_key'=>'shop.test']);Http::preventStrayRequests();}
 private function user():User{$u=User::factory()->create(['is_active'=>true]);$role=Role::create(['key'=>'review-v23-'.uniqid(),'label'=>'Review']);foreach(['marketing.view','marketing.operate','sync.operate'] as $p)$role->permissions()->firstOrCreate(['key'=>$p],['label'=>$p]);$u->roles()->attach($role);return $u;}
 private function product(string $handle,int $remote):Product{$p=Product::create(['sku'=>strtoupper($handle),'name'=>$handle]);ProductExternalReference::create(['product_id'=>$p->id,'provider'=>'woocommerce','connection_key'=>'shop.test','reference'=>(string)$remote,'reference_type'=>'product']);ProductProviderSnapshot::create(['product_id'=>$p->id,'provider'=>'woocommerce','connection_key'=>'shop.test','remote_product_id'=>$remote,'permalink'=>'https://shop.test/product/'.$handle.'/','payload_hash'=>hash('sha256',$handle)]);return $p;}
 private function upload(array $row,bool $extended=true):UploadedFile{$f=fopen('php://temp','w+');fputcsv($f,$extended?ProductReviewImportTemplate::HEADER:ProductReviewImportTemplate::BASE,',','"','');fputcsv($f,$row,',','"','');rewind($f);$s=stream_get_contents($f);fclose($f);return UploadedFile::fake()->createWithContent('reviews.csv',$s);}
 public function test_woo_id_or_handle_and_conflict_and_draft_dates():void{
  $p=$this->product('rosey',25447);$q=$this->product('aromia',25448);$u=$this->user();Http::fake();
  $r=['0','Fixture title','Original, negative fixture',1,'2025-01-02 10:30:00','Alice','alice@example.test','https://shop.test/product/rosey/','https://example.test/a.jpg;https://example.test/b.jpg','25447.0','','source-1','1'];
  $this->actingAs($u)->post('/marketing/reviews/import-drafts',['csv'=>$this->upload($r),'confirmed'=>true])->assertSessionHasNoErrors();
  $r[10]='aromia';$this->post('/marketing/reviews/import-drafts',['csv'=>$this->upload($r),'confirmed'=>true])->assertSessionHasErrors('csv');
  $r[9]='';$r[10]='aromia';$r[11]='source-2';$this->post('/marketing/reviews/import-drafts',['csv'=>$this->upload($r),'confirmed'=>true])->assertSessionHasNoErrors();
  $this->assertDatabaseCount('product_review_records',2);
  $one=ProductReviewRecord::where('product_id',$p->id)->firstOrFail();$two=ProductReviewRecord::where('product_id',$q->id)->firstOrFail();
  $this->assertSame(25447,(int)$one->remote_product_id);$this->assertSame(25448,(int)$two->remote_product_id);$this->assertSame('Fixture title',$one->original_title);$this->assertCount(2,$one->source_picture_urls);
  $this->assertSame('2025-01-02',$one->reviewed_at->toDateString());$this->assertNotNull($one->created_at);$this->assertNull($one->actual_published_at);
  $r[11]='source-2';$this->post('/marketing/reviews/import-drafts',['csv'=>$this->upload($r),'confirmed'=>true])->assertSessionHasNoErrors();$this->assertDatabaseCount('product_review_records',2);
  $this->get('/marketing/reviews/template')->assertOk();Http::assertNothingSent();
 }
 public function test_trash_exact_identity_disabled_then_verified_never_hard_delete():void{
  $p=$this->product('rosey',25447);$u=$this->user();
  Http::fake(['https://shop.test/wp-json/wc/v3/products/reviews*'=>Http::response([['id'=>101,'product_id'=>25447,'review'=>'Original','rating'=>1,'reviewer'=>'Alice','reviewer_email'=>'a@example.test','date_created_gmt'=>'2025-01-02T10:30:00','status'=>'approved']]),'https://shop.test/wp-json/wc/v3/byl-review-trash/101'=>fn($r)=>Http::response(['id'=>101,'product_id'=>$r['product_id'],'content_sha256'=>$r['content_sha256'],'status'=>'trash'])]);
  $this->actingAs($u)->post('/marketing/reviews/pull',['product_id'=>$p->id,'page'=>1])->assertSessionHasNoErrors();$r=ProductReviewRecord::firstOrFail();
  $this->post('/marketing/reviews/'.$r->id.'/trash',['reason'=>'duplicate','note'=>'Verified duplicate copy evidence','confirmed'=>true])->assertSessionHasErrors('delete');Http::assertSentCount(1);
  config(['services.woocommerce.review_delete_enabled'=>true]);
  $this->post('/marketing/reviews/'.$r->id.'/trash',['reason'=>'duplicate','note'=>'Verified duplicate copy evidence','confirmed'=>true])->assertSessionHasNoErrors();
  $this->assertSame('deleted',$r->fresh()->deletion_status);$this->assertSame('trash',$r->fresh()->remote_status);$this->assertSame('Original',$r->fresh()->original_content);$this->assertDatabaseCount('product_review_records',1);
  $this->post('/marketing/reviews/'.$r->id.'/trash',['reason'=>'duplicate','note'=>'Verified duplicate copy evidence','confirmed'=>true])->assertSessionHasNoErrors();Http::assertSentCount(2);
  Http::assertSent(fn($req)=>$req->method()==='POST'&&$req['product_id']===25447&&$req['content_sha256']===hash('sha256','Original'));
 }
}
