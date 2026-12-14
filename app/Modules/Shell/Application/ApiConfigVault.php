<?php

namespace App\Modules\Shell\Application;

use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * Environment-local encrypted API configuration. The source database, uploaded
 * backup and deployed release cannot replace this file via application paths.
 * Host/root administrators remain outside the application trust boundary.
 */
final class ApiConfigVault
{
    private function path(string $path): string
    {
        $dir=realpath(dirname($path));
        if($path===''||$dir===false||!is_dir($dir)||is_link(dirname($path))||is_link($path)
            ||basename($path)!=='api-protection.enc') throw new RuntimeException('API vault path invalid.');
        $actual=$dir.DIRECTORY_SEPARATOR.basename($path);
        foreach([base_path(),storage_path(),public_path(),(string)config('backup.local.directory')] as $root){
            $r=realpath($root);
            if($r!==false&&($dir===$r||str_starts_with($dir,$r.DIRECTORY_SEPARATOR)))throw new RuntimeException('API vault must be outside release and backup paths.');
        }
        // Formal Windows ACL qualification is a separate deployment gate.
        if(PHP_OS_FAMILY!=='Windows' && ((fileperms($dir)&0077)!==0 || (is_file($actual)&&(fileperms($actual)&0077)!==0)))throw new RuntimeException('API vault permissions invalid.');
        return $actual;
    }

    private function binding(string $path): string
    {
        return hash('sha256',$path.'|'.app()->environment().'|'.config('app.url'));
    }

    private function read(string $path): array
    {
        if(!is_file($path)||filesize($path)>1048576)throw new RuntimeException('API vault unavailable.');
        $raw=file_get_contents($path);
        $data=json_decode(Crypt::decryptString((string)$raw),true,flags:JSON_THROW_ON_ERROR);
        if(!is_array($data)||($data['version']??null)!==1||!hash_equals($this->binding($path),(string)($data['binding']??''))
            ||!is_array($data['config']??null)||array_diff(array_keys($data['config']),ApiInventory::sealedPaths())!==[])throw new RuntimeException('API vault identity or inventory invalid.');
        return $data;
    }

    /** Optional extension stored outside the legacy config map, so prior releases can still read/rotate it. */
    private function validWordPressRest(mixed $values): bool
    {
        if (!is_array($values) || count($values)!==count(ApiInventory::environmentFields('wordpress-rest'))
            || array_diff(array_keys($values),ApiInventory::environmentFields('wordpress-rest'))!==[]) return false;
        foreach ($values as $value) {
            if (!is_string($value)||trim($value)===''||strlen($value)>4096) return false;
        }
        return $values['blog_publishing.native_url']==='https://www.beyourlover.com'
            && $values['blog_publishing.author_id']==='7' && $values['blog_publishing.driver']==='native'
            && in_array($values['blog_publishing.native_allow_admin'],['0','1'],true)
            && ($values['blog_publishing.native_allow_admin']!=='1'||strcasecmp($values['blog_publishing.native_username'],'Andy')===0);
    }

    private function exclusive(string $path,callable $fn): mixed
    {
        $lock=$path.'.lock';
        if(is_link($lock))throw new RuntimeException('API vault lock invalid.');
        $fp=fopen($lock,'c');
        if($fp===false)throw new RuntimeException('API vault lock unavailable.');
        chmod($lock,0600);
        try{
            if(!flock($fp,LOCK_EX))throw new RuntimeException('API vault lock failed.');
            return $fn();
        }finally{flock($fp,LOCK_UN);fclose($fp);}
    }

    private function persist(string $path,array $data): void
    {
        $tmp=tempnam(dirname($path),'.api-vault-');
        if($tmp===false)throw new RuntimeException('API vault staging failed.');
        try{
            chmod($tmp,0600);
            $cipher=Crypt::encryptString(json_encode($data,JSON_THROW_ON_ERROR));
            if(file_put_contents($tmp,$cipher,LOCK_EX)!==strlen($cipher)||!rename($tmp,$path))throw new RuntimeException('API vault save failed.');
            chmod($path,0600);
            $this->read($path);
        }finally{if(is_file($tmp))unlink($tmp);}
    }

    /** Initial seal copies existing runtime values exactly; it cannot overwrite an existing vault. */
    public function seal(string $requestedPath): void
    {
        $path=$this->path($requestedPath);
        $this->exclusive($path,function() use($path):void{
            if(file_exists($path))throw new RuntimeException('API vault already exists.');
            $values=[];
            foreach(ApiInventory::sealedPaths() as $key)$values[$key]=config($key);
            $this->persist($path,['version'=>1,'binding'=>$this->binding($path),'config'=>$values,'unlock_hash'=>null]);
        });
    }

    public function apply(): void
    {
        $requested=(string)config('api_protection.vault_path');
        if($requested==='')return;
        try{
            $data=$this->read($this->path($requested));
            $values=array_fill_keys(ApiInventory::sealedPaths(),null);
            config(array_replace($values,$data['config']));
            // Never inherit a native credential from .env when a sealed vault is active.
            foreach (ApiInventory::environmentFields('wordpress-rest') as $key) config([$key=>null]);
            if ($this->validWordPressRest($data['wordpress_rest']??null)) config($data['wordpress_rest']);
            config(['api_protection.vault_status'=>'ready']);
        }catch(\Throwable){
            // Do not fall back to credentials supplied by a restored DB or new release.
            foreach(ApiInventory::sealedPaths() as $key)config([$key=>null]);
            foreach(ApiInventory::environmentFields('wordpress-rest') as $key)config([$key=>null]);
            config(['api_protection.vault_status'=>'unavailable']);
        }
    }

    public function unlockHash(): ?string
    {
        $requested=(string)config('api_protection.vault_path');
        if($requested==='')return null;
        try{return $this->read($this->path($requested))['unlock_hash']??null;}catch(\Throwable){return null;}
    }

    public function initializeUnlockHash(string $hash): void
    {
        $path=$this->path((string)config('api_protection.vault_path'));
        $this->exclusive($path,function() use($path,$hash):void{
            $data=$this->read($path);
            if(filled($data['unlock_hash']??null))throw new RuntimeException('Owner unlock already initialized.');
            $data['unlock_hash']=$hash;
            $this->persist($path,$data);
        });
    }

    public function rotate(\Illuminate\Http\Request $request,string $scope,array $values): void
    {
        app(ApiProtection::class)->consume($request,$scope);
        $allowed=ApiInventory::environmentFields($scope);
        if($allowed===[]||$values===[]||array_diff(array_keys($values),$allowed)!==[])throw new RuntimeException('API vault field denied.');
        foreach($values as $value){if(!is_string($value)||trim($value)===''||strlen($value)>4096)throw new RuntimeException('API vault credential invalid.');}
        if ($scope==='wordpress-rest'&&!$this->validWordPressRest($values)) throw new RuntimeException('WordPress REST identity or credential set invalid.');
        if($scope==='woo'&&count($values)!==2)throw new RuntimeException('Woo key and secret must rotate together.');
        $path=$this->path((string)config('api_protection.vault_path'));
        $this->exclusive($path,function() use($path,$values,$scope):void{
            $data=$this->read($path);
            if ($scope==='wordpress-rest') {
                $data['wordpress_rest']=$values;
            } else {
                foreach($values as $key=>$value)$data['config'][$key]=$value;
                ksort($data['config'],SORT_STRING);
            }
            $this->persist($path,$data);
        });
        $this->apply();
    }
}
