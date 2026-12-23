# run-history Specification

## Purpose
TBD - created by archiving change harden-backup-reliability. Update Purpose after archive.

## Requirements

### Requirement: Interrupted runs
The system SHALL закрывать записи прогонов, процесс которых завершился извне, и удалять их временные файлы.

#### Scenario: Процесс убит
- **WHEN** прогон остановлен SIGKILL во время дампа, затем запущен следующий или открыта история
- **THEN** прежняя запись получает статус ошибки с пояснением, временных файлов и `database.sql` не остаётся

### Requirement: Transactional history
Таблица истории SHALL быть InnoDB на новой и на обновлённой установке.

#### Scenario: Обновление
- **WHEN** таблица истории прежней версии MyISAM
- **THEN** после обновления движок InnoDB, записи на месте

### Requirement: No server paths in messages
Сообщения, манифест, письмо и ответы менеджера SHALL называть файлы относительно сайта или каталога хранения.

#### Scenario: Ошибка чтения файла
- **WHEN** файл сайта не прочитан
- **THEN** в сообщении путь относительно корня сайта
