<?php
namespace App\Modules\Logistics\Application\Wlwy;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class CanadaLabelDownload
{
    public function fetch(string $url):?string
    {
        $p=parse_url($url);$host=strtolower($p['host']??'');
        if(($p['scheme']??null)!=='https'||isset($p['user'])||isset($p['pass'])||isset($p['port'])||!in_array($host,config('wlwy.ca_inbound_pdf_hosts',[]),true)||filter_var($host,FILTER_VALIDATE_IP))throw new RuntimeException('CA_LABEL_HOST_NOT_APPROVED');
        $ips=gethostbynamel($host);
        if(!$ips||array_filter($ips,fn($ip)=>!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)))throw new RuntimeException('CA_LABEL_HOST_NOT_APPROVED');
        try{
            $r=Http::withOptions(['allow_redirects'=>false,'curl'=>[CURLOPT_RESOLVE=>[$host.':443:'.$ips[0]]],'progress'=>function($total,$downloaded){if($total>8*1024*1024||$downloaded>8*1024*1024)throw new RuntimeException('CA_LABEL_TOO_LARGE');}])->connectTimeout(5)->timeout(20)->get($url);
        }catch(\Throwable){return null;}
        if(!$r->successful())return null;
        $bytes=$r->body();
        if(strlen($bytes)>8*1024*1024||!str_starts_with($bytes,'%PDF-'))throw new RuntimeException('CA_LABEL_INVALID_PDF');
        return $bytes;
    }
}
