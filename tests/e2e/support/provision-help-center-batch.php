<?php

// Disposable UAT only: exercise the existing Guides service, not a production import path.
use App\Modules\Guides\Application\KnowledgeBaseService;
use App\Modules\Guides\Infrastructure\Models\GuideArticle;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
require __DIR__.'/../../../vendor/autoload.php';
$app=require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (!app()->environment('testing') || getenv('BYL_E2E_DISPOSABLE') !== 'true' || DB::getDriverName()!=='sqlite' || realpath(DB::connection()->getDatabaseName())!==realpath(getenv('DB_DATABASE'))) throw new RuntimeException('Unsafe fixture');
$actor=User::where('email','admin@local.test')->firstOrFail();
if (!$actor->can('guides.manage')) throw new RuntimeException('Fixture actor cannot manage guides');
$service=app(KnowledgeBaseService::class);
$items=json_decode(file_get_contents(resource_path('content/manuals/help-center-catalog.json')),true,512,JSON_THROW_ON_ERROR);
if (count($items)!==44 || GuideArticle::count()!==0) throw new RuntimeException('Unexpected fixture state');
// Model the known production billing guide, then exercise the actual batch importer.
$billing=$service->createGuide(['slug'=>'warehouse-billing-center-v1','title'=>'仓库月度账单及自动对账 V1.0','summary'=>'MorePlus 月度费用查询、API 快照、原件归档、差异核对及 Excel 下载。','content_type'=>'manual','markdown_body'=>file_get_contents(base_path('docs/finance/warehouse-billing-center-v1-manual.zh.md'))],$actor);
$service->setGuidePublished($billing,true,$actor);
foreach ([false,true,true] as $apply) {
    if (\Illuminate\Support\Facades\Artisan::call('guides:import-help-center',['--actor-id'=>$actor->id,'--apply'=>$apply])!==0) throw new RuntimeException('Batch import failed');
}
if (GuideArticle::where('slug','warehouse-billing-center-v1')->sole()->id!==$billing->id) throw new RuntimeException('Billing identity changed');
if (GuideArticle::published()->count()!==45) throw new RuntimeException('Expected 45 manuals');
echo "DISPOSABLE_45_GUIDES_PUBLISHED\n";
