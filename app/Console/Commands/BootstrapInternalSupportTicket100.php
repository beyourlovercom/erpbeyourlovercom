<?php

namespace App\Console\Commands;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class BootstrapInternalSupportTicket100 extends Command
{
    protected $signature = 'ticket-os:bootstrap-internal-100 {--vita-id=} {--andy-id=} {--commit}';

    protected $description = 'Record only the owner-authorized ERP Blog upload case as public support ticket #100';

    public function handle(AuditRecorder $audit): int
    {
        if (!$this->option('commit')) {
            $this->error('Refusing write without explicit --commit.');
            return self::FAILURE;
        }
        $vita = $this->requireUser('vita-id', 'Vita');
        $andy = $this->requireUser('andy-id', 'Andy');
        if (!$vita || !$andy || $vita->id === $andy->id) {
            $this->error('Provide the active ERP account IDs whose stored names match Vita and Andy.');
            return self::FAILURE;
        }

        $ticket = DB::transaction(function () use ($audit, $vita, $andy): SupportTicket {
            // Compare-and-set is the first write; existing ownership is checked even on a retry.
            $advanced = DB::table('support_ticket_number_sequences')->where('scope', 'public')
                ->where('last_number', 99)->update(['last_number' => 100]);
            if ($advanced !== 1) {
                $existing = SupportTicket::query()->where('public_ticket_number', 100)
                    ->where('source_provider', 'erp-internal-bootstrap')->where('external_ticket_id', 'blog-upload-title-100')
                    ->where('requester_name', $vita->name)->where('assigned_user_id', $andy->id)->first();
                if (!$existing) throw new \RuntimeException('Public number #100 already advanced without the authorized case; refusing write.');
                return $existing;
            }

            $now = now();
            $ticket = new SupportTicket([
                'customer_id' => null, 'subject' => 'ERP 博客上传与标题识别异常',
                'description' => 'Vita 反馈：ERP 博客上传时未能识别文章标题。Andy 已处理。内部工单，不关联客户或订单。',
                'requester_name' => $vita->name, 'assigned_user_id' => $andy->id,
                'source_type' => 'manual', 'source_provider' => 'erp-internal-bootstrap',
                'external_ticket_id' => 'blog-upload-title-100',
                'status' => 'resolved', 'priority' => 'normal',
                'opened_at' => $now, 'status_updated_at' => $now, 'resolved_at' => $now, 'last_activity_at' => $now,
            ]);
            $ticket->public_ticket_number = 100;
            $ticket->save();
            $audit->record(AuditActor::system(AuditSource::InternalSystem), 'support_ticket.created', SupportTicket::class,
                $ticket->id, before: null, after: ['public_ticket_number' => 100, 'reporter_id' => $vita->id,
                    'resolver_id' => $andy->id, 'status' => 'resolved', 'customer_id' => null], reason: 'support_ticket.owner_authorized_internal_100');
            return $ticket;
        }, 5);
        $this->info('Recorded public ticket #100 with internal ID '.$ticket->id.'.');
        return self::SUCCESS;
    }

    private function requireUser(string $option, string $name): ?User
    {
        $id = (string) $this->option($option);
        if (!ctype_digit($id) || (int) $id < 1) return null;
        $user = User::query()->where('is_active', true)->find((int) $id);
        return $user && strcasecmp(trim($user->name), $name) === 0 ? $user : null;
    }
}
