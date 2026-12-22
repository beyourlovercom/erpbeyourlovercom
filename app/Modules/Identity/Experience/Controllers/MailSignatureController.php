<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Application\MailSignatureService;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class MailSignatureController
{
    public function __construct(private readonly MailSignatureService $signatures) {}

    private function actor(Request $request):User
    {
        $user=$request->user();
        abort_unless($user instanceof User&&$user->is_active&&!DealerAccountAccess::external($user),403);
        return $user;
    }

    private function json(array $data,int $status=200):JsonResponse
    {
        return response()->json($data,$status)->header('Cache-Control','private, no-store')->header('X-Content-Type-Options','nosniff');
    }

    public function index(Request $request):JsonResponse
    {
        return $this->json(['signatures'=>$this->signatures->list($this->actor($request))]);
    }

    public function current(Request $request,string $mailbox):JsonResponse
    {
        return $this->json($this->signatures->current($this->actor($request),$mailbox));
    }

    public function preview(Request $request,string $key):JsonResponse
    {
        $actor=$this->actor($request);
        $data=$request->validate(['html'=>['present','nullable','string','max:32000'],'text'=>['present','nullable','string','max:8000']]);
        try{return $this->json($this->signatures->preview($actor,$key,$data['html']??'',$data['text']??''));}
        catch(InvalidArgumentException $e){return $this->json(['message'=>$e->getMessage()],422);}
    }

    public function save(Request $request,string $key):JsonResponse
    {
        $actor=$this->actor($request);
        $data=$request->validate(['html'=>['present','nullable','string','max:32000'],'text'=>['present','nullable','string','max:8000'],'revision'=>['required','string','regex:/^[a-f0-9]{64}$/D']]);
        try{return $this->json($this->signatures->save($actor,$key,$data['html']??'',$data['text']??'',$data['revision']));}
        catch(InvalidArgumentException $e){return $this->json(['message'=>$e->getMessage()],422);}
    }
}
