<?php

namespace MxBackup\Core\Masking;

use MxBackup\Core\Report\RunReport;

/** Обезличивание dev-копии: правила профиля, план по таблицам и честный итог. */
final class DevMasking
{
    private $masker;
    private $hasRules;
    private $truncated = [];

    public function __construct(array $profile)
    {
        $settings = isset($profile['masking']) && is_array($profile['masking']) ? $profile['masking'] : [];
        $standard = !empty($settings['standard']);
        $custom = isset($settings['rules']) && is_array($settings['rules']) ? $settings['rules'] : [];
        $rules = array_merge($standard ? StandardRules::rules() : [], (new RuleFactory())->createMany($custom));
        $this->hasRules = $rules !== [];
        $this->masker = new Masker($rules, null, StandardRules::requiredColumns(), $standard);
    }

    public function getMasker()
    {
        return $this->masker;
    }

    /** @param callable $describe function (string $table): array — колонки таблицы */
    public function plan(array $tables, callable $describe, RunReport $report)
    {
        $plans = [];
        $columns = 0;
        foreach ($tables as $table) {
            $plan = $this->masker->planTable($table, $describe($table));
            if ($plan['truncated']) {
                $this->truncated[] = $table;
            }
            if ($plan['truncated'] || $plan['columns']) {
                $plans[$table] = $plan;
            }
            $columns += count($plan['columns']);
        }
        $report->set('masking_tables', $plans);
        $report->set('masked_columns', $columns);
        $report->set('truncated_tables', $this->truncated);
        if (!$this->hasRules) {
            $report->warning('Копия не обезличена: в профиле выключены встроенные правила и нет своих.');
        }
    }

    /** Итог после дампа: статус для манифеста и предупреждение о том, что осталось. */
    public function conclude(RunReport $report)
    {
        $suspects = $this->masker->getSuspects();
        $changed = $this->masker->getChangedCount();
        $report->set('masked_values', $changed);
        if ($suspects) {
            $list = [];
            foreach ($suspects as $column => $rows) {
                $list[] = $column . ' (' . $rows . ')';
            }
            $report->warning('В копии остались значения, похожие на почту или телефон; добавьте правило'
                . ' маскирования или правило «не менять»: ' . implode(', ', $list));
        }
        if (!$this->hasRules) {
            return 'not_applied';
        }
        if ($suspects) {
            return 'partial';
        }
        return $changed > 0 || $this->truncated ? 'applied' : 'nothing_to_mask';
    }
}
