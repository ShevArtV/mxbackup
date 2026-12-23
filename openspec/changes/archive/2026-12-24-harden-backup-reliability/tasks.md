## 1. Требования и проверки

- [x] 1.1 archive-integrity: Success means a usable archive — Проверка чтением до статуса; Повреждённый архив; Нечитаемый файл или каталог сайта; Не хватает места или запись прервалась
- [x] 1.2 archive-integrity: Live site files — Файл растёт или укорачивается во время упаковки; Длинное имя файла
- [x] 1.3 archive-integrity: Complete database dump — Типы и вычисляемые колонки; Нулевой идентификатор; Представления, триггеры, процедуры, функции, события; Имя таблицы с дефисом
- [x] 1.4 delivery-and-rotation: Confirmed delivery — Подтверждённая выгрузка; Хранилище ответило ошибкой внутри успешного ответа; Объект не совпал или недоступен
- [x] 1.5 delivery-and-rotation: Rotation after confirmation — Два профиля в одном каталоге; Выгрузка не удалась; Неполная копия
- [x] 1.6 delivery-and-rotation: Exit codes — Полный успех; Предупреждение; Ошибка; Неверный вызов
- [x] 1.7 delivery-and-rotation: Storage outside the web — Сайт в подпапке; Новая установка в подпапке
- [x] 1.8 delivery-and-rotation: Mail tells the outcome — Прогон с предупреждениями
- [x] 1.9 restore: Round trip — Полный круг; ZIP с паролем
- [x] 1.10 restore: Previous archives — Архив прежней версии; В архиве нет триггеров
- [x] 1.11 restore: Nothing is lost on failure — Недопустимый дамп; Сбой посреди импорта; Ротация страховочных копий
- [x] 1.12 access-and-config: Permissions in every processor — Пользователь без сеанса менеджера; Администратор менеджера
- [x] 1.13 access-and-config: Configuration is data — Указан файл другого вида; Обновление с прежней версии; Файл нельзя перенести
- [x] 1.14 access-and-config: Secrets are kept apart — Сохранение профиля; Содержимое архива
- [x] 1.15 access-and-config: CLI only from console — Запрос через веб-сервер
- [x] 1.16 access-and-config: Text is shown as text — Разметка в описании профиля
- [x] 1.17 access-and-config: Row actions — Недоступное действие
- [x] 1.18 dev-masking: Personal data is covered — Типовые колонки; Данные форм; Настройки сервисов
- [x] 1.19 dev-masking: Honest masking report — Непокрытая таблица
- [x] 1.20 run-history: Interrupted runs — Процесс убит
- [x] 1.21 run-history: Transactional history — Обновление
- [x] 1.22 run-history: No server paths in messages — Ошибка чтения файла

## 2. Выпуск

- [x] 2.1 Тесты и анализ на всех заявленных версиях PHP
- [x] 2.2 Установка, обновление с прежней версии, удаление на стенде
- [x] 2.3 changelog, README, версия
- [x] 2.4 openspec archive
