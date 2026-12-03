<?php

namespace App\Modules\B2b\Application;

use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

final class OriginalXlsPriceExport
{
    private function fail(): never
    {
        throw ValidationException::withMessages(['file' => 'XLS 原件包含不能原位安全修改的价格记录，保留原件，请核对模板。']);
    }

    private function u16(string $s, int $p): int
    {
        if ($p < 0 || $p + 2 > strlen($s)) {
            $this->fail();
        }

        return unpack('v', $s, $p)[1];
    }

    private function u32(string $s, int $p): int
    {
        if ($p < 0 || $p + 4 > strlen($s)) {
            $this->fail();
        }

        return unpack('V', $s, $p)[1];
    }

    /** Patch regular BIFF8 Workbook sectors only; no OLE or drawing reserialization. */
    public function write(string $source, string $target, array $updates): void
    {
        $raw = file_get_contents($source);
        if ($raw === false || strlen($raw) > 40 * 1024 * 1024 || substr($raw, 0, 8) !== hex2bin('d0cf11e0a1b11ae1') || $this->u16($raw, 26) !== 3 || $this->u16($raw, 28) !== 0xFFFE || $this->u16($raw, 30) !== 9 || strlen($raw) % 512 !== 0) {
            $this->fail();
        }
        $total = intdiv(strlen($raw), 512) - 1;
        $sector = function (int $n) use ($raw, $total): string {
            if ($n < 0 || $n >= $total) {
                $this->fail();
            }

            return substr($raw, ($n + 1) * 512, 512);
        };
        $fatCount = $this->u32($raw, 44);
        $difCount = $this->u32($raw, 72);
        if ($fatCount < 1 || $fatCount > $total || $difCount > $total) {
            $this->fail();
        }
        $fatIds = [];
        for ($i = 0; $i < 109 && count($fatIds) < $fatCount; $i++) {
            $fatIds[] = $this->u32($raw, 76 + 4 * $i);
        }
        $dif = $this->u32($raw, 68);
        $seen = [];
        for ($i = 0; $i < $difCount; $i++) {
            if (isset($seen[$dif])) {
                $this->fail();
            }
            $seen[$dif] = true;
            $d = $sector($dif);
            for ($j = 0; $j < 127 && count($fatIds) < $fatCount; $j++) {
                $fatIds[] = $this->u32($d, 4 * $j);
            }
            $dif = $this->u32($d, 508);
        }
        if (count($fatIds) !== $fatCount || count(array_unique($fatIds)) !== $fatCount) {
            $this->fail();
        }
        $fat = '';
        foreach ($fatIds as $id) {
            $fat .= $sector($id);
        }
        $chain = function (int $id) use ($fat, $total): array {
            $out = [];
            $seen = [];
            while ($id !== 0xFFFFFFFE) {
                if ($id >= $total || isset($seen[$id])) {
                    $this->fail();
                }
                $seen[$id] = true;
                $out[] = $id;
                $id = $this->u32($fat, 4 * $id);
            }

            return $out;
        };
        $directory = '';
        foreach ($chain($this->u32($raw, 48)) as $id) {
            $directory .= $sector($id);
        }
        $book = null;
        for ($p = 0; $p + 128 <= strlen($directory); $p += 128) {
            $n = $this->u16($directory, $p + 64);
            if (ord($directory[$p + 66]) !== 2 || $n < 2 || $n > 64 || $n % 2) {
                continue;
            }
            $name = mb_convert_encoding(substr($directory, $p, $n - 2), 'UTF-8', 'UTF-16LE');
            if (! in_array($name, ['Workbook', 'Book'], true)) {
                continue;
            }
            if ($book !== null || $this->u32($directory, $p + 124) !== 0) {
                $this->fail();
            }
            $book = [$this->u32($directory, $p + 116), $this->u32($directory, $p + 120)];
        }
        if (! $book || $book[1] < 4096 || $book[1] > strlen($raw)) {
            $this->fail();
        }
        $blocks = $chain($book[0]);
        if (count($blocks) !== (int) ceil($book[1] / 512)) {
            $this->fail();
        }
        $stream = '';
        foreach ($blocks as $id) {
            $stream .= $sector($id);
        }
        $stream = substr($stream, 0, $book[1]);
        $tabs = [];
        $limit = strlen($stream);
        if ($this->u16($stream, 0) !== 0x809 || $this->u16($stream, 4) !== 0x600) {
            $this->fail();
        }
        for ($p = 0; $p + 4 <= $limit; $p += 4 + $len) {
            $id = $this->u16($stream, $p);
            $len = $this->u16($stream, $p + 2);
            if ($p + 4 + $len > $limit || $id === 0x2F) {
                $this->fail();
            }
            if ($id === 0x85 && $len >= 8) {
                $at = $this->u32($stream, $p + 4);
                $n = ord($stream[$p + 10]);
                $wide = ord($stream[$p + 11]) & 1;
                if ($len < 8 + $n * ($wide ? 2 : 1)) {
                    $this->fail();
                }
                $name = substr($stream, $p + 12, $n * ($wide ? 2 : 1));
                $name = mb_convert_encoding($name, 'UTF-8', $wide ? 'UTF-16LE' : 'ISO-8859-1');
                if (isset($tabs[$name])) {
                    $this->fail();
                }
                $tabs[$name] = $at;
            }
            if ($id === 0xA) {
                break;
            }
        }
        $patches = [];
        foreach ($updates as $name => $cells) {
            $at = $tabs[$name] ?? null;
            if ($at === null || $this->u16($stream, $at) !== 0x809 || $this->u16($stream, $at + 6) !== 0x10) {
                $this->fail();
            }
            $found = [];
            $put = function (int $r, int $c, int $offset, int $bytes) use ($cells, &$found, &$patches): void {
                $key = Coordinate::stringFromColumnIndex($c + 1).($r + 1);
                if (! array_key_exists($key, $cells)) {
                    return;
                }
                $v = $cells[$key];
                if (isset($found[$key]) || ! preg_match('/^(?:0|[1-9][0-9]{0,7})\.[0-9]{2}$/D', $v)) {
                    $this->fail();
                }
                $number = (float) $v;
                if ($bytes === 8) {
                    $encoded = pack('e', $number);
                } else {
                    $cents = (int) round($number * 100);
                    if ($cents <= 0x1FFFFFFF) {
                        $encoded = pack('V', ($cents << 2) | 3);
                    } elseif ($number === floor($number) && $number <= 0x1FFFFFFF) {
                        $encoded = pack('V', ((int) $number << 2) | 2);
                    } else {
                        $this->fail();
                    }
                }
                $patches[$offset] = $encoded;
                $found[$key] = true;
            };
            for ($p = $at; $p + 4 <= $limit; $p += 4 + $len) {
                $id = $this->u16($stream, $p);
                $len = $this->u16($stream, $p + 2);
                $q = $p + 4;
                if ($q + $len > $limit) {
                    $this->fail();
                }
                if ($id === 0xA) {
                    break;
                }
                if ($id === 0x203 && $len === 14) {
                    $put($this->u16($stream, $q), $this->u16($stream, $q + 2), $q + 6, 8);
                } elseif ($id === 0x27E && $len === 10) {
                    $put($this->u16($stream, $q), $this->u16($stream, $q + 2), $q + 6, 4);
                } elseif ($id === 0xBD && $len >= 12 && ($len - 6) % 6 === 0) {
                    $r = $this->u16($stream, $q);
                    $first = $this->u16($stream, $q + 2);
                    $last = $this->u16($stream, $q + $len - 2);
                    if ($last - $first + 1 !== intdiv($len - 6, 6)) {
                        $this->fail();
                    }
                    for ($c = $first; $c <= $last; $c++) {
                        $put($r, $c, $q + 6 + 6 * ($c - $first), 4);
                    }
                }
            }
            if (count($found) !== count($cells)) {
                $this->fail();
            }
        }
        // Map each fixed-length patch back to its original physical sectors.
        foreach ($patches as $offset => $value) {
            for ($i = 0; $i < strlen($value); $i++) {
                $pos = $offset + $i;
                $physical = ($blocks[intdiv($pos, 512)] + 1) * 512 + $pos % 512;
                $raw[$physical] = $value[$i];
            }
        }
        if (file_put_contents($target, $raw, LOCK_EX) !== strlen($raw)) {
            $this->fail();
        }
    }
}
