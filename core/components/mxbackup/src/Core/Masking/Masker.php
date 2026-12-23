<?php

namespace MxBackup\Core\Masking;

use MxBackup\Core\Database\ColumnInfo;

final class Masker
{
    private $rules;
    private $jsonMasker;
    private $requiredColumns;
    private $detect;
    private $changed = 0;
    private $suspects = [];

    /** @param bool $detect Искать личные данные и там, где правила нет. */
    public function __construct(array $rules, ?JsonPathMasker $jsonMasker = null, array $requiredColumns = [], $detect = false)
    {
        usort($rules, static function (Rule $a, Rule $b) {
            return $a->getPriority() <=> $b->getPriority();
        });
        $this->rules = $rules;
        $this->jsonMasker = $jsonMasker ?: new JsonPathMasker();
        $this->requiredColumns = $requiredColumns;
        $this->detect = (bool) $detect;
    }

    /** Сколько значений заменено или стёрто на самом деле. */
    public function getChangedCount()
    {
        return $this->changed;
    }

    /** @return array<string, int> «таблица.колонка» => строк, где остались почта или телефон */
    public function getSuspects()
    {
        return $this->suspects;
    }

    public function shouldTruncate($table)
    {
        foreach ($this->rules as $rule) {
            if ($rule->getAction() === 'truncate' && $rule->matches($table)) {
                return true;
            }
        }
        return false;
    }

    public function maskRow($table, array $row, array $columnMeta = [])
    {
        $rowSeed = $this->rowSeed($row);
        $original = $row;
        foreach ($original as $column => $value) {
            $seed = $table . '|' . $rowSeed . '|' . $column;
            $covered = false;
            foreach ($this->rules as $rule) {
                if (!$rule->matches($table, $column) || $rule->getAction() === 'truncate') {
                    continue;
                }
                // Условные правила смотрят на соседние колонки этой же строки:
                // так вычищается секрет в `system_settings.value`, у которого
                // имя лежит в колонке `key`, а обычные настройки остаются.
                if ($rule->hasCondition() && !$rule->appliesToRow($original)) {
                    continue;
                }
                // Правило внутри JSON закрывает одно поле, а не всю колонку.
                $covered = $covered || $rule->getJsonPath() === null;
                $value = $rule->getAction() === 'keep'
                    ? $original[$column]
                    : $this->transform($rule, $column, $value, $seed, $columnMeta);
            }
            if ($this->detect && !$covered && is_string($value) && trim($value) !== '') {
                $value = $this->detect($table, $column, $value, $seed, $columnMeta, array_keys($original));
            }
            if ($value !== $original[$column]) {
                $this->changed++;
            }
            $row[$column] = $value;
        }
        return $row;
    }

    public function validateTable($table, array $columnMeta)
    {
        foreach ($this->requiredColumns as $pattern => $specification) {
            if (!fnmatch($pattern, $table)) {
                continue;
            }
            $columns = $specification;
            if (isset($specification['required'])) {
                $excluded = isset($specification['exclude']) ? $specification['exclude'] : [];
                foreach ($excluded as $excludedPattern) {
                    if (fnmatch($excludedPattern, $table)) {
                        continue 2;
                    }
                }
                $anchors = isset($specification['anchors_any']) ? $specification['anchors_any'] : [];
                if ($anchors && !array_intersect($anchors, array_keys($columnMeta))) {
                    continue;
                }
                $columns = $specification['required'];
            }
            $missing = array_diff($columns, array_keys($columnMeta));
            if ($missing) {
                throw new \RuntimeException(
                    'Dev backup остановлен: для таблицы ' . $table
                    . ' отсутствуют обязательные поля masking: ' . implode(', ', $missing)
                );
            }
        }
    }

    public function planTable($table, array $columnMeta)
    {
        $this->validateTable($table, $columnMeta);
        if ($this->shouldTruncate($table)) {
            return ['truncated' => true, 'columns' => []];
        }
        $columns = [];
        // Колонки, которые правило трогает не в каждой строке, а по условию.
        // Отдельным списком, чтобы dry-run не читался как «здесь сотрут всё»:
        // у `system_settings.value` действие `hide`, но достанется оно только
        // строкам, чей `key` похож на секрет.
        $conditional = [];
        foreach (array_keys($columnMeta) as $column) {
            $action = $this->detect ? PersonalColumns::action($table, $column, $columnMeta) : null;
            if ($action !== null) {
                $columns[$column] = $action;
            }
            foreach ($this->rules as $rule) {
                if ($rule->getAction() === 'keep' && $rule->matches($table, $column) && !$rule->hasCondition()) {
                    unset($columns[$column], $conditional[$column]);
                } elseif ($rule->getAction() !== 'truncate' && $rule->matches($table, $column)) {
                    $columns[$column] = $rule->getAction();
                    if ($rule->hasCondition()) {
                        $conditional[$column] = $rule->getWhen();
                    } else {
                        unset($conditional[$column]);
                    }
                }
            }
        }
        return ['truncated' => false, 'columns' => $columns, 'conditional_columns' => $conditional];
    }

    private function transform(Rule $rule, $column, $value, $seed, array $columnMeta)
    {
        $action = $rule->getAction();
        if ($rule->getJsonPath() !== null) {
            return $this->jsonMasker->applyPath($value, $rule->getJsonPath(), $action, $rule->getValue(), $seed);
        }
        if ($action === 'replace') return $rule->getValue();
        if ($action === 'hide') return $this->emptyValue($column, $columnMeta, $seed);
        if ($action === 'hash') return hash('sha256', $seed . '|' . (string)$value);

        $meta = isset($columnMeta[$column]) ? $columnMeta[$column] : [];
        if (in_array($column, ['properties', 'extended'], true) || ColumnInfo::type($meta) === 'json') {
            return $this->jsonMasker->mask($value, $seed);
        }
        if (in_array($column, ['zip', 'index'], true)) {
            $kind = 'zip';
        } else {
            $kind = in_array($column, ['fullname', 'receiver', 'username'], true) ? 'person' : PersonalColumns::kind($column);
        }
        return FakeValue::make($kind, $seed, !empty($meta['Unique']));
    }

    private function detect($table, $column, $value, $seed, array $columnMeta, array $siblings)
    {
        $meta = isset($columnMeta[$column]) ? $columnMeta[$column] : [];
        if (PersonalColumns::isPublic($table) || !PersonalColumns::isText($meta)) {
            return $value;
        }
        if (in_array(substr(ltrim($value), 0, 1), ['{', '['], true) && is_array(json_decode($value, true))) {
            $value = $this->jsonMasker->maskKnown($value, $seed);
        } else {
            $kind = PersonalColumns::kind($column, $siblings, $table);
            if ($kind !== null && PersonalColumns::isCleared($kind)) {
                return $this->emptyValue($column, $columnMeta, $seed);
            }
            $kind = $kind !== null ? $kind : PersonalColumns::wholeValue($value);
            if ($kind !== null) {
                return FakeValue::make($kind, $seed, !empty($meta['Unique']));
            }
        }
        if (PersonalColumns::mentions($value)) {
            $key = $table . '.' . $column;
            $this->suspects[$key] = (isset($this->suspects[$key]) ? $this->suspects[$key] : 0) + 1;
        }
        return $value;
    }

    private function emptyValue($column, array $columnMeta, $seed)
    {
        $meta = isset($columnMeta[$column]) ? $columnMeta[$column] : [];
        if (isset($meta['Null']) && strtoupper((string)$meta['Null']) === 'YES') {
            return null;
        }
        if (!empty($meta['Unique'])) {
            return FakeValue::filler($seed, $meta);
        }
        return ColumnInfo::type($meta) === 'json' ? '{}' : '';
    }

    private function rowSeed(array $row)
    {
        foreach (['id', 'internalKey', 'order_id', 'user_id'] as $key) {
            if (array_key_exists($key, $row)) return (string)$row[$key];
        }
        return hash('sha256', json_encode($row));
    }
}
