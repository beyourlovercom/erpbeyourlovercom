<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Application\MailCenterSettingsGateway;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Shell\Application\UserUiPreferenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Private, explicitly saved recipients; never harvest mail or grant sending rights. */
final class MailContactsController
{
    public const NAMESPACE = 'mail.contacts.v1';

    public function __construct(
        private readonly UserUiPreferenceService $preferences,
        private readonly MailCenterSettingsGateway $gateway,
    ) {}

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->is_active && ! DealerAccountAccess::external($actor), 403);
        $greta = GretaAliasController::class;
        $allowed = $this->gateway->workspaceEnabled($actor)
            || (class_exists($greta) && app($greta)->composeEnabled($request));
        abort_unless($allowed, 403);
        return $actor;
    }

    private function contacts(User $actor): array
    {
        $stored = $this->preferences->get($actor, self::NAMESPACE);
        if ($stored === null) return [];
        abort_unless(is_string($stored['sealed'] ?? null), 503);
        try {
            $contacts = json_decode(Crypt::decryptString($stored['sealed']), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(503);
        }
        abort_unless(is_array($contacts) && array_is_list($contacts) && count($contacts) <= 50, 503);
        foreach ($contacts as $contact) {
            abort_unless(is_array($contact) && is_string($contact['email'] ?? null) && is_string($contact['name'] ?? null), 503);
        }
        return $contacts;
    }

    private function revision(User $actor, array $contacts): string
    {
        return $this->preferences->revision($actor, self::NAMESPACE, $contacts);
    }

    private function json(User $actor, array $contacts): JsonResponse
    {
        return response()->json(['contacts'=>$contacts, 'revision'=>$this->revision($actor,$contacts)])
            ->header('Cache-Control','private, no-store')->header('X-Content-Type-Options','nosniff');
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        return $this->json($actor, $this->contacts($actor));
    }

    public function save(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'contacts'=>['present','array','list','max:50'],
            'contacts.*'=>['required','array:name,email'],
            'contacts.*.email'=>['required','string','email:rfc','max:254'],
            'contacts.*.name'=>['nullable','string','max:80','not_regex:/[\x00-\x1F\x7F]/u'],
            'revision'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
        ]);
        $contacts = [];
        $seen = [];
        foreach ($data['contacts'] as $contact) {
            $email = trim($contact['email']);
            $key = mb_strtolower($email);
            if (isset($seen[$key])) throw ValidationException::withMessages(['contacts'=>'该邮箱已存在，请编辑原联系人。']);
            $seen[$key] = true;
            $contacts[] = ['name'=>trim($contact['name'] ?? ''), 'email'=>$email];
        }
        return DB::transaction(function () use ($actor,$contacts,$data) {
            User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals($this->revision($actor,$this->contacts($actor)), $data['revision']), 409, '联系人已在其他窗口修改，请刷新。');
            $this->preferences->put($actor,self::NAMESPACE,[
                'sealed'=>Crypt::encryptString(json_encode($contacts,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),
            ]);
            return $this->json($actor,$contacts);
        },3);
    }
}
