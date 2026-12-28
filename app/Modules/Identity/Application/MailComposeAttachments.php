<?php

namespace App\Modules\Identity\Application;

/** Pre-admission bounded attachment contract for the two dedicated, signed send paths.
 * The worker remains authoritative for full HTML/MIME validation.
 */
final class MailComposeAttachments
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_ITEMS = 8;

    public static function validated(mixed $items, ?string $html = null): array
    {
        abort_unless(is_array($items) && array_is_list($items) && count($items) <= self::MAX_ITEMS, 422, '附件最多 8 件');
        $total = 0;
        $ids = [];
        foreach ($items as $item) {
            abort_unless(is_array($item) && ! array_diff(array_keys($item), ['name','data','cid','mime'])
                && is_string($item['name'] ?? null) && trim($item['name']) !== '' && mb_strlen($item['name']) <= 200
                && preg_match('~[[:cntrl:]/\\\\]~u', $item['name']) === 0 && ! in_array($item['name'], ['.','..'], true)
                && is_string($item['data'] ?? null) && strlen($item['data']) <= 6990512, 422, '附件格式不正确');
            $raw = base64_decode($item['data'], true);
            abort_unless($raw !== false && base64_encode($raw) === $item['data'], 422, '附件编码不正确');
            $total += strlen($raw);
            abort_unless($total <= self::MAX_BYTES, 422, '附件与正文图片合计最多 5 MB');
            if (array_key_exists('cid', $item) || array_key_exists('mime', $item)) {
                $cid = $item['cid'] ?? null;
                $mime = $item['mime'] ?? null;
                $magic = ['image/png'=>"\x89PNG\r\n\x1a\n", 'image/jpeg'=>"\xff\xd8\xff", 'image/gif'=>'GIF8'];
                abort_unless(is_string($cid) && preg_match('/^byl-[a-f0-9]{32}@inline\.local$/D', $cid)
                    && ! isset($ids[$cid]) && is_string($mime) && isset($magic[$mime])
                    && str_starts_with($raw,$magic[$mime]), 422,'正文图片内容或标识不正确');
                $ids[$cid] = true;
            }
        }
        preg_match_all('~<img\b[^>]*\bsrc\s*=\s*"cid:(byl-[a-f0-9]{32}@inline\.local)"[^>]*>~i', $html ?? '', $matches);
        $refs = $matches[1] ?? [];
        abort_unless(count($refs) === count($ids) && count(array_unique($refs)) === count($refs)
            && ! array_diff($refs, array_keys($ids)), 422, '正文图片缺失或重复，请重新粘贴');
        return $items;
    }

    /** Metadata only; accepted exact-job details never return bytes in the list. */
    public static function parts(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items)>8) return [];
        $out=[];$total=0;
        foreach($items as $item){
            if (!is_array($item) || !is_int($item['part']??null) || $item['part']<1 || $item['part']>8
                || isset($out[$item['part']]) || !is_string($item['name']??null) || mb_strlen($item['name'])>200
                || !is_int($item['size']??null) || $item['size']<0 || $item['size']>self::MAX_BYTES
                || !is_bool($item['inline']??null)) return [];
            $total+=$item['size'];if($total>self::MAX_BYTES)return [];
            $out[$item['part']]=['part'=>$item['part'],'name'=>$item['name'],'size'=>$item['size'],'inline'=>$item['inline']];
        }
        return array_values($out);
    }

    /** Exact accepted-job attachment, always downloaded as an inert file. */
    public static function downloadResponse(array $data): \Symfony\Component\HttpFoundation\Response
    {
        $encoded=$data['data']??null;
        $bytes=is_string($encoded)&&strlen($encoded)<=6990512?base64_decode($encoded,true):false;
        abort_if($bytes===false||strlen($bytes)>self::MAX_BYTES,502);
        $name=preg_replace('~[[:cntrl:]/\\\\]~u','_', (string)($data['name']??'attachment.bin')) ?: 'attachment.bin';
        return response($bytes,200,[
            'Content-Type'=>'application/octet-stream',
            'Content-Disposition'=>\Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition('attachment',$name,'attachment.bin'),
            'Cache-Control'=>'no-store, private','X-Content-Type-Options'=>'nosniff',
        ]);
    }
}
