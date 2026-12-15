<?php
namespace App\Modules\Finance\Experience\Console\Commands;

use App\Models\User;
use App\Modules\Finance\Application\{BillingManagerArchive,BillingOriginalValidator};
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\WarehouseCost\WarehouseBillProviderRegistry;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/** Historical supplied originals, not legacy financial import or approval. */
final class BillingManagerArchiveStagedUsCommand extends Command
{
    protected $signature='billing-manager:archive-staged-us {--actor-id=} {--manifest= : Private reviewed JSON decisions} {--apply : Archive into vacant slots only}';
    protected $description='Archive the explicitly supplied US 2026 originals as pending review; never post costs.';
    public function handle(BillingManagerArchive $archive,BillingOriginalValidator $validator,WarehouseBillProviderRegistry $providers):int
    {
        try{
            $actor=User::findOrFail((int)$this->option('actor-id'));
            if(!config('billing_manager.enabled')||!$actor->is_active||!$actor->can('billing.review')||!$actor->can('accounting.view')||!$actor->can('analysis.view'))throw new RuntimeException('staged_archive_scope_denied');
            $root=realpath(storage_path('app/private/billing-import-staging/2026-us-ny-us-la-20261215'));
            $path=realpath((string)$this->option('manifest'));
            if(!$root||!$path||dirname($path)!==$root||!is_file($path)||filesize($path)>65536)throw new RuntimeException('staged_archive_manifest_required');
            $decisions=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
            if(!is_array($decisions)||!array_is_list($decisions)||!$decisions||count($decisions)>19)throw new RuntimeException('staged_archive_manifest_invalid');
            $seen=[];$result=[];
            foreach($decisions as $d){
                $code=$d['warehouse']??'';$month=$d['month']??'';$sha=$d['sha256']??'';$name=$d['filename']??'';
                $provider=['US-NY'=>'speeda-us-ny','US-LA'=>'moreplus'][$code]??null;
                if(!$provider||!preg_match('/^2026-(0[1-9]|1[0-2])$/D',$month)||!preg_match('/^[a-f0-9]{64}$/D',$sha)||!is_string($name)||basename($name)!==$name||!str_ends_with($name,'.xlsx')||isset($seen[$code.':'.$month]))throw new RuntimeException('staged_archive_decision_invalid');
                $seen[$code.':'.$month]=true;
                $expectedName=$code==='US-NY'?'美东仓-2026年'.(int)substr($month,5).'月.xlsx':'美西-'.(int)substr($month,5).'月.xlsx';
                if($name!==$expectedName)throw new RuntimeException('staged_archive_filename_period_mismatch');
                $f=$root.'/'.$sha.'.xlsx';
                if(!is_file($f)||is_link($f)||hash_file('sha256',$f)!==$sha)throw new RuntimeException('staged_archive_hash_mismatch');
                $w=Warehouse::query()->where('code',$code)->sole();
                $file=new UploadedFile($f,$name,'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true);
                $validator->inspect($file);
                $current=$archive->current($w->id,$month);
                if($current){
                    if($current->sha256===$sha){$archive->verify($current);$result[]=['warehouse'=>$code,'month'=>$month,'state'=>'UNCHANGED','version_id'=>$current->id];}
                    else $result[]=['warehouse'=>$code,'month'=>$month,'state'=>'EXISTING_VERSION_PRESERVED','version_id'=>$current->id];
                    continue;
                }
                $total=null;$parse='parsed';
                try{$p=$providers->get($provider)->read($f);}
                catch(\InvalidArgumentException $e){$p=null;$parse='manual_review';}
                if($p){
                    $period=$p['invoice']['billing_period']??$p['periods']['storage']??$p['periods']['shipping']??null;
                    if(!$period||substr($period['start'],0,7)!==$month||substr($period['end'],0,7)!==$month||$p['invoice']['currency']!=='USD')throw new RuntimeException('staged_archive_settlement_mismatch');
                    $total=(string)$p['totals']['total'];
                }
                $item=['warehouse'=>$code,'month'=>$month,'state'=>'READY_PENDING','parser'=>$parse,'declared_amount'=>$total];
                if($this->option('apply')){
                    $data=['generation'=>0,'request_id'=>(string)Uuid::uuid5(Uuid::NAMESPACE_URL,'byl:staged-us:'.$code.':'.$month.':'.$sha),'currency'=>'USD','expected_sha256'=>$sha,'staging_reason'=>'Owner supplied 2026 US source archive; original pending review, no financial posting. Parser: '.$parse];
                    if($total!==null)$data['declared_amount']=$total;
                    $v=$archive->upload($w,$month,$file,$data,$actor);
                    $item['state']='ARCHIVED_PENDING';$item['version_id']=$v['id'];
                }
                $result[]=$item;
            }
            $this->line(json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));return self::SUCCESS;
        }catch(\Throwable $e){$this->error('Staged archive stopped: '.get_class($e).' '.$e->getMessage());return self::FAILURE;}
    }
}
