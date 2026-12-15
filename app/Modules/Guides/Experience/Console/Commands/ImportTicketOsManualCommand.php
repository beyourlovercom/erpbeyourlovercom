<?php

namespace App\Modules\Guides\Experience\Console\Commands;

use App\Modules\Audit\Application\AuditSource;
use App\Modules\Guides\Application\KnowledgeBaseService;
use App\Modules\Guides\Infrastructure\Models\GuideArticle;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ImportTicketOsManualCommand extends Command
{
    protected $signature='guides:import-ticket-os-manual {--actor-id=} {--apply}';
    protected $description='Preview or publish verified Ticket OS guide; never overwrite existing edited content.';
    private const SLUG='ticket-os-v1';
    private const TITLE='工单中心及费用追偿操作指南';

    public function handle(KnowledgeBaseService $service):int
    {
        $id=(string)$this->option('actor-id');$actor=ctype_digit($id)?User::query()->find($id):null;
        if(!$actor||!$actor->is_active||!$actor->can('guides.manage')){$this->error('Active guides.manage actor required.');return self::FAILURE;}
        try{
            $body=file_get_contents(resource_path('content/manuals/'.self::SLUG.'.md'));
            if(!$body)throw new RuntimeException('Guide source unavailable.');
            preg_match_all('~!\[[^\]]*\]\(([^)]+)\)~',$body,$matches);
            $expected=['ticket-os-workbench-v1.png','ticket-os-claim-v1.png','ticket-os-reports-v1.png'];
            $expected=array_map(fn($f)=>'/assets/guides/help-center-v1/'.$f,$expected);
            if($matches[1]!==$expected)throw new RuntimeException('Image manifest mismatch.');
            foreach($expected as $asset)if((@getimagesize(public_path(ltrim($asset,'/')))[2]??null)!==IMAGETYPE_PNG)throw new RuntimeException('Missing guide screenshot.');
            $data=['slug'=>self::SLUG,'title'=>self::TITLE,'content_type'=>'manual','summary'=>'工单归因、原仓库追偿、实际赔付及周月对账。','markdown_body'=>$body];
            $apply=(bool)$this->option('apply');
            $result=DB::transaction(function()use($data,$service,$actor,$apply){
                $rows=GuideArticle::query()->where(fn($q)=>$q->where('slug',self::SLUG)->orWhere('slug','like',self::SLUG.'-%')->orWhere('title',self::TITLE))->lockForUpdate()->get();
                if($rows->isNotEmpty()){
                    $g=$rows->first();
                    if($rows->count()!==1||$g->slug!==self::SLUG||$g->title!==$data['title']||$g->content_type!=='manual'||$g->summary!==$data['summary']||$g->markdown_body!==$data['markdown_body']||filled($g->video_url)||$g->status!=='published'||!$g->published_at||$g->published_at->isFuture())throw new RuntimeException('Existing, edited or duplicate article; review manually.');
                    return 'UNCHANGED';
                }
                if(!$apply)return 'DRY RUN: would create one guide';
                if(!config('ticket_os.enabled'))throw new RuntimeException('Ticket OS is not enabled; guide publication remains gated.');
                $g=$service->createGuide($data,$actor,AuditSource::InternalSystem);
                if($g->slug!==self::SLUG)throw new RuntimeException('Canonical slug collision.');
                $service->setGuidePublished($g,true,$actor,AuditSource::InternalSystem);
                return 'CREATED AND PUBLISHED';
            });
            $this->info($result);return self::SUCCESS;
        }catch(\Throwable $e){$this->error('Guide import refused: '.$e->getMessage());return self::FAILURE;}
    }
}
