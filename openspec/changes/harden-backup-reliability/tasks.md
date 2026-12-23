## 1. Требования и проверки

- [ ] 1.1 archive-integrity: Success means a usable archive — Проверка чтением до статуса; Повреждённый архив; Нечитаемый файл или каталог сайта; Не хватает места или запись прервалась
- [ ] 1.2 archive-integrity: Live site files — Файл растёт или укорачивается во время упаковки; Длинное имя файла
- [ ] 1.3 archive-integrity: Complete database dump — Типы и вычисляемые колонки; Нулевой идентификатор; Представления, триггеры, процедуры, функции, события; Имя таблицы с дефисом
- [ ] 1.4 delivery-and-rotation: Confirmed delivery — Подтверждённая выгрузка; Хранилище ответило ошибкой внутри успешного ответа; Объект не совпал или недоступен
- [ ] 1.5 delivery-and-rotation: Rotation after confirmation — Два профиля в одном каталоге; Выгрузка не удалась; Неполная копия
- [ ] 1.6 delivery-and-rotation: Exit codes — Полный успех; Предупреждение; Ошибка; Неверный вызов
- [ ] 1.7 delivery-and-rotation: Storage outside the web — Сайт в подпапке; Новая установка в подпапке
- [ ] 1.8 delivery-and-rotation: Mail tells the outcome — Прогон с предупреждениями
- [ ] 1.9 restore: Round trip — Полный круг; ZIP с паролем
- [ ] 1.10 restore: Previous archives — Архив прежней версии; В архиве нет триггеров
- [ ] 1.11 restore: Nothing is lost on failure — Недопустимый дамп; Сбой посреди импорта; Ротация страховочных копий
- [ ] 1.12 access-and-config: Permissions in every processor — Пользователь без сеанса менеджера; Администратор менеджера
- [ ] 1.13 access-and-config: Configuration is data — Указан файл другого вида; Обновление с прежней версии; Файл нельзя перенести
- [ ] 1.14 access-and-config: Secrets are kept apart — Сохранение профиля; Содержимое архива
- [ ] 1.15 access-and-config: CLI only from console — Запрос через веб-сервер
- [ ] 1.16 access-and-config: Text is shown as text — Разметка в описании профиля
- [ ] 1.17 access-and-config: Row actions — Недоступное действие
- [ ] 1.18 dev-masking: Personal data is covered — Типовые колонки; Данные форм; Настройки сервисов
- [ ] 1.19 dev-masking: Honest masking report — Непокрытая таблица
- [ ] 1.20 run-history: Interrupted runs — Процесс убит
- [ ] 1.21 run-history: Transactional history — Обновление
- [ ] 1.22 run-history: No server paths in messages — Ошибка чтения файла

## 2. Выпуск

- [ ] 2.1 Тесты и анализ на всех заявленных версиях PHP
- [ ] 2.2 Установка, обновление с прежней версии, удаление на стенде
- [ ] 2.3 changelog, README, версия
- [ ] 2.4 openspec archive
