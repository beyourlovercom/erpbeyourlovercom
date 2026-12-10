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
if (\Illuminate\Support\Facades\Artisan::call('guides:import-restock-manual',['--actor-id'=>$actor->id,'--apply'=>true])!==0) throw new RuntimeException('Restock import failed');
foreach ($items as $item) {
    $slug=$item['slug'];
    $body=file_get_contents(resource_path('content/manuals/'.$slug.'.md'));
    $image=public_path('assets/guides/help-center-v1/'.$slug.'.png');
    if (!is_string($body)||!is_file($image)||!str_contains($body,'/assets/guides/help-center-v1/'.$slug.'.png')) throw new RuntimeException('Missing content '.$slug);
    $guide=$service->createGuide(['slug'=>$slug,'title'=>$item['title'],'content_type'=>'manual','summary'=>$item['summary'],'markdown_body'=>$body],$actor);
    if ($guide->slug!==$slug) throw new RuntimeException('Slug mismatch '.$slug);
    $service->setGuidePublished($guide,true,$actor);
}
if (GuideArticle::published()->count()!==45) throw new RuntimeException('Expected 45 manuals');
echo "DISPOSABLE_45_GUIDES_PUBLISHED\n";
