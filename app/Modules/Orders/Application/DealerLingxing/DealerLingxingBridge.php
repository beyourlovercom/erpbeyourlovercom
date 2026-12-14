<?php

namespace App\Modules\Orders\Application\DealerLingxing;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Application\DealerWorkspaceRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DealerLingxingBridge
{
    public function __construct(private readonly LingxingAuth $auth, private readonly AuditRecorder $audit) {}

    private function company(bool $lock = false): int
    {
        abort_unless(DealerWorkspaceRegistry::requestKey() === 'cy', 403);
        $w = DealerWorkspaceRegistry::get('cy');
        $company = DB::table('companies')->where('id', $w['company_id'])->where('name', $w['name'])->whereNull('archived_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($company, 403);

        return (int) $company->id;
    }

    private function row(int $company): ?object
    {
        return DB::table('dealer_lingxing_connections')->where('company_id', $company)->first();
    }

    public function descriptor(): array
    {
        $row = $this->row($this->company());

        return ['configured' => $row !== null, 'verified_at' => $row?->verified_at, 'expires_at' => $row?->expires_at];
    }

    private function tokenValues(array $tokens): array
    {
        return [
            'access_token_encrypted' => Crypt::encryptString($tokens['access_token']),
            'refresh_token_encrypted' => Crypt::encryptString($tokens['refresh_token']),
            'expires_at' => now()->addSeconds($tokens['expires_in']),
            'verified_at' => now(),
            'updated_at' => now(),
        ];
    }

    public function configure(array $data, $actor): array
    {
        return DB::transaction(function () use ($data, $actor) {
            // Lock existing company row even for initial connection; serialize all token rotations.
            $company = $this->company(true);
            $before = $this->descriptor();
            $id = $data['app_id'];
            $secret = $data['app_secret'];
            $tokens = $this->auth->acquire($id, $secret);
            $values = [
                'app_id_encrypted' => Crypt::encryptString($id),
                'app_secret_encrypted' => Crypt::encryptString($secret),
                ...$this->tokenValues($tokens),
            ];
            if ($this->row($company)) {
                DB::table('dealer_lingxing_connections')->where('company_id', $company)->update($values);
            } else {
                DB::table('dealer_lingxing_connections')->insert(['company_id' => $company, 'created_at' => now(), ...$values]);
            }
            $after = $this->descriptor();
            $this->audit->record(AuditActor::user($actor, AuditSource::InternalSystem), 'dealer.lingxing.connection.updated', 'dealer_lingxing_connection', $company, before: $before, after: $after);

            return $after;
        });
    }

    // On-demand only. No job, scheduler, business API access or automatic order import in R1-R2.
    public function accessToken(bool $verify = false): string
    {
        return DB::transaction(function () use ($verify) {
            $company = $this->company(true);
            $row = $this->row($company);
            if (! $row) {
                throw ValidationException::withMessages(['connection' => '请先保存领星 API 凭据。']);
            }
            $expiry = Carbon::parse($row->expires_at);
            if (! $verify && $expiry->gt(now()->addMinutes(2))) {
                return Crypt::decryptString($row->access_token_encrypted);
            }
            $id = Crypt::decryptString($row->app_id_encrypted);
            if ($expiry->gt(now())) {
                // Refresh tokens are single-use; a failed/uncertain refresh is not blindly retried.
                $tokens = $this->auth->refresh($id, Crypt::decryptString($row->refresh_token_encrypted));
            } else {
                $tokens = $this->auth->acquire($id, Crypt::decryptString($row->app_secret_encrypted));
            }
            DB::table('dealer_lingxing_connections')->where('company_id', $company)->update($this->tokenValues($tokens));

            return $tokens['access_token'];
        });
    }
}
