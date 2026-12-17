<?php
namespace App\Modules\Finance\Application;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/** Archive only; never execute formulas, macros, extracted attachments or remote content. */
final class BillingOriginalValidator
{
    private function reject():never {throw ValidationException::withMessages(['bill'=>'原件格式、内容或容量不符合安全归档要求。']);}
    public function inspect(UploadedFile $file, bool $allowWorkbookReferencesForArchive = false):array
    {
        $p=$file->getRealPath();$n=$file->getSize();$ext=strtolower($file->getClientOriginalExtension());
        if(!$file->isValid()||!$p||$n<1||$n>16*1024*1024)$this->reject();
        $head=file_get_contents($p,false,null,0,16);$mime=(new \finfo(FILEINFO_MIME_TYPE))->file($p);
        switch($ext){
            case 'xlsx':case 'zip':
                if(!str_starts_with($head,"PK\x03\x04"))$this->reject();
                $z=new ZipArchive;if($z->open($p,ZipArchive::CHECKCONS)!==true)$this->reject();
                try{
                    if($z->numFiles>500||$z->numFiles<1)$this->reject();
                    $total=0;$names=[];
                    for($i=0;$i<$z->numFiles;$i++){
                        $s=$z->statIndex($i);$name=$s['name'];$key=strtolower($name);
                        if(isset($names[$key])||preg_match('~(^/|^[A-Za-z]:|\\\\|(^|/)\.\.(/|$)|[\x00-\x1f])~',$name)||substr_count($name,'/')>12||($s['encryption_method']??0)!==0)$this->reject();
                        $names[$key]=true;$total+=$s['size'];
                        $ops=0;$attr=0;$z->getExternalAttributesIndex($i,$ops,$attr);
                        if((($attr>>16)&0170000)===0120000||$total>96*1024*1024||preg_match('/\.(zip|7z|rar|xlsm|exe|dll|js|bat|cmd|ps1|html|svg)$/i',$name))$this->reject();
                        if($ext==='zip'&&!str_ends_with($name,'/')&&!preg_match('/\.(xlsx|xls|csv|pdf|png|jpg|jpeg|webp)$/i',$name))$this->reject();
                        if($ext==='xlsx'&&(str_contains($key,'vbaproject')||(!$allowWorkbookReferencesForArchive&&str_contains($key,'externallinks/'))))$this->reject();
                    }
                    if($ext==='xlsx'&&(!isset($names['[content_types].xml'],$names['xl/workbook.xml'])))$this->reject();
                }finally{$z->close();}
                break;
            case 'xls':
                if(!str_starts_with($head,hex2bin('d0cf11e0a1b11ae1'))||!in_array($mime,['application/vnd.ms-excel','application/x-ole-storage','application/CDFV2','application/octet-stream'],true))$this->reject();
                break; // OLE bytes only; never parsed in Core.
            case 'pdf':if(!str_starts_with($head,'%PDF-')||$mime!=='application/pdf')$this->reject();break;
            case 'png':case 'jpg':case 'jpeg':case 'webp':
                $info=@getimagesize($p);$expected=match($ext){'png'=>IMAGETYPE_PNG,'webp'=>IMAGETYPE_WEBP,default=>IMAGETYPE_JPEG};
                if(!$info||$info[2]!==$expected||$info[0]*$info[1]>40000000)$this->reject();break;
            case 'csv':
                if(!in_array($mime,['text/plain','text/csv','application/csv'],true))$this->reject();
                $contents=file_get_contents($p);if(str_contains($contents,"\0")||!mb_check_encoding($contents,'UTF-8'))$this->reject();break;
            default:$this->reject();
        }
        $sha=hash_file('sha256',$p);if(!$sha)$this->reject();
        $safe=preg_replace('/[\x00-\x1f\x7f]/u','_',basename(str_replace('\\','/',$file->getClientOriginalName())));
        if(!is_string($safe)||trim($safe)==='')$this->reject();
        return ['format'=>$ext,'sha256'=>$sha,'size_bytes'=>$n,'original_name'=>mb_substr($safe,0,250)];
    }
}
