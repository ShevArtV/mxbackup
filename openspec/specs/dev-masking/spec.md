# dev-masking Specification

## Purpose
TBD - created by archiving change harden-backup-reliability. Update Purpose after archive.

## Requirements

### Requirement: Personal data is covered
Стандартные правила SHALL покрывать контакты, имена, документы, вложенный JSON форм, секреты в настройках и журнал менеджера.

#### Scenario: Типовые колонки
- **WHEN** в таблице есть `customer_phone`, `passport`, `fullname`, `receiver`
- **THEN** значения в dev-копии заменены

#### Scenario: Данные форм
- **WHEN** в таблице форм значения лежат в JSON
- **THEN** персональные поля внутри JSON заменены

#### Scenario: Настройки сервисов
- **WHEN** в настройках есть логины, идентификаторы продавца и адреса вебхуков
- **THEN** значения очищены, прочие настройки не изменились

### Requirement: Honest masking report
Отчёт SHALL перечислять применённое по факту и предупреждать о таблицах, похожих на персональные, которые правила не затронули.

#### Scenario: Непокрытая таблица
- **WHEN** в таблице есть колонка, похожая на персональную, правило к ней не применилось
- **THEN** таблица и колонка названы в предупреждении
