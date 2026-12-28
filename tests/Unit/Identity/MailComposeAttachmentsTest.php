<?php

namespace Tests\Unit\Identity;

use App\Modules\Identity\Application\MailComposeAttachments;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class MailComposeAttachmentsTest extends TestCase
{
    private function valid(): array
    {
        $cid='byl-'.str_repeat('a',32).'@inline.local';
        $png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+iV1sAAAAASUVORK5CYII=';
        return [[['name'=>'pixel.png','data'=>$png,'cid'=>$cid,'mime'=>'image/png'],['name'=>'fixture.txt','data'=>'YQ==']],'<div><img src="cid:'.$cid.'"></div>'];
    }
    public function test_attachment_contract_and_exact_inert_download():void
    {
        [$items,$html]=$this->valid();
        $this->assertSame($items,MailComposeAttachments::validated($items,$html));
        $this->assertSame([],MailComposeAttachments::validated([]));
        $response=MailComposeAttachments::downloadResponse($items[1]);
        $this->assertSame('a',$response->getContent());
        $this->assertSame('application/octet-stream',$response->headers->get('Content-Type'));
        $this->assertSame('nosniff',$response->headers->get('X-Content-Type-Options'));
    }
    public function test_invalid_attachment_pre_admission_rejection():void
    {
        [$items,$html]=$this->valid();
        $cases=[
            [[], $html],
            [$items,$html.$html],
            [[$items[0],$items[0]],$html],
            [[array_replace($items[0],['mime'=>'image/svg+xml'])],$html],
            [[array_replace($items[0],['data'=>'YQ=='])],$html],
            [[array_replace($items[1],['name'=>'../file.txt'])],null],
            [[array_replace($items[1],['name'=>"bad\nfile.txt"])],null],
            [[array_replace($items[1],['name'=>'bad\\file.txt'])],null],
            [[array_replace($items[1],['data'=>'YQ== '])],null],
            [array_fill(0,9,$items[1]),null],
            [[$items[0],['name'=>'big.bin','data'=>base64_encode(str_repeat('x',5*1024*1024))]],$html],
        ];
        foreach($cases as [$bad,$body]){
            try{MailComposeAttachments::validated($bad,$body);$this->fail('unsafe attachment admitted');}
            catch(HttpException $e){$this->assertSame(422,$e->getStatusCode());}
        }
    }
}
