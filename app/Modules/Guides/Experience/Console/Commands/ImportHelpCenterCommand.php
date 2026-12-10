<?php

namespace App\Modules\Guides\Experience\Console\Commands;

use App\Modules\Audit\Application\AuditSource;
use App\Modules\Guides\Application\KnowledgeBaseService;
use App\Modules\Guides\Infrastructure\Models\GuideArticle;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ImportHelpCenterCommand extends Command
{
    protected $signature = 'guides:import-help-center {--actor-id= : Active guides.manage user} {--apply : Explicitly publish missing guides}';
    protected $description = 'Validate and import the approved V1 catalog atomically, without overwriting existing content.';

    public function handle(KnowledgeBaseService $service): int
    {
        $id = (string) $this->option('actor-id');
        $actor = ctype_digit($id) ? User::find($id) : null;
        if (!$actor || !$actor->is_active || !$actor->can('guides.manage')) {
            $this->error('An active guides.manage actor is required.');
            return self::FAILURE;
        }
        try {
            $rows = $this->content();
            $apply = (bool) $this->option('apply');
            $counts = DB::transaction(function () use ($rows,$apply,$actor,$service) {
                // Check the whole batch before writing any new article.
                $missing = []; $upgrade = null;
                foreach ($rows as $data) {
                    $query = GuideArticle::query()->where(fn ($q) => $q->where('slug',$data['slug'])->orWhere('slug','like',$data['slug'].'-%')->orWhere('title',$data['title']));
                    if ($data['slug']==='warehouse-billing-center-v1') {
                        $query->orWhere('slug','finance-warehouse-billing')->orWhere('title','MorePlus 仓库月度账单及自动对账');
                    }
                    $matches = ($apply ? $query->lockForUpdate() : $query)->get();
                    if ($matches->isEmpty()) { $missing[] = $data; continue; }
                    $guide = $matches->first();
                    if ($matches->count()===1 && $guide->slug==='warehouse-billing-center-v1' && $guide->slug===$data['slug']
                        && $guide->title===$data['title'] && $guide->summary===$data['summary'] && $guide->content_type==='manual'
                        && $guide->status==='published' && $guide->published_at && !$guide->published_at->isFuture()
                        && !filled($guide->video_url)
                        && hash('sha256',$guide->markdown_body)==='cc889ec429bf17d69120dcebeeb9525e01d8d0a70eee336ee47da1701df7ae91') {
                        $upgrade=[$guide,$data['markdown_body']];
                        continue;
                    }
                    if ($matches->count() !== 1 || $guide->status !== 'published' || !$guide->published_at || $guide->published_at->isFuture() || filled($guide->video_url)
                        || collect($data)->contains(fn ($value,$key) => $guide->{$key} !== $value)) {
                        throw new RuntimeException('Existing, edited, unpublished or duplicate article: '.$data['slug']);
                    }
                }
                // Restock uses the already-tested single-guide command in the same transaction.
                $restockExists = GuideArticle::where('slug','independent-restock-v1-v2')->exists();
                $exit = $this->callSilent('guides:import-restock-manual',['--actor-id'=>$actor->id,'--apply'=>$apply]);
                if ($exit !== self::SUCCESS) throw new RuntimeException('Restock import validation failed.');
                if ($apply && $upgrade) $service->updateGuide($upgrade[0],['markdown_body'=>$upgrade[1]],$actor,AuditSource::InternalSystem);
                if ($apply) foreach ($missing as $data) {
                    $guide = $service->createGuide($data,$actor,AuditSource::InternalSystem);
                    if ($guide->slug !== $data['slug']) throw new RuntimeException('Canonical slug collision: '.$data['slug']);
                    $service->setGuidePublished($guide,true,$actor,AuditSource::InternalSystem);
                }
                return ['new'=>count($missing)+($restockExists?0:1),'updated'=>$upgrade?1:0,'unchanged'=>45-count($missing)-($restockExists?0:1)-($upgrade?1:0)];
            });
            $this->info(($apply?'APPLY':'DRY RUN').': batch new='.$counts['new'].' updated='.$counts['updated'].' unchanged='.$counts['unchanged']);
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Import refused; transaction not committed. '.($e instanceof RuntimeException && !$e instanceof \Illuminate\Database\QueryException ? $e->getMessage() : 'Check catalog, database and audit logs.'));
            return self::FAILURE;
        }
    }

    private function content(): array
    {
        $dir = resource_path('content/manuals');
        $catalog = json_decode(file_get_contents($dir.'/help-center-catalog.json'),true,512,JSON_THROW_ON_ERROR);
        $manifest = json_decode(file_get_contents($dir.'/help-center-capture-manifest.json'),true,512,JSON_THROW_ON_ERROR);
        if (count($catalog)!==44 || count($manifest['records'])!==44 || count(array_unique(array_column($catalog,'slug')))!==44 || count(array_unique(array_column($manifest['records'],'slug')))!==44) throw new RuntimeException('Catalog count/identity mismatch.');
        $evidence = array_column($manifest['records'],null,'slug');
        $rows = [];
        foreach ($catalog as $item) {
            $slug = $item['slug'];
            if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$slug)) throw new RuntimeException('Invalid canonical slug.');
            $asset = '/assets/guides/help-center-v1/'.$slug.'.png';
            $proof = $evidence[$slug] ?? [];
            $file = public_path(ltrim($asset,'/'));
            $body = file_get_contents($dir.'/'.$slug.'.md');
            if (($proof['capture']??null)!=='PASS' || ($proof['image']??null)!==$asset || !is_file($file) || hash_file('sha256',$file)!==($proof['sha256']??null) || !is_string($body) || trim($body)==='') throw new RuntimeException('Missing or changed content: '.$slug);
            preg_match_all('~!\[[^\]]*\]\(([^)]+)\)~',$body,$matches);
            $expected = [$asset];
            if ($slug==='warehouse-billing-center-v1') $expected[]='/assets/guides/warehouse-billing-v1-flow.svg';
            foreach (($proof['additional_images']??[]) as $extra) {
                $extraPath=$extra['path']??'';
                if (!preg_match('~^/assets/guides/help-center-v1/[a-z0-9-]+\.png$~D',$extraPath) || !is_file(public_path(ltrim($extraPath,'/'))) || hash_file('sha256',public_path(ltrim($extraPath,'/')))!==($extra['sha256']??null)) throw new RuntimeException('Invalid extra screenshot: '.$slug);
                $expected[]=$extraPath;
            }
            sort($expected); $actual=$matches[1]; sort($actual);
            if ($actual!==$expected) throw new RuntimeException('Image reference mismatch: '.$slug);
            foreach ($expected as $image) if (!is_file(public_path(ltrim($image,'/')))) throw new RuntimeException('Missing image: '.$slug);
            $rows[]=['slug'=>$slug,'title'=>$item['title'],'summary'=>$item['summary'],'content_type'=>'manual','markdown_body'=>$body];
        }
        return $rows;
    }
}
