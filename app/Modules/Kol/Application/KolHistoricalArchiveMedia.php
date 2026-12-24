<?php

namespace App\Modules\Kol\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Kol\Infrastructure\Models\Kol;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

final class KolHistoricalArchiveMedia
{
    public static function path(string $sha): string
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$sha))throw new RuntimeException('Invalid media identity.');
        return 'kol-history-media/'.$sha;
    }

    public function allowedFor(Kol $kol,string $sha):bool
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$sha))return false;
        foreach(DB::table('kol_historical_collaboration_archives')->where('kol_id',$kol->id)->pluck('media_references') as $refs)
            foreach(json_decode($refs,true)??[] as $m)if(($m['sha256']??null)===$sha)return true;
        return false;
    }

    public function import(string $zipPath,User $actor):array
    {
        if(!KolScope::canOperate($actor)||!KolScope::isAllScope($actor)||!$actor->can('system.permissions.manage'))throw new RuntimeException('Administrator media import permission required.');
        if(!is_file($zipPath)||filesize($zipPath)>25*1024*1024)throw new RuntimeException('Invalid archive size.');
        $allowed=[];foreach(DB::table('kol_historical_collaboration_archives')->pluck('media_references') as $refs)foreach(json_decode($refs,true)??[] as $m)$allowed[$m['sha256']??'']=true;
        $z=new ZipArchive();if($z->open($zipPath)!==true)throw new RuntimeException('Invalid ZIP.');
        $plan=[];$total=0;
        try{
            if($z->numFiles<1||$z->numFiles>100)throw new RuntimeException('ZIP entry limit exceeded.');
            for($i=0;$i<$z->numFiles;$i++){
                $st=$z->statIndex($i);$name=$st['name']??'';$bytes=(int)($st['size']??0);
                if(!preg_match('/^([a-f0-9]{64})\.(png|jpe?g|webp|gif)$/Di',$name,$m)||!isset($allowed[strtolower($m[1])])||$bytes<1||$bytes>8*1024*1024)throw new RuntimeException('ZIP includes an unrecognized media file.');
                $sha=strtolower($m[1]);if(isset($plan[$sha]))throw new RuntimeException('Duplicate image in ZIP.');
                $total+=$bytes;if($total>25*1024*1024)throw new RuntimeException('Uncompressed file size limit exceeded.');
                $content=$z->getFromIndex($i,$bytes);
                if(!is_string($content)||strlen($content)!==$bytes||hash('sha256',$content)!==$sha)throw new RuntimeException('Image checksum mismatch.');
                $mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($content);if(!in_array($mime,['image/png','image/jpeg','image/webp','image/gif'],true))throw new RuntimeException('Image format rejected.');
                $plan[$sha]=$content;
            }
        }finally{$z->close();}
        $disk=Storage::disk('local');$new=0;$existing=0;
        foreach($plan as $sha=>$bytes){$p=self::path($sha);if($disk->exists($p)){if(hash('sha256',$disk->get($p))!==$sha)throw new RuntimeException('Stored media integrity mismatch.');$existing++;continue;}if(!$disk->put($p,$bytes))throw new RuntimeException('Image storage failed; retry remaining files.');$new++;}
        return ['received'=>count($plan),'new'=>$new,'existing'=>$existing];
    }
}
