<?php

namespace App\Modules\Identity\Application;

use Illuminate\Support\Facades\DB;

final class MailCenterReadState
{
    public const MAX_READ_IDS = 100000;

    public function readIds(string $mailbox): array
    {
        $ids = DB::table('mail_center_read_marks')->where('mailbox', $mailbox)->limit(self::MAX_READ_IDS + 1)->pluck('message')->all();
        abort_if(count($ids) > self::MAX_READ_IDS, 503, '未读索引超出当前查询上限，避免返回不完整结果。');

        return $ids;
    }

    public function readMap(string $mailbox, array $messages): array
    {
        $ids = array_values(array_filter($messages, fn ($id) => is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id)));

        return $ids ? array_fill_keys(DB::table('mail_center_read_marks')->where('mailbox', $mailbox)->whereIn('message', $ids)->pluck('message')->all(), true) : [];
    }

    public function project(string $mailbox, array $items, string $folder): array
    {
        $map = $this->readMap($mailbox, array_column($items, 'id'));

        return array_map(fn ($item) => is_array($item) && isset($item['id'])
            ? [...$item, 'unread' => ($item['folder'] ?? $folder) !== 'sent' && ! isset($map[$item['id']])]
            : $item, $items);
    }

    public function mark(string $mailbox, string $message, int $actor, bool $read): bool
    {
        return DB::transaction(function () use ($mailbox, $message, $actor, $read) {
            if ($read) {
                DB::table('mail_center_read_marks')->insertOrIgnore([
                    'mailbox' => $mailbox, 'message' => $message, 'actor_id' => $actor, 'read_at' => now(),
                ]);
            } else {
                DB::table('mail_center_read_marks')->where('mailbox', $mailbox)->where('message', $message)->delete();
            }
            app(MailCenterReadSyncIntents::class)->enqueue($mailbox, $message, $actor, $read);

            return ! DB::table('mail_center_read_marks')->where('mailbox', $mailbox)->where('message', $message)->exists();
        });
    }
}
