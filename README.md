# Birthday Greeting — PHP 5.6 / Yii 1.1

Сервис поздравлений с днём рождения по e-mail: работает для Анны Николаевны Шульц (29.02.1978) и любого списка именинников. Новость дня подтягивается из абстрактного новостного API и добавляется в письмо.

## Структура — минималистичная

Один файл `birthday_greeting.php`: **один контроллер** `BirthdayGreetingController`, остальное — либо вызывается, либо внедряется через DI:

| Класс | Роль |
|---|---|
| `BirthdayGreetingController extends CController` | Единственный контроллер: `actionGreet()`, `greetAll()`; зависимости внедрены через конструктор (DI) |
| `NewsProviderInterface` → `HttpNewsProvider` | **DI**: источник новости дня (curl + JSON `{"text": "..."}`) |
| `GreetingSenderInterface` → `YiiMailGreetingSender` | **DI**: транспорт отправки через `Yii::app()->mailer` (yii-mail) |
| `BirthdayCalendar` | **Вызывается**: день рождения / следующий ДР (29.02) |
| `GreetingComposer` | **Вызывается**: тема и тело письма (`Yii::t()`, `CDateFormatter`) |

Журнал «уже поздравлено» — не отдельный класс, а нативный кэш Yii: `Yii::app()->cache->get()/add()`.

## Используемые нативные средства Yii

| Средство | Где |
|---|---|
| `Yii::createConsoleApplication($config)` | bootstrap — поднимает приложение без веб-окружения |
| `CController` | экшен `actionGreet(array $person, $birthday, $hotNews = null)` |
| `Yii::app()->mailer` + `YiiMailMessage` | отправка письма (расширение yii-mail) |
| `Yii::app()->cache` (`CFileCache`, интерфейс `ICache`) | антидубль: `get()`/`add()`, `add()` атомарен — без гонок cron-нод |
| `CDateFormatter` (`Yii::app()->dateFormatter`) | русские месяцы при `'language' => 'ru'`: «26 ноября 2026», `dd.MM.yyyy` |
| `Yii::t()` | тексты письма с плейсхолдерами `{name}` и т.п. |
| `Yii::log()`, `CLogger::LEVEL_*` + `CFileLogRoute` | журнал в `runtime/logs/birthday.log` (роут настроен в bootstrap) |
| Компоненты через конфиг | `mailer`, `cache` — собираются Yii из конфига bootstrap |

## Переменные окружения

| Переменная | Обязательна | Назначение |
|---|---|---|
| `YII_PATH` | да | путь к `framework/yii.php` |
| `MAIL_FROM` | да | адрес отправителя |
| `MAIL_FROM_NAME` | да | имя отправителя |
| `NEWS_API_URL` | да (при наличии именинников) | URL новостного API |
| `MAIL_RECIPIENT` | нет | переопределяет e-mail в демо-списке |

## Запуск

```bash
export YII_PATH=/usr/share/php/yii/framework/yii.php
export MAIL_FROM=crm@company.ru
export MAIL_FROM_NAME="CRM System"
export NEWS_API_URL=https://news.example.com/api/hot
export MAIL_RECIPIENT=shulc@company.ru

php birthday_greeting.php
```

Bootstrap в конце файла поднимает `Yii::createConsoleApplication()` (конфиг inline: `mailer`, `cache`, `import`, `language`), собирает зависимости и вызывает `greetAll()` по демо-списку `$people`.

## Запуск по cron

```cron
# каждый день в 13:00
0 13 * * * cd /path/to/app && YII_PATH=... MAIL_FROM=... MAIL_FROM_NAME=... NEWS_API_URL=... php birthday_greeting.php >> /var/log/birthday-greeting.log 2>&1
```

- Часовой пояс сервера и cron должны совпадать с ожидаемым обедом.
- Повторный/ручной запуск в тот же день не задублирует письма (см. ниже).
- Каталог `runtime/` должен быть доступен на запись (кэш `CFileCache`, логи Yii).

## Защита от повторной отправки

Перед отправкой контроллер проверяет маркер в нативном кэше:

- ключ: `birthday:sent:email:YYYY-MM-DD`;
- маркер есть → «уже поздравлен», письмо **не отправляется**;
- после успешной отправки → `cache->add()` (атомарно) ставит маркер с `expire = 0`;
- при ошибке отправки маркер **не** ставится — следующий запуск повторит попытку.

`CFileCache` хранит значения в `runtime/cache` и переживает перезапуски. Для нескольких cron-нод замените класс кэша в конфиге на `CRedisCache`/`CMemCache` (остальной код не меняется) или проверяйте/отмечайте отправку в БД.

## Стандарт кодирования

Код приведён к **PSR-2** (phpcs) и снабжён docblock-комментариями всех методов. Правила — в `phpcs.xml.dist`; исключения задокументированы там же (формат задания «всё в одном файле»: несколько классов + side effects в bootstrap; Yii 1.1 работает только с глобальными классами без namespace).

```bash
# проверка стандарта
phpcs birthday_greeting.php

# совместимость с PHP 5.6 (опционально)
phpcs --standard=PHPCompatibility --runtime-set testVersion 5.6- birthday_greeting.php
```

Оба прогона — 0 ошибок для целевой платформы PHP 5.6.

## Логика 29 февраля

- Если ДР не 29.02 — сравнение по месяцу-дню.
- Високосный год → поздравление 29.02.
- Невисокосный год → поздравление 28.02.

> Полный разбор `1978-02-29` не годится: `new DateTime('1978-02-29')` в PHP 5.6 бросает `Exception`, а `mktime`/`CDateTimeParser` молча переполняют дату в `1978-03-01`. Поэтому `BirthdayCalendar` принимает месяц и день отдельно (`explode('-')` + `checkdate(2, 29, 2004)` как високосный зонд).

## Расширение (SOLID)

- **Другой транспорт** (Telegram и т.п.): реализуйте `GreetingSenderInterface` и передайте его в конструктор контроллера.
- **Другой источник новостей**: реализуйте `NewsProviderInterface` и передайте его в конструктор.
- **Другой журнал отправок**: замените `Yii::app()->cache->get()/add()` на хранилище поверх `Yii::app()->db`.

Код контроллера и домена не меняется — зависимости внедряются через DI в точке сборки (bootstrap).
