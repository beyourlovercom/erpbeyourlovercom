<?php

namespace App\Modules\Guides\Experience\Console\Commands;

use App\Modules\Audit\Application\AuditSource;
use App\Modules\Guides\Application\KnowledgeBaseService;
use App\Modules\Guides\Infrastructure\Models\GuideArticle;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ImportBillingManagerFinanceManualCommand extends Command
{
    protected $signature='guides:import-billing-manager-finance-manual {--actor-id= : Active ERP user with guides.manage} {--apply : Explicitly publish the canonical guide}';
    protected $description='Preview or publish the billing manager finance manual without overwriting existing guide edits.';
    private const SLUG='billing-manager-finance-v13';
    private const TITLE='统一账单管理中心 V1.3 财务与历史账单指南';
    private const SUMMARY='当前原件费用核实、仓库趋势、销售额完整性及历史账单迁移。';

    public function handle(KnowledgeBaseService $service):int
    {
        $actorId=(string)$this->option('actor-id');$actor=ctype_digit($actorId)?User::query()->find($actorId):null;
        if(!$actor||!$actor->is_active||!$actor->can('guides.manage')){$this->error('An active guides.manage actor is required.');return self::FAILURE;}
        try{
            $source=resource_path('content/manuals/'.self::SLUG.'.md');
            $body=is_file($source)?file_get_contents($source):false;
            $asset='/assets/guides/help-center-v1/billing-manager-core-v13.png';
            if(!is_string($body)||trim($body)===''||!str_contains($body,']('.$asset.')')||(@getimagesize(public_path(ltrim($asset,'/')))[2]??null)!==IMAGETYPE_PNG)throw new RuntimeException('Manual source or verified screenshot missing.');
            $data=['slug'=>self::SLUG,'title'=>self::TITLE,'content_type'=>'manual','summary'=>self::SUMMARY,'markdown_body'=>$body];
            $result=DB::transaction(function()use($service,$actor,$data){
                $query=GuideArticle::query()->where(fn($q)=>$q->where('slug',self::SLUG)->orWhere('slug','like',self::SLUG.'-%')->orWhere('title',self::TITLE));
                $matches=$this->option('apply')?$query->lockForUpdate()->get():$query->get();
                if($matches->isNotEmpty()){
                    $g=$matches->first();
                    if($matches->count()!==1||$g->slug!==self::SLUG||$g->status!=='published'||!$g->published_at||$g->published_at->isFuture()||$g->title!==$data['title']||$g->content_type!=='manual'||$g->summary!==$data['summary']||$g->markdown_body!==$data['markdown_body']||filled($g->video_url))throw new RuntimeException('Existing, edited or unpublished article detected; no changes.');
                    return 'UNCHANGED';
                }
                if(!$this->option('apply'))return 'DRY RUN: would publish one guide';
                $g=$service->createGuide($data,$actor,AuditSource::InternalSystem);
                if($g->slug!==self::SLUG)throw new RuntimeException('Canonical guide slug collision.');
                $service->setGuidePublished($g,true,$actor,AuditSource::InternalSystem);
                return 'CREATED AND PUBLISHED';
            });
            $this->info($result);return self::SUCCESS;
        }catch(\Throwable $e){report($e);$this->error('Guide import not completed: '.($e instanceof RuntimeException?$e->getMessage():'database or source error'));return self::FAILURE;}
    }
}
