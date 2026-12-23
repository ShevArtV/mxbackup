<?php

namespace MxBackup\Core\Masking;

/** Подставное значение вместо личного: одинаковое для одной строки, своё для каждой. */
final class FakeValue
{
    /** @param bool $unique Колонка входит в уникальный ключ: повтор сорвал бы восстановление. */
    public static function make($kind, $seed, $unique = false)
    {
        $hash = hash('sha256', (string) $seed);
        $number = hexdec(substr($hash, 0, 7));
        $id = $unique ? substr($hash, 0, 16) : (string) $number;
        switch ($kind) {
            case 'email':
                return 'user' . $id . '@example.test';
            case 'phone':
                return $unique
                    ? '+7' . str_pad((string) (hexdec(substr($hash, 0, 12)) % 10000000000000), 13, '0', STR_PAD_LEFT)
                    : '+7000' . str_pad((string) ($number % 10000000), 7, '0', STR_PAD_LEFT);
            case 'person':
                return 'User ' . $id;
            case 'ip':
                return '192.0.2.' . (($number % 253) + 1);
            case 'zip':
                return str_pad((string) ($number % 1000000), 6, '0', STR_PAD_LEFT);
            default:
                return 'Test ' . $id;
        }
    }

    /** Заполнитель вместо стёртого значения, если пустое нарушит уникальность. */
    public static function filler($seed, array $meta)
    {
        $length = preg_match('~\((\d+)\)~', isset($meta['Type']) ? (string) $meta['Type'] : '', $match) ? (int) $match[1] : 32;
        return substr(hash('sha256', 'hidden|' . $seed), 0, max(1, min(32, $length)));
    }
}
