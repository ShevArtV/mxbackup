<?php

namespace MxBackup\Core\Config;

use RuntimeException;

/**
 * Пароль архива и ключи хранилища отдельно от профиля.
 *
 * Каталог закрыт от копирования в архив, значения зашифрованы ключом этой
 * установки. В копии сайта их нет: после переноса на другой сайт секреты
 * задаются заново.
 */
final class SecretStore
{
    const DIRECTORY = '.secrets';
    const CIPHER = 'aes-256-gcm';

    /** Пути секретов внутри профиля. */
    const FIELDS = [
        'encryption.password' => ['encryption', 'password'],
        'remote.s3.access_key' => ['remote', 's3', 'access_key'],
        'remote.s3.secret_key' => ['remote', 's3', 'secret_key'],
        'remote.s3.session_token' => ['remote', 's3', 'session_token'],
    ];

    private $directory;

    public function __construct($profileDirectory)
    {
        $this->directory = rtrim((string) $profileDirectory, '/\\') . DIRECTORY_SEPARATOR . self::DIRECTORY;
    }

    public function getDirectory()
    {
        return $this->directory;
    }

    /** Секреты профиля: путь => значение. */
    public function get($name)
    {
        $stored = $this->load();
        $values = isset($stored[$name]) && is_array($stored[$name]) ? $stored[$name] : [];
        foreach ($values as $field => $value) {
            $values[$field] = $this->decrypt($name . ':' . $field, (string) $value);
        }
        return $values;
    }

    /** Полностью заменяет секреты профиля; пустые не хранятся. */
    public function put($name, array $values)
    {
        $stored = $this->load();
        $encrypted = [];
        foreach ($values as $field => $value) {
            if (isset(self::FIELDS[$field]) && (string) $value !== '') {
                $encrypted[$field] = $this->encrypt($name . ':' . $field, (string) $value);
            }
        }
        if (!$encrypted && !isset($stored[$name])) {
            return;
        }
        $stored[$name] = $encrypted;
        $this->store(array_filter($stored));
    }

    public function remove($name)
    {
        $stored = $this->load();
        if (isset($stored[$name])) {
            unset($stored[$name]);
            $this->store($stored);
        }
    }

    /** Дополняет профиль секретами; заданное в самом профиле не трогает. */
    public function fill(array $profile, $name)
    {
        foreach ($this->get($name) as $field => $value) {
            list($current) = self::take($profile, $field);
            if ($current === '') {
                $profile = self::set($profile, self::FIELDS[$field], $value);
            }
        }
        return $profile;
    }

    /** @return array{0: array<string, mixed>, 1: array<string, string>} Профиль без секретов и сами секреты. */
    public static function split(array $profile)
    {
        $secrets = [];
        foreach (array_keys(self::FIELDS) as $field) {
            list($value, $profile) = self::take($profile, $field);
            if ($value !== '') {
                $secrets[$field] = $value;
            }
        }
        return [$profile, $secrets];
    }

    private static function take(array $profile, $field)
    {
        $path = self::FIELDS[$field];
        $key = array_pop($path);
        $node = &$profile;
        foreach ($path as $part) {
            if (!isset($node[$part]) || !is_array($node[$part])) {
                return ['', $profile];
            }
            $node = &$node[$part];
        }
        $value = isset($node[$key]) && is_scalar($node[$key]) ? (string) $node[$key] : '';
        unset($node[$key], $node);
        return [$value, $profile];
    }

    private static function set(array $profile, array $path, $value)
    {
        $node = &$profile;
        foreach ($path as $part) {
            if (!is_array($node)) {
                $node = [];
            }
            $node = &$node[$part];
        }
        $node = $value;
        unset($node);
        return $profile;
    }

    private function load()
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . 'secrets.php';
        return is_file($path) ? ConfigFile::read($path) : [];
    }

    private function store(array $values)
    {
        ConfigFile::ensureDirectory($this->directory);
        ConfigFile::write($this->directory . DIRECTORY_SEPARATOR . 'secrets.php', $values);
    }

    private function key($create)
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . 'key.php';
        if (!is_file($path)) {
            if (!$create) {
                throw new RuntimeException('Нет ключа хранилища секретов: задайте пароль архива и ключи хранилища в профиле заново.');
            }
            ConfigFile::ensureDirectory($this->directory);
            ConfigFile::write($path, ['key' => base64_encode(random_bytes(32))]);
        }
        $data = ConfigFile::read($path);
        $key = isset($data['key']) ? base64_decode((string) $data['key'], true) : false;
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('Ключ хранилища секретов повреждён.');
        }
        return $key;
    }

    private function encrypt($context, $value)
    {
        // Без ext-openssl значение остаётся в закрытом файле как есть: обновление
        // не должно останавливать плановые копии.
        if (!function_exists('openssl_encrypt')) {
            return 'raw:' . base64_encode($value);
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($value, self::CIPHER, $this->key(true), OPENSSL_RAW_DATA, $iv, $tag, $context);
        if ($cipher === false) {
            throw new RuntimeException('Не удалось зашифровать секрет профиля.');
        }
        return 'gcm:' . base64_encode($iv . $tag . $cipher);
    }

    private function decrypt($context, $value)
    {
        $data = base64_decode(substr($value, 4), true);
        if (strpos($value, 'raw:') === 0 && $data !== false) {
            return $data;
        }
        $plain = false;
        if (strpos($value, 'gcm:') === 0 && $data !== false && strlen($data) > 28 && function_exists('openssl_decrypt')) {
            $plain = openssl_decrypt(
                substr($data, 28), self::CIPHER, $this->key(false), OPENSSL_RAW_DATA, substr($data, 0, 12), substr($data, 12, 16), $context
            );
        }
        if ($plain === false) {
            throw new RuntimeException('Не удалось прочитать секреты профиля: задайте пароль архива и ключи хранилища заново.');
        }
        return $plain;
    }
}
