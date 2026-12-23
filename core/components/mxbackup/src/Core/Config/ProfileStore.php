<?php

namespace MxBackup\Core\Config;

use InvalidArgumentException;
use RuntimeException;

final class ProfileStore
{
    private $directory;
    private $secrets;

    public function __construct($directory)
    {
        $directory = rtrim(trim((string) $directory), '/\\');
        if ($directory === '') {
            throw new InvalidArgumentException('Каталог профилей не указан.');
        }
        $this->directory = $directory;
        $this->secrets = new SecretStore($directory);
    }

    public function getSecrets()
    {
        return $this->secrets;
    }

    public function getDirectory()
    {
        return $this->directory;
    }

    public function all($activeOnly = false)
    {
        if (!is_dir($this->directory)) {
            return [];
        }

        $profiles = [];
        foreach ($this->names() as $name) {
            $profile = $this->loadFile($this->source($name), $name);
            if ($activeOnly && empty($profile['active'])) {
                continue;
            }
            $profiles[$name] = $profile;
        }

        ksort($profiles, SORT_STRING);
        return $profiles;
    }

    public function find($name)
    {
        $name = $this->assertName($name);
        $file = $this->source($name);
        return $file !== null ? $this->loadFile($file, $name) : null;
    }

    /**
     * Активные профили для запуска. Повреждённый файл одного профиля не должен
     * останавливать копии по остальным, но и подменить его умолчаниями нельзя.
     */
    public function runnable($selected)
    {
        $profiles = [];
        foreach (is_dir($this->directory) ? $this->names() : [] as $name) {
            try {
                $profile = $this->loadFile($this->source($name), $name);
            } catch (RuntimeException $e) {
                if ($name === $selected) {
                    throw $e;
                }
                continue;
            }
            if ($profile['active']) {
                $profiles[$name] = $profile;
            }
        }
        return $profiles;
    }

    /** Список для админки: непрочитанный профиль виден как выключенный, с причиной в описании. */
    public function listing()
    {
        $profiles = [];
        foreach (is_dir($this->directory) ? $this->names() : [] as $name) {
            try {
                $profiles[$name] = $this->loadFile($this->source($name), $name);
            } catch (RuntimeException $e) {
                $profiles[$name] = ['name' => $name, 'mode' => 'custom', 'active' => false, 'description' => $e->getMessage()];
            }
        }
        return $profiles;
    }

    /** @return string[] */
    private function names()
    {
        $names = [];
        foreach (['json', 'php'] as $extension) {
            foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*.' . $extension) ?: [] as $file) {
                $name = basename($file, '.' . $extension);
                if ($this->isValidName($name)) {
                    $names[$name] = $name;
                }
            }
        }
        ksort($names, SORT_STRING);
        return array_map('strval', array_values($names));
    }

    /** Файл профиля; прежний .php — только пока рядом нет .json. */
    private function source($name)
    {
        $legacy = $this->legacyPath($name);
        return is_file($this->path($name)) ? $this->path($name) : (is_file($legacy) ? $legacy : null);
    }

    public function save(array $profile, $originalName = null)
    {
        $name = $this->assertName(isset($profile['name']) ? $profile['name'] : '');
        $originalName = $originalName === null || $originalName === ''
            ? $name
            : $this->assertName($originalName);
        $now = time();
        $current = $this->find($originalName);

        $profile['name'] = $name;
        $profile['description'] = isset($profile['description']) ? (string) $profile['description'] : '';
        $profile['mode'] = isset($profile['mode']) ? (string) $profile['mode'] : 'custom';
        $profile['active'] = !empty($profile['active']);
        $profile['createdon'] = isset($profile['createdon']) && (int) $profile['createdon'] > 0
            ? (int) $profile['createdon']
            : ($current && !empty($current['createdon']) ? (int) $current['createdon'] : $now);
        $profile['editedon'] = isset($profile['editedon']) && (int) $profile['editedon'] > 0
            ? (int) $profile['editedon']
            : $now;
        $profile['masking'] = isset($profile['masking']) && is_array($profile['masking'])
            ? $profile['masking']
            : ['standard' => false, 'rules' => []];
        $profile['masking']['rules'] = isset($profile['masking']['rules']) && is_array($profile['masking']['rules'])
            ? array_values($profile['masking']['rules'])
            : [];

        $this->write($profile);
        $this->removeLegacy($name);
        if ($originalName !== $name) {
            $this->removeLegacy($originalName);
            $this->secrets->remove($originalName);
            $oldPath = $this->path($originalName);
            if (is_file($oldPath) && !@unlink($oldPath)) {
                throw new RuntimeException('Не удалось удалить прежний файл профиля: ' . basename($oldPath));
            }
        }

        return $profile;
    }

    public function remove($name)
    {
        $name = $this->assertName($name);
        $file = $this->path($name);
        if (is_file($file) && !@unlink($file)) {
            return false;
        }
        $this->removeLegacy($name);
        $this->secrets->remove($name);
        return true;
    }

    private function removeLegacy($name)
    {
        $file = $this->legacyPath($name);
        if (is_file($file) && !@unlink($file)) {
            throw new RuntimeException('Не удалось удалить прежний файл профиля: ' . basename($file));
        }
    }

    /** Запись профиля прежней версии как есть, со сверкой прочитанного. */
    public function import(array $profile, $like)
    {
        $name = $this->assertName(isset($profile['name']) ? $profile['name'] : '');
        $this->write($profile, $like);
        $saved = $this->secrets->fill(ConfigFile::read($this->path($name)), $name);
        list($expected, $expectedSecrets) = SecretStore::split($profile);
        list($actual, $actualSecrets) = SecretStore::split($saved);
        if ($expected != $actual || $expectedSecrets != $actualSecrets) {
            throw new RuntimeException('Перенесённый профиль не совпал с исходным.');
        }
    }

    public function addRule($profileName, array $rule)
    {
        $profile = $this->requireProfile($profileName);
        $rules = $this->rules($profile);
        $maxId = 0;
        foreach ($rules as $existing) {
            $maxId = max($maxId, isset($existing['id']) ? (int) $existing['id'] : 0);
        }
        $rule['id'] = $maxId + 1;
        $rule['createdon'] = isset($rule['createdon']) ? (int) $rule['createdon'] : time();
        $rule['editedon'] = isset($rule['editedon']) ? (int) $rule['editedon'] : time();
        $rules[] = $rule;
        $profile['masking']['rules'] = $rules;
        $profile['editedon'] = time();
        $this->save($profile, $profile['name']);
        return $rule;
    }

    public function updateRule($profileName, $ruleId, array $changes)
    {
        $profile = $this->requireProfile($profileName);
        $rules = $this->rules($profile);
        $found = false;
        foreach ($rules as &$rule) {
            if ((int) (isset($rule['id']) ? $rule['id'] : 0) !== (int) $ruleId) {
                continue;
            }
            $changes['id'] = (int) $ruleId;
            $changes['createdon'] = isset($rule['createdon']) ? (int) $rule['createdon'] : time();
            $changes['editedon'] = time();
            $rule = array_merge($rule, $changes);
            $found = true;
            break;
        }
        unset($rule);
        if (!$found) {
            throw new RuntimeException('Правило не найдено.');
        }
        $profile['masking']['rules'] = $rules;
        $profile['editedon'] = time();
        $this->save($profile, $profile['name']);
        return $this->findRule($profile['name'], $ruleId);
    }

    public function removeRule($profileName, $ruleId)
    {
        $profile = $this->requireProfile($profileName);
        $rules = $this->rules($profile);
        $filtered = [];
        $found = false;
        foreach ($rules as $rule) {
            if ((int) (isset($rule['id']) ? $rule['id'] : 0) === (int) $ruleId) {
                $found = true;
                continue;
            }
            $filtered[] = $rule;
        }
        if (!$found) {
            return false;
        }
        $profile['masking']['rules'] = $filtered;
        $profile['editedon'] = time();
        $this->save($profile, $profile['name']);
        return true;
    }

    public function findRule($profileName, $ruleId)
    {
        $profile = $this->find($profileName);
        if (!$profile) {
            return null;
        }
        foreach ($this->rules($profile) as $rule) {
            if ((int) (isset($rule['id']) ? $rule['id'] : 0) === (int) $ruleId) {
                return $rule;
            }
        }
        return null;
    }

    private function requireProfile($name)
    {
        $profile = $this->find($name);
        if (!$profile) {
            throw new RuntimeException('Профиль не найден: ' . $name);
        }
        return $profile;
    }

    private function rules(array $profile)
    {
        return isset($profile['masking']['rules']) && is_array($profile['masking']['rules'])
            ? array_values($profile['masking']['rules'])
            : [];
    }

    private function loadFile($file, $name)
    {
        $profile = $this->secrets->fill(
            substr($file, -4) === '.php' ? (new PhpArrayReader())->read($file) : ConfigFile::read($file),
            $name
        );
        $profile['name'] = $name;
        $profile['description'] = isset($profile['description']) ? (string) $profile['description'] : '';
        $profile['mode'] = isset($profile['mode']) ? (string) $profile['mode'] : 'custom';
        $profile['active'] = !array_key_exists('active', $profile) || !empty($profile['active']);
        $profile['createdon'] = isset($profile['createdon']) ? (int) $profile['createdon'] : 0;
        $profile['editedon'] = isset($profile['editedon']) ? (int) $profile['editedon'] : 0;
        return $profile;
    }

    /** Секреты пишутся первыми: профиль без них хуже, чем секреты без профиля. */
    private function write(array $profile, $like = null)
    {
        ConfigFile::ensureDirectory($this->directory);
        list($public, $secrets) = SecretStore::split($profile);
        $this->secrets->put($profile['name'], $secrets);
        ConfigFile::write($this->path($profile['name']), $public, $like);
    }

    private function legacyPath($name)
    {
        return $this->directory . DIRECTORY_SEPARATOR . $name . '.php';
    }

    private function path($name)
    {
        return $this->directory . DIRECTORY_SEPARATOR . $name . '.json';
    }

    private function assertName($name)
    {
        $name = trim((string) $name);
        if (!$this->isValidName($name)) {
            throw new InvalidArgumentException('Допустимы латинские буквы, цифры, _ и -.');
        }
        return $name;
    }

    private function isValidName($name)
    {
        return $name !== '' && preg_match('/^[a-z0-9_-]+$/i', (string) $name) === 1;
    }
}
