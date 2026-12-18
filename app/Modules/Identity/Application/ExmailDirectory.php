<?php

namespace App\Modules\Identity\Application;

/** Labels for the mail UI only. This class grants no mailbox or storage rights. */
final class ExmailDirectory
{
    private const ENTRIES = [
        'andy' => ['Andy', '行政与业务往来'],
        'hiko' => ['Hiko', '网红合作跟进'],
        'pr' => ['PR', '媒体与品牌合作'],
        'support' => ['Support', '售后与客户支持'],
        'newsletter' => ['Newsletter', '订阅邮件与回执'],
        'vita' => ['Vita', '客服邮件入口'],
        'greta' => ['Greta', '邮件入口'],
    ];

    public static function keys(): array
    {
        return array_keys(self::ENTRIES);
    }

    private static function entry(string $key): array
    {
        [$name, $description] = self::ENTRIES[$key];

        return ['key' => $key, 'name' => $name, 'address' => $key.'@beyourlover.com', 'description' => $description];
    }

    public static function project(array $mailboxes, bool $admin, bool $support): array
    {
        $cards = [];
        foreach ($mailboxes as $row) {
            $address = (string) ($row['address'] ?? '');
            if (! filter_var($address, FILTER_VALIDATE_EMAIL)) continue;
            $key = strtolower(explode('@', $address, 2)[0]);
            $known = str_ends_with(strtolower($address), '@beyourlover.com') && isset(self::ENTRIES[$key]);
            $card = $known ? self::entry($key) : ['key'=>$row['id'], 'name'=>$address, 'address'=>$address, 'description'=>'已授权邮箱'];
            $status = ! ($row['enabled'] ?? false) ? 'disabled' : (($row['authenticated'] ?? false) ? 'verified' : 'unverified');
            $cards[$card['key']] = $card + [
                'status'=>$status, 'url'=>route('mail.workspace.show', ['mailbox'=>$row['id']], false),
                'sourceKey'=>'mailbox:'.$row['id'], 'sourceLabel'=>null,
            ];
        }

        if ($support) {
            $cards['support'] = self::entry('support') + [
                'status'=>'indexed', 'url'=>'/exmail/support-triage',
                'sourceKey'=>'support-index', 'sourceLabel'=>'Support 收件索引',
            ];
        }

        if (! $admin) return array_values($cards);
        $ordered = [];
        foreach (self::keys() as $key) {
            $ordered[] = $cards[$key] ?? self::entry($key) + [
                'status'=>'unavailable', 'url'=>route('mail.entry', ['entry'=>$key], false),
                'sourceKey'=>null,
                'sourceLabel'=>$key === 'vita' && $support ? 'Support · 仅绑定员工可使用' : null,
            ];
            unset($cards[$key]);
        }

        return [...$ordered, ...array_values($cards)];
    }
}
