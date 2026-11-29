<?php

namespace App\Modules\Kol\Application\Email;

use App\Modules\Kol\Application\Contracts\WelcomeMailTransport;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class WelcomeMailCenter
{
    public const TYPE = 'kol_welcome';

    public static function active(): bool
    {
        return (bool) config('kol.email_center.enabled', false);
    }

    public function settings(): array
    {
        $row = DB::table('kol_email_settings')->where('type', self::TYPE)->first();
        if (! $row) {
            return WelcomeTemplate::defaults();
        }

        return ['enabled' => (bool) $row->enabled, 'delay_minutes' => (int) $row->delay_minutes, 'subject' => $row->subject, 'body' => $row->body];
    }

    public function save(array $data, int $actor): void
    {
        $data = WelcomeTemplate::validate($data);
        DB::table('kol_email_settings')->upsert([['type' => self::TYPE, ...$data, 'updated_by' => $actor, 'created_at' => now(), 'updated_at' => now()]], ['type'], ['enabled', 'delay_minutes', 'subject', 'body', 'updated_by', 'updated_at']);
    }

    private function crypt(): Encrypter
    {
        $key = base64_decode((string) config('kol.email_center.key', ''), true);
        if (! is_string($key) || strlen($key) !== 32) {
            throw new RuntimeException('WELCOME_SECRET_KEY_UNAVAILABLE');
        }

        return new Encrypter($key, 'aes-256-gcm');
    }

    private function cache()
    {
        return Cache::store((string) config('kol.email_center.secret_store', 'redis'));
    }

    private function key(string $id): string
    {
        return 'kol-email-secret:v1:'.$id;
    }

    public function assertReady(): void
    {
        $this->crypt();
        if (app()->environment('production') && config('kol.email_center.secret_store') !== 'redis') {
            throw new RuntimeException('WELCOME_SECRET_STORE_UNAVAILABLE');
        }
        // Prove read/write/expiry without any credential before external provisioning.
        $k = 'kol-email-probe:'.Str::uuid();
        if (! $this->cache()->put($k, '1', 60) || $this->cache()->get($k) !== '1') {
            throw new RuntimeException('WELCOME_SECRET_STORE_UNAVAILABLE');
        }
        $this->cache()->forget($k);
        WelcomeTemplate::validate($this->settings());
    }

    public function enqueue(Model $kol, Model $account, Model $coupon, #[\SensitiveParameter] string $password): string
    {
        $settings = $this->settings();
        $id = (string) Str::uuid();
        $recipient = strtolower(trim((string) $kol->contact_email));
        $valid = $account->provisioning_status === 'active' && $coupon->provisioning_status === 'active'
            && $account->provider_status === 'active' && (int) $account->affiliate_id > 0 && (int) $coupon->coupon_id > 0
            && (int) $account->kol_id === (int) $kol->getKey() && (int) $coupon->kol_id === (int) $kol->getKey()
            && (int) $coupon->affiliate_id === (int) $account->affiliate_id && $account->connection_key === $coupon->connection_key
            && $recipient !== '' && filter_var($recipient, FILTER_VALIDATE_EMAIL) && strtolower((string) $account->wordpress_user_email) === $recipient
            && $coupon->discount_type === 'percent' && (float) $coupon->amount === 20.0 && trim((string) $coupon->code) !== '';
        $status = $valid ? ($settings['enabled'] ? 'pending' : 'cancelled') : 'needs_review';
        $result = $valid ? ($settings['enabled'] ? null : 'AUTO_DISABLED') : 'IDENTITY_NOT_VERIFIED';
        $time = now();
        // Unique identity protects repeated enrollment. No password, ciphertext or rendered mail in SQL.
        $inserted = DB::table('kol_email_tasks')->insertOrIgnore([
            'id' => $id, 'type' => self::TYPE, 'kol_id' => $kol->getKey(), 'connection_key' => $account->connection_key,
            'affiliate_id' => $account->affiliate_id, 'coupon_id' => $coupon->coupon_id, 'coupon_code' => $coupon->code, 'recipient' => $recipient,
            'subject' => $settings['subject'], 'body' => $settings['body'], 'status' => $status === 'pending' ? 'preparing' : $status, 'result_code' => $result,
            'due_at' => $time->copy()->addMinutes($settings['delay_minutes']), 'expires_at' => $time->copy()->addMinutes(230), 'created_at' => $time, 'updated_at' => $time,
        ]);
        if (! $inserted) {
            return 'existing';
        }
        if ($status !== 'pending') {
            return $status;
        }
        try {
            if (! $this->cache()->put($this->key($id), $this->crypt()->encryptString($password), $time->copy()->addMinutes(230))) {
                throw new RuntimeException('WELCOME_SECRET_STORE_UNAVAILABLE');
            }
            if (! DB::table('kol_email_tasks')->where('id', $id)->where('status', 'preparing')->update(['status' => 'pending', 'updated_at' => now()])) {
                throw new RuntimeException('WELCOME_TASK_NOT_PREPARING');
            }

            return 'pending';
        } catch (Throwable) {
            try {
                $this->cache()->forget($this->key($id));
            } catch (Throwable) {
            }
            DB::table('kol_email_tasks')->where('id', $id)->where('status', 'preparing')->update(['status' => 'needs_review', 'result_code' => 'SECRET_STAGING_FAILED', 'updated_at' => now()]);

            return 'needs_review';
        }
    }

    /** Safe, scoped metadata only: never return the stored template or credentials. */
    public function recordsForKol(int $kolId): array
    {
        if (! Schema::hasTable('kol_email_tasks')) {
            return [];
        }
        $time = static fn ($value) => $value ? Carbon::parse($value, config('app.timezone'))->toIso8601String() : null;

        return DB::table('kol_email_tasks as t')
            ->leftJoin('users as u', 'u.id', '=', 't.cancelled_by')
            ->where('t.kol_id', $kolId)
            ->orderByDesc('t.created_at')
            ->get(['t.id', 't.type', 't.recipient', 't.subject', 't.status', 't.result_code', 't.created_at', 't.due_at', 't.claimed_at', 't.sent_at', 't.updated_at', 't.cancelled_by', 'u.name as cancelled_by_name'])
            ->map(function ($t) use ($time) {
                return [
                    'id' => $t->id, 'type_label' => $t->type === self::TYPE ? '网红欢迎邮件' : '邮件',
                    'recipient' => $t->recipient, 'subject' => $t->subject, 'status' => $t->status,
                    'status_label' => match ($t->status) {
                        'preparing' => '准备中','pending' => '待发送','sending' => '发送中',
                        'sent' => $t->result_code === 'MAIL_RECEIPT_VERIFIED' ? '已确认收件' : '已发送（SMTP 已接受）',
                        'needs_review' => '发送待核查','cancelled' => '已取消',default => '状态待核查',
                    },
                    'result_label' => match ($t->result_code) {
                        'MAIL_RECEIPT_VERIFIED' => '实际收件核实','MAIL_ACCEPTED' => 'SMTP 已接受',
                        'PROVIDER_NEEDS_REVIEW' => '官网未确认发送','RECEIPT_IDENTITY_MISMATCH' => '回执身份不一致',
                        'IDENTITY_CHANGED' => '网红或优惠码信息已变更','SECRET_MISSING' => '临时凭据已失效',
                        'SECRET_ERASE_FAILED' => '临时凭据清理未确认','SECRET_STAGING_FAILED' => '临时凭据保存失败',
                        'EXPIRED_OR_UNCERTAIN' => '任务过期或发送待核查','SEND_UNCERTAIN' => '发送结果未确认，禁止自动重发',
                        'IDENTITY_NOT_VERIFIED' => '账号身份未核实','AUTO_DISABLED' => '自动发送已关闭',
                        'CANCELLED' => '人工取消',null => null,default => '发送结果待核查',
                    },
                    'actor' => $t->cancelled_by !== null ? ($t->cancelled_by_name ?: '未知账号（ID：'.$t->cancelled_by.'）') : ($t->result_code === 'MAIL_RECEIPT_VERIFIED' ? '人工核实（执行账号未确认）' : '系统自动执行'),
                    'time' => $time($t->sent_at ?? ($t->status === 'pending' ? $t->created_at : ($t->status === 'sending' ? $t->claimed_at : $t->updated_at))),
                    'due_at' => $time($t->due_at),
                ];
            })->all();
    }

    public function cancel(string $id, int $actor): bool
    {
        $updated = DB::table('kol_email_tasks')->where('id', $id)->where('status', 'pending')->update(['status' => 'cancelled', 'cancelled_by' => $actor, 'result_code' => 'CANCELLED', 'updated_at' => now()]);
        if ($updated) {
            try {
                $this->cache()->forget($this->key($id));
            } catch (Throwable) {
            }
        }

        return (bool) $updated;
    }

    public function drain(WelcomeMailTransport $transport): array
    {
        $stats = ['sent' => 0, 'needs_review' => 0];
        if (! self::active()) {
            return $stats;
        }
        $stale = DB::table('kol_email_tasks')->where(function ($q) {
            $q->where(fn ($q) => $q->whereIn('status', ['pending', 'preparing'])->where('expires_at', '<=', now()))
                ->orWhere(fn ($q) => $q->where('status', 'sending')->where('claimed_at', '<=', now()->subMinutes(15)))
                ->orWhere(fn ($q) => $q->where('status', 'preparing')->where('created_at', '<=', now()->subMinutes(10)));
        })->get(['id', 'status']);
        foreach ($stale as $task) {
            if (DB::table('kol_email_tasks')->where('id', $task->id)->where('status', $task->status)->update(['status' => 'needs_review', 'result_code' => 'EXPIRED_OR_UNCERTAIN', 'updated_at' => now()])) {
                try {
                    $this->cache()->forget($this->key($task->id));
                } catch (Throwable) {
                }
                $stats['needs_review']++;
            }
        }
        if (! $this->settings()['enabled']) {
            return $stats;
        }
        $tasks = DB::table('kol_email_tasks')->where('status', 'pending')->where('due_at', '<=', now())->where('expires_at', '>', now())->orderBy('due_at')->limit(30)->get();
        foreach ($tasks as $task) {
            if (! DB::table('kol_email_tasks')->where('id', $task->id)->where('status', 'pending')->where('expires_at', '>', now())->update(['status' => 'sending', 'claimed_at' => now(), 'updated_at' => now()])) {
                continue;
            }
            $status = 'needs_review';
            $code = 'SEND_UNCERTAIN';
            try {
                $secret = $this->cache()->get($this->key($task->id));
                if (! is_string($secret) || $secret === '') {
                    throw new RuntimeException('SECRET_MISSING');
                }
                $password = $this->crypt()->decryptString($secret);
                // Erase before the only outbound attempt. A crash/timeout cannot trigger retry.
                if (! $this->cache()->forget($this->key($task->id))) {
                    throw new RuntimeException('SECRET_ERASE_FAILED');
                }
                $payload = ['erp_kol_id' => (int) $task->kol_id, 'affiliate_id' => (int) $task->affiliate_id, 'coupon_id' => (int) $task->coupon_id,
                    'coupon_code' => $task->coupon_code, 'recipient' => $task->recipient, 'subject' => $task->subject, 'body' => $task->body, 'initial_password' => $password];
                // Do not send stale contact/ownership if ERP has changed during the delay.
                $kol = DB::table('kols')->where('id', $task->kol_id)->first(['contact_email']);
                $account = DB::table('kol_affiliate_accounts')->where('kol_id', $task->kol_id)->where('connection_key', $task->connection_key)->where('affiliate_id', $task->affiliate_id)->where('provider_status', 'active')->where('provisioning_status', 'active')->first();
                $coupon = DB::table('kol_affiliate_coupons')->where('kol_id', $task->kol_id)->where('connection_key', $task->connection_key)->where('affiliate_id', $task->affiliate_id)->where('coupon_id', $task->coupon_id)->where('provisioning_status', 'active')->first();
                if (! $kol || ! $account || ! $coupon || strtolower(trim((string) $kol->contact_email)) !== $task->recipient || strtolower((string) $account->wordpress_user_email) !== $task->recipient || strcasecmp((string) $coupon->code, $task->coupon_code) !== 0 || $coupon->discount_type !== 'percent' || (float) $coupon->amount !== 20.0) {
                    throw new RuntimeException('IDENTITY_CHANGED');
                }
                $r = $transport->sendQueuedWelcome($payload, $task->id);
                if ($r->ok && $r->connectionKey === $task->connection_key && (int) ($r->data['affiliate_id'] ?? 0) === (int) $task->affiliate_id && (int) ($r->data['coupon_id'] ?? 0) === (int) $task->coupon_id && ($r->data['welcome_status'] ?? null) === 'mail_accepted') {
                    $status = 'sent';
                    $code = 'MAIL_ACCEPTED';
                } elseif ($r->ok && $r->connectionKey === $task->connection_key && (int) ($r->data['affiliate_id'] ?? 0) === (int) $task->affiliate_id && (int) ($r->data['coupon_id'] ?? 0) === (int) $task->coupon_id) {
                    $code = 'PROVIDER_NEEDS_REVIEW';
                } else {
                    $code = 'RECEIPT_IDENTITY_MISMATCH';
                }
            } catch (Throwable $exception) {
                // Only fixed internal codes, never exception payloads or credentials.
                if (in_array($exception->getMessage(), ['SECRET_MISSING', 'SECRET_ERASE_FAILED', 'IDENTITY_CHANGED'], true)) {
                    $code = $exception->getMessage();
                }
            } finally {
                unset($secret,$password,$payload,$r);
                try {
                    $this->cache()->forget($this->key($task->id));
                } catch (Throwable) {
                }
            }
            $updated = DB::table('kol_email_tasks')->where('id', $task->id)->where('status', 'sending')->update(['status' => $status, 'result_code' => $code, 'sent_at' => $status === 'sent' ? now() : null, 'updated_at' => now()]);
            if ($updated) {
                $stats[$status]++;
            }
        }

        return $stats;
    }
}
