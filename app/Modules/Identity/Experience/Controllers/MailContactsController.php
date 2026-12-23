<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Application\MailCenterSettingsGateway;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Shared, explicitly saved business recipients; never harvest mail or grant sending rights. */
final class MailContactsController
{
    public const MAX_CONTACTS = 200;
    private const TABLE = 'mail_shared_contacts';

    public function __construct(
        private readonly MailCenterSettingsGateway $gateway,
    ) {}

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->is_active && ! DealerAccountAccess::external($actor), 403);
        $greta = GretaAliasController::class;
        $allowed = $this->gateway->workspaceEnabled($actor)
            || $this->gateway->adminSupportWorkspaceEnabled($actor)
            || (class_exists($greta) && app($greta)->composeEnabled($request));
        abort_unless($allowed, 403);
        return $actor;
    }

    private function row(bool $lock = false): object
    {
        $query = DB::table(self::TABLE)->where('id', 1);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row !== null, 503);
        return $row;
    }

    private function contacts(object $row): array
    {
        if ($row->sealed === null) return [];
        try {
            $contacts = json_decode(Crypt::decryptString($row->sealed), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(503);
        }
        abort_unless(is_array($contacts) && array_is_list($contacts) && count($contacts) <= self::MAX_CONTACTS, 503);
        foreach ($contacts as $contact) {
            abort_unless(is_array($contact) && is_string($contact['email'] ?? null) && is_string($contact['name'] ?? null), 503);
        }
        return $contacts;
    }

    private function json(array $contacts, string $revision): JsonResponse
    {
        return response()->json(['contacts'=>$contacts, 'revision'=>$revision])
            ->header('Cache-Control','private, no-store')->header('X-Content-Type-Options','nosniff');
    }

    public function index(Request $request): JsonResponse
    {
        $this->actor($request);
        $row = $this->row();
        return $this->json($this->contacts($row), $row->revision);
    }

    public function save(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'contacts'=>['present','array','list','max:'.self::MAX_CONTACTS],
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
            $row = $this->row(true);
            // Everyone locks the same singleton, including the first write.
            $this->contacts($row);
            abort_unless(hash_equals($row->revision, $data['revision']), 409, '共享联系人已被同事修改，请刷新。');
            $revision = bin2hex(random_bytes(32));
            DB::table(self::TABLE)->where('id', 1)->update([
                'sealed'=>Crypt::encryptString(json_encode($contacts,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),
                'revision'=>$revision,
                'updated_by'=>$actor->getKey(),
                'updated_at'=>now(),
            ]);
            return $this->json($contacts,$revision);
        },3);
    }
}
