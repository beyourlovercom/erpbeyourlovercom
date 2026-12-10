<?php

namespace App\Modules\Shell\Application;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class WooApiCircuit
{
    private function key(): string
    {
        return 'api-protection:woo:'.hash('sha256', app()->environment().'|'.config('services.woocommerce.connection_key').'|'.config('services.woocommerce.url'));
    }

    public function state(): array
    {
        return Cache::get($this->key(), []) + [
            'read_failures'=>0,'write_failures'=>0,'read_paused'=>false,'write_paused'=>false,
            'last_read_success'=>null,'last_write_success'=>null,'last_auth_failure'=>null,'last_read_probe'=>null,
            'write_trial_until'=>0,'last_write_trial'=>0,
        ];
    }

    public function paused(): bool
    {
        if (!ApiProtection::enforced()) return false;
        if(config('api_protection.vault_status')==='unavailable')return true;
        $s=$this->state();
        return $s['read_paused'] || ($s['write_paused'] && (int)$s['write_trial_until']<now()->timestamp);
    }

    public static function authenticationFailure(\Throwable $error): bool
    {
        return $error instanceof WooApiCircuitOpen
            || ($error instanceof RequestException && self::authStatus($error->response->status(), (string)$error->response->json('code')));
    }

    private static function authStatus(int $status,string $code): bool
    {
        return $status===401 || ($status===403 && in_array($code,[
            'woocommerce_rest_cannot_view','woocommerce_rest_cannot_edit','woocommerce_rest_cannot_create',
            'woocommerce_rest_authentication_error','rest_forbidden','rest_cookie_invalid_nonce','invalid_username',
        ],true));
    }

    public function observe(bool $write,int $status,string $code=''): void
    {
        if (!ApiProtection::enforced()) return;
        $scope=$write?'write':'read';
        if (!self::authStatus($status,$code) && ($status<200 || $status>=300)) return;
        Cache::lock($this->key().':lock',10)->block(3,function() use($scope,$status,$code): void {
            $s=$this->state();
            if(self::authStatus($status,$code)){
                $s[$scope.'_failures']++;
                $s['last_auth_failure']=now()->toIso8601String();
                if($s[$scope.'_failures']>=3){
                    $s[$scope.'_paused']=true;
                    if($scope==='read') $s['last_read_probe']=now()->timestamp;
                    else {$s['write_trial_until']=0;$s['last_write_trial']=now()->timestamp;}
                }
            }else{
                $s[$scope.'_failures']=0;
                $s[$scope.'_paused']=false;
                $s['last_'.$scope.'_success']=now()->toIso8601String();
                if($scope==='write')$s['write_trial_until']=0;
            }
            Cache::forever($this->key(),$s);
        });
    }

    /** A successful read enables at most one already-authorized real order PUT.
     * It does not declare write access recovered. No synthetic write is sent. */
    public function offerWriteTrial(): void
    {
        Cache::lock($this->key().':lock',10)->block(3,function():void{
            $s=$this->state();
            if($s['read_paused']||!$s['write_paused']||!$s['last_read_success']
                ||now()->timestamp-(int)$s['last_write_trial']<300
                ||(int)$s['write_trial_until']>=now()->timestamp)return;
            $s['write_trial_until']=now()->addMinutes(5)->timestamp;
            Cache::forever($this->key(),$s);
        });
    }

    private function claimWriteTrial(RequestInterface $request): bool
    {
        if(strtoupper($request->getMethod())!=='PUT'||!preg_match('~/wp-json/wc/v3/orders/[0-9]+$~D',$request->getUri()->getPath()))return false;
        return Cache::lock($this->key().':lock',10)->block(3,function():bool{
            $s=$this->state();
            if($s['read_paused']||!$s['write_paused']||(int)$s['write_trial_until']<now()->timestamp)return false;
            $s['write_trial_until']=0;$s['last_write_trial']=now()->timestamp;
            Cache::forever($this->key(),$s);
            return true;
        });
    }

    public function matches(RequestInterface $request): bool
    {
        $base=parse_url((string) config('services.woocommerce.url'));
        if(!is_array($base)||empty($base['host']))return false;
        $uri=$request->getUri();
        $scheme=strtolower((string)($base['scheme']??''));
        $port=(int)($base['port']??($scheme==='https'?443:80));
        $requestPort=$uri->getPort()??($uri->getScheme()==='https'?443:80);
        return strtolower($uri->getHost())===strtolower($base['host']) && strtolower($uri->getScheme())===$scheme && $requestPort===$port
            && str_starts_with($uri->getPath(),rtrim((string)($base['path']??''),'/').'/wp-json/wc/v3/');
    }

    public function middleware(): callable
    {
        return function(callable $handler): callable {
            return function(RequestInterface $request,array $options) use($handler) {
                if(!ApiProtection::enforced()||!$this->matches($request))return $handler($request,$options);
                $write=!in_array(strtoupper($request->getMethod()),['GET','HEAD','OPTIONS'],true);
                $state=$this->state();
                if($write&&($state['read_paused']||($state['write_paused']&&!$this->claimWriteTrial($request))))throw new WooApiCircuitOpen();
                if(!$write&&$state['read_paused']){
                    // At most one existing read request per five-minute probe window.
                    if(now()->timestamp-(int)$state['last_read_probe']<300 || !Cache::add($this->key().':read-probe',true,300))throw new WooApiCircuitOpen();
                    Cache::lock($this->key().':lock',10)->block(3,function(): void {
                        $s=$this->state();$s['last_read_probe']=now()->timestamp;Cache::forever($this->key(),$s);
                    });
                }
                return $handler($request,$options)->then(function(ResponseInterface $response) use($write){
                    $status=$response->getStatusCode();
                    $code='';
                    if($status===403 && $response->getBody()->isSeekable() && ($response->getBody()->getSize()??PHP_INT_MAX)<65536){
                        $body=$response->getBody();$pos=$body->tell();$body->rewind();
                        $parsed=json_decode($body->getContents(),true);$body->seek($pos);
                        $code=is_array($parsed)?(string)($parsed['code']??''):'';
                    }
                    if ($status<200 || $status>=300 || str_contains(strtolower($response->getHeaderLine('Content-Type')), 'json')) {
                        $this->observe($write,$status,$code);
                    }
                    return $response;
                });
            };
        };
    }
}
