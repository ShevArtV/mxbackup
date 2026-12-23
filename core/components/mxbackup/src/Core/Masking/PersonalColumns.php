<?php

namespace MxBackup\Core\Masking;

/**
 * Персональные данные и секреты там, где нет явного правила.
 *
 * Правила перечисляют таблицы ядра и магазина поимённо, а сторонние пакеты
 * называют колонки как хотят. Здесь значение опознаётся по имени колонки, по
 * соседним колонкам и по содержимому.
 */
final class PersonalColumns
{
    const EMAIL = '[a-z0-9._%+\-]+' . self::EMAIL_HOST;
    const EMAIL_HOST = '@(?!example\.)[a-z0-9\-]+(?:\.[a-z0-9\-]+)*\.[a-z]{2,}';
    const PHONE = '(?:\+\d{1,3}[\s\-]?\(?\d{3}\)?|8[\s\-]?\(\d{3}\))[\s\-]?\d{3}[\s\-]?\d{2}[\s\-]?\d{2}';

    /** Опубликованное содержимое сайта: контакты магазина здесь не секрет. */
    private static $public = [
        '*_site_*', '*_lexicon_entries', '*_menus', '*_access_*', '*_transport_packages', '*_system_eventnames',
    ];

    /** Справочники, где name — название, а не имя человека. */
    private static $catalogs = ['*vendor*', '*deliver*', '*payment*', '*warehouse*', '*store*', '*shop*'];

    private static $kinds = [
        'secret' => '~(?:^|_)(?:password|passwd|pass|secret|token|api_?key|private_key|access_key|auth_key|webhook|webhook_url)$~',
        'email' => '~(?:^|_)e?mail(?:_address)?$~',
        'phone' => '~(?:^|_)(?:phone|telephone|tel|mobile|mobilephone|fax|whatsapp|viber|telegram)(?:_number)?$~',
        'person' => '~(?:^|_)(?:first_?name|last_?name|middle_?name|sur_?name|full_?name|patronymic|fio|receiver|recipient|contact_?name|customer_?name|client_?name|user_?name)$~',
        'document' => '~(?:^|_)(?:passport|snils|inn|iban|card_number)(?:$|_)~',
        'birthday' => '~(?:^|_)(?:dob|birth_?day|birth_?date|date_of_birth)$~',
        'ip' => '~(?:^|_)ip(?:_address)?$~',
        'comment' => '~(?:^|_)comment$~',
    ];

    public static function isPublic($table)
    {
        return self::inList($table, self::$public);
    }

    /**
     * Что лежит в колонке, судя по имени; null — ничего похожего.
     *
     * @param string[] $siblings Имена остальных колонок (или ключей JSON).
     */
    public static function kind($column, array $siblings = [], $table = '')
    {
        $name = self::normalize($column);
        foreach (self::$kinds as $kind => $pattern) {
            if (preg_match($pattern, $name)) {
                return $kind;
            }
        }
        // «Название» и «город» сами по себе безобидны: это имя человека или его
        // адрес, только когда рядом лежит контакт.
        $isName = $name === 'name' && !self::inList($table, self::$catalogs);
        $isAddress = (bool) preg_match('~(?:^|_)(?:address|street|city|zip|postcode|postal_code|building|apartment)$~', $name);
        if (($isName || $isAddress) && self::hasContact($siblings)) {
            return $isName ? 'person' : 'address';
        }
        return $isAddress && preg_match('~address|customer|client|order~i', (string) $table) ? 'address' : null;
    }

    /** Действие для показа в плане; null — колонку не трогаем. */
    public static function action($table, $column, array $columnMeta)
    {
        if (self::isPublic($table) || !self::isText(isset($columnMeta[$column]) ? $columnMeta[$column] : [])) {
            return null;
        }
        $kind = self::kind($column, array_keys($columnMeta), $table);
        if ($kind === null) {
            return null;
        }
        return self::isCleared($kind) ? 'hide' : 'mask';
    }

    public static function isCleared($kind)
    {
        return in_array($kind, ['secret', 'document', 'birthday', 'comment'], true);
    }

    public static function isText(array $meta)
    {
        if (!isset($meta['Type'])) {
            return true;
        }
        return (bool) preg_match('~^(?:var)?char|text|^json~i', (string) $meta['Type']);
    }

    /** Значение целиком состоит из адресов почты или телефонов (одного или списка). */
    public static function wholeValue($value)
    {
        $value = trim((string) $value);
        foreach (['email' => self::EMAIL, 'phone' => self::PHONE] as $kind => $pattern) {
            if (preg_match('~^' . $pattern . '(?:[,;\s]+' . $pattern . ')*+$~i', $value)) {
                return $kind;
            }
        }
        return null;
    }

    public static function mentions($value)
    {
        // Поиск идёт от «@»: разбор имени ящика на длинном сплошном тексте растёт квадратично.
        // Подставленные нами номера утечкой не считаем.
        $value = preg_replace('~\+7000\d{7}(?!\d)~', '', (string) $value);
        return preg_match('~[a-z0-9._%+\-]' . self::EMAIL_HOST . '|(?<!\d)' . self::PHONE . '(?!\d)~i', (string) $value) !== 0;
    }

    private static function hasContact(array $siblings)
    {
        foreach ($siblings as $sibling) {
            $name = self::normalize($sibling);
            if (preg_match(self::$kinds['email'], $name) || preg_match(self::$kinds['phone'], $name)) {
                return true;
            }
        }
        return false;
    }

    private static function inList($table, array $patterns)
    {
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, strtolower((string) $table))) {
                return true;
            }
        }
        return false;
    }

    /** customerPhone и customer-phone читаются как customer_phone. */
    private static function normalize($name)
    {
        return strtolower(str_replace(['-', ' '], '_', preg_replace('~(?<=[a-z])(?=[A-Z])~', '_', (string) $name)));
    }
}
