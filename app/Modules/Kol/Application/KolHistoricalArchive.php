<?php

namespace App\Modules\Kol\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Kol\Infrastructure\Models\Kol;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateAccount;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class KolHistoricalArchive
{
    public function __construct(private readonly KolService $kols, private readonly AuditRecorder $audit) {}

    public static function profileKey(?string $value): ?string
    {
        $p = parse_url(trim((string)$value));
        if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http','https'], true) || isset($p['user']) || isset($p['pass'])) return null;
        $host = preg_replace('/^(www\.|m\.)/', '', strtolower($p['host'] ?? ''));
        if ($host === 'twitter.com') $host = 'x.com';
        $path = rtrim($p['path'] ?? '', '/');
        if (!$host || !$path) return null;
        if (in_array($host, ['x.com','instagram.com','tiktok.com','onlyfans.com','fansly.com'], true)) {
            if (count(explode('/', ltrim($path,'/'))) !== 1) return null;
            $path = strtolower($path);
        } elseif (!in_array($host, ['youtube.com','youtu.be','facebook.com','reddit.com'],true)) return null;
        return $host.$path;
    }

    private function authorize(User $actor): void
    {
        if (!KolScope::canOperate($actor) || !KolScope::isAllScope($actor) || !$actor->can('system.permissions.manage')) throw new RuntimeException('Administrator archive permission required.');
    }

    private function profileIds(string $key): array
    {
        $ids = [];
        foreach (DB::table('kol_social_accounts')->select('kol_id','profile_url')->cursor() as $s) {
            if (self::profileKey($s->profile_url) === $key) $ids[] = (int)$s->kol_id;
        }
        foreach (DB::table('kols')->whereNotNull('kol_profile_url')->select('id','kol_profile_url')->cursor() as $k) {
            if (self::profileKey($k->kol_profile_url) === $key) $ids[] = (int)$k->id;
        }
        return array_values(array_unique($ids));
    }

    private function hashPayload(array $row): string
    {
        return hash('sha256', json_encode($row, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }

    private function safeText(mixed $v, int $max): ?string
    {
        if ($v === null || $v === '') return null;
        if (!is_scalar($v) || mb_strlen((string)$v)>$max) throw new RuntimeException('Historical value malformed or too long.');
        return (string)$v;
    }

    private function url(mixed $v): ?string
    {
        $s=$this->safeText($v,2048);
        if ($s===null) return null;
        $p=parse_url($s);
        if (!$p || !in_array(strtolower($p['scheme']??''),['http','https'],true)||empty($p['host'])||isset($p['user'])||isset($p['pass'])) return null;
        return $s;
    }

    public function archive(array $rows, User $actor, bool $apply): array
    {
        $this->authorize($actor);
        if (!$rows || count($rows)>25000) throw new RuntimeException('Invalid archive size.');
        $seen=[]; $plan=[]; $existing=0; $profileCache=[];
        $hasTable=\Illuminate\Support\Facades\Schema::hasTable('kol_historical_collaboration_archives');
        if ($apply && !$hasTable) throw new RuntimeException('Install archive migration before apply.');
        foreach ($rows as $r) {
            $key=$r['source_key']??''; $profile=self::profileKey($r['profile_url']??null); $id=(int)($r['kol_id']??0);
            if (!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||isset($seen[$key])||!$profile||!$id) throw new RuntimeException('Duplicate or invalid source identity.');
            $seen[$key]=true;
            $ids=$profileCache[$profile]??=$this->profileIds($profile);
            if ($ids!==[$id]||!Kol::query()->active()->whereKey($id)->exists()) throw new RuntimeException('Current profile identity no longer matches.');
            $refs=$r['source_references']??[]; $media=$r['media_references']??[];
            if (!is_array($refs)||!$refs||count($refs)>10||!is_array($media)||count($media)>100) throw new RuntimeException('Invalid provenance.');
            foreach ($refs as $ref) { if (!is_array($ref)||!is_string($ref['source']??null)||!is_int($ref['row']??null)||$ref['row']<1) throw new RuntimeException('Invalid source reference.'); }
            foreach ($media as $m) { if (!is_array($m)||!preg_match('/^[a-f0-9]{64}$/D',$m['sha256']??'')) throw new RuntimeException('Invalid media hash.'); }
            $p=['source_key'=>$key,'kol_id'=>$id,'source_date'=>$this->safeText($r['source_date']??null,64),'order_number'=>$this->safeText($r['order_number']??null,128),'tracking_number'=>$this->safeText($r['tracking_number']??null,128),'sku'=>$this->safeText($r['sku']??null,128),'post_url'=>$this->url($r['post_url']??null),'source_references'=>json_encode($refs,JSON_THROW_ON_ERROR),'media_references'=>json_encode($media,JSON_THROW_ON_ERROR)];
            $p['payload_sha256']=$this->hashPayload($p);
            $old=$hasTable?DB::table('kol_historical_collaboration_archives')->where('source_key',$key)->first():null;
            if ($old) { if ($old->payload_sha256!==$p['payload_sha256']) throw new RuntimeException('Existing archive evidence differs; no overwrite.'); $existing++; continue; }
            $plan[]=$p;
        }
        if ($apply && $plan) DB::transaction(function () use ($plan,$actor) {
            foreach ($plan as $p) DB::table('kol_historical_collaboration_archives')->insert($p+['created_at'=>now(),'updated_at'=>now()]);
            $this->audit->record(AuditActor::user($actor,AuditSource::InternalSystem),'kol.history.archive.imported','kol_historical_collaboration_archives',0,null,['created'=>count($plan)],'historical_archive_cli_import');
        });
        return ['received'=>count($rows),'new'=>count($plan),'existing'=>$existing,'applied'=>$apply,'kol_count'=>count(array_unique(array_column($rows,'kol_id')))];
    }

    public function historyFor(Kol $kol): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('kol_historical_collaboration_archives')) return [];
        return DB::table('kol_historical_collaboration_archives')->where('kol_id',$kol->id)->orderByDesc('source_date')->orderByDesc('id')->limit(500)->get()->map(fn($r)=>[
            'id'=>$r->id,'date'=>$r->source_date,'order_number'=>$r->order_number,'tracking_number'=>$r->tracking_number,'sku'=>$r->sku,'post_url'=>$r->post_url,
            'source_references'=>json_decode($r->source_references,true),'media_count'=>count(json_decode($r->media_references,true)??[]),'media'=>array_map(fn($m)=>['sha256'=>$m['sha256'],'available'=>\Illuminate\Support\Facades\Storage::disk('local')->exists(KolHistoricalArchiveMedia::path($m['sha256'])),'url'=>route('kol.library.history-media',['kol'=>$r->kol_id,'sha'=>$m['sha256']])],json_decode($r->media_references,true)??[])
        ])->all();
    }
}
