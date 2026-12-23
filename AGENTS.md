# mxBackup — правила для агентов

Линия для MODX Revolution 2.6–2.8. Каталог `core/components/mxbackup/src/Core` одинаков в репозиториях
`mxbackup` и `mxbackup3`: правка вносится в обе линии, отличается только `BackupRunner::VERSION`.

Перед сборкой — `composer check` (тесты и статический анализ). Код совместим с PHP 7.4.
Репозиторий публичный: подробности уязвимостей в коммиты, changelog, спеки и `ROADMAP.md` не писать.

## Спецификации: OpenSpec (spec-driven development)

Требования к поведению лежат в `openspec/specs/<capability>/spec.md`, правка поведения
оформляется как change в `openspec/changes/<change-id>/` (`proposal.md`, `tasks.md`, дельты
`specs/<capability>/spec.md`). CLI: `openspec` (`npm i -g @fission-ai/openspec`).

| Тип задачи | Спека |
|---|---|
| фича, смена поведения | полный change: proposal → apply → archive |
| исправление, возвращающее поведение из спеки | change не нужен; тест на сценарий |
| исправление, где спека молчит | change с одним требованием |
| опечатки, зависимости, сборка | без спеки |

Требования заказчика попадают в спеку первыми. Перед мержем — `openspec archive <id> --yes` и
`openspec validate --all --strict --no-interactive`. Сценарий пишется так, чтобы по нему можно было
написать тест.
