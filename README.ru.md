# rasuvaeff/yii3-outbox-db

[![Stable Version](https://poser.pugx.org/rasuvaeff/yii3-outbox-db/v/stable)](https://packagist.org/packages/rasuvaeff/yii3-outbox-db)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/yii3-outbox-db/downloads)](https://packagist.org/packages/rasuvaeff/yii3-outbox-db)
[![Build](https://github.com/rasuvaeff/yii3-outbox-db/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/yii3-outbox-db/actions)
[![Static analysis](https://github.com/rasuvaeff/yii3-outbox-db/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/yii3-outbox-db/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/yii3-outbox-db/level.svg)](https://shepherd.dev/github/rasuvaeff/yii3-outbox-db)
[![License](https://poser.pugx.org/rasuvaeff/yii3-outbox-db/license)](https://packagist.org/packages/rasuvaeff/yii3-outbox-db)
[English version](README.md)

Хранилище сообщений outbox на базе БД для пакета
[`rasuvaeff/outbox`](https://github.com/rasuvaeff/outbox). Надёжно
персистит outbox-сообщения в таблице `yiisoft/db`, чтобы воркер мог
асинхронно публиковать или экспортировать их — переживая перезапуски процесса и
сбои на стороне получателя.

> Используете AI-ассистента? В [llms.txt](llms.txt) — компактный API-справочник.

## Требования

- PHP 8.3+
- `rasuvaeff/outbox` ^0.1
- `yiisoft/db` ^2.0, `yiisoft/db-migration` ^2.1 (только с 2.1.0
  `setSourceNamespaces()` вообще находит vendor-миграцию)
- `symfony/console` ^6.4 || ^7.0 — для трёх служебных команд

## Установка

```bash
composer require rasuvaeff/yii3-outbox-db
```

## Использование

### Миграция

Регистрируйте поставляемую миграцию **по namespace** — без путей в `vendor/`:

```php
// config/common/di/migration.php
use Yiisoft\Db\Migration\Service\MigrationService;

return [
    MigrationService::class => [
        'setSourceNamespaces()' => [[
            'App\\Migration',
            'Rasuvaeff\\Yii3OutboxDb\\Migration',
        ]],
    ],
];
```

```bash
./yii migrate:up
```

`yiisoft/db-migration` строит миграцию через `Injector::make()`, поэтому она
получает value object имени таблицы из контейнера так же, как и хранилище —
никакой ручной проводки сверх `setSourceNamespaces()` выше не нужно.

Имя таблицы задаётся в params — то же значение получают и миграция, и
`DbOutboxStorage`:

```php
// config/common/params.php
'rasuvaeff/yii3-outbox-db' => [
    'table' => 'my_outbox',
    'table_prefix' => '',   // добавляется перед `table`; например 'rsv_' → rsv_my_outbox
],
```

Имена индексов следуют за именем таблицы (`idx_my_outbox_pending`,
`idx_my_outbox_processing`), поэтому две инсталляции могут делить одну схему
PostgreSQL — там имена индексов уникальны в пределах схемы, а не таблицы.

Миграции, по порядку:

| Миграция | Что делает |
|---|---|
| `M260611000000CreateOutboxTable` | создаёт таблицу и индекс для pending-выборки |
| `M260820000000AddOutboxClaimedAt` | добавляет `claimed_at` и индекс для processing-выборки — для восстановления зависших claim'ов |
| `M261003000000AddOutboxPriority` | добавляет `priority` (`SMALLINT NOT NULL DEFAULT 0`) и индекс `(status, priority DESC, created_at)`, по которому идёт claim |
| `M261223000000WidenOutboxPayload` | только MySQL и MariaDB: расширяет `payload` с `TEXT` до `LONGTEXT` |
| `M261225000000CompareOutboxKeysByBytes` | только MySQL и MariaDB: переводит `id`, `type` и `aggregate_id` в `VARBINARY`, чтобы они сравнивались побайтно |

`down()` у `M260820000000AddOutboxClaimedAt` и `M261003000000AddOutboxPriority`
работает только на MySQL и PostgreSQL — `yiisoft/db-sqlite` не умеет удалять
колонку. `down()` у `M261223000000WidenOutboxPayload` оставляет колонку широкой:
сужение могло бы обрезать сохранённые сообщения.

`down()` у `M261225000000CompareOutboxKeysByBytes` оставляет двоичные колонки: под
collation сообщения, отличающиеся только регистром, столкнулись бы на первичном
ключе.

#### Id, типы и id агрегатов сравниваются побайтно

`Mail:7` и `mail:7` — два сообщения, `Order.Created` и `order.created` — два
типа, `User:1` и `user:1` — два агрегата. PostgreSQL и SQLite всегда сравнивали
так. В MySQL и MariaDB `VARCHAR` сравнивается по collation сервера, которая не
различает регистр и диакритику, поэтому до
`M261225000000CompareOutboxKeysByBytes` второй `save()` перезаписывал первое
сообщение, захват одного типа выдавал другой, а `deleteByAggregate()` удалял
сообщения чужого агрегата. Миграция переводит три колонки в `VARBINARY`; она
перестраивает таблицу один раз (см. UPGRADE.md) и пропускает колонку, которая
уже не `VARCHAR`.

#### Приоритет сообщений

Все выборки и claim упорядочены `priority DESC, created_at ASC`
(`Outbox::record(..., priority: 10)`). Равные
приоритеты сохраняют порядок по времени, так что установка без приоритетов
изменений не видит. `idx_<table>_priority` объявлен с `priority DESC` — claim
идёт по pending-строкам сразу в нужном порядке и останавливается на лимите: на
MariaDB 12.2 со 100 тыс. pending-строк `EXPLAIN` показывает filesort всего
бэклога с возрастающим индексом `(status, priority, created_at)` и без него — с
этим. `DESC` в индексе учитывают MySQL 8+, MariaDB 10.8+, PostgreSQL и SQLite;
старые MySQL/MariaDB его принимают и сортируют как раньше.

Порядок строгий — старения нет, поэтому приоритет выше 0 — только малообъёмным
типам. Миграция **обязательна** до выкатки кода: каждая вставка пишет
`priority` (см. UPGRADE.md).

#### Размер payload

В PostgreSQL текст не может содержать нулевой байт и был бы обрезан на нём.
Payload, id, тип или id агрегата с таким байтом отклоняется с
`InvalidArgumentException`. Двоичные данные, в том числе `serialize()` объекта с
приватными свойствами, кодируйте через `base64_encode()`.

`payload` — это `TEXT` в PostgreSQL и SQLite, где он не ограничен, и `LONGTEXT`
в MySQL и MariaDB. Там `TEXT` вмещает 65 535 байт, поэтому
`M261223000000WidenOutboxPayload` расширяет колонку. Что делает таблица без этой
миграции с более длинным payload:

| Сервер, strict-режим | `Outbox::record()` |
|---|---|
| MySQL | падает с ошибкой 1406, вместе с ним откатывается бизнес-транзакция |
| MariaDB | **без ошибки сохраняет длину по модулю 65 536**: из 70 000 байт остаётся 4 464, а из 65 536 — пустой payload |

MariaDB обрезает молча, потому что `save()` — это upsert вида
`INSERT ... SELECT`. `Outbox::recordMany()` делает обычный `INSERT` и падает так
же, как на MySQL.

Миграция меняет только колонку типа `text`: уже расширенная вручную остаётся как
есть и не перестраивается. Смена типа перестраивает таблицу и на это время
блокирует запись, поэтому сначала удалите опубликованные сообщения и выберите
спокойное время — см. [UPGRADE.md](UPGRADE.md). Payload в outbox по-прежнему
должен нести ссылку, а не блоб; его ограничивает и `max_allowed_packet`.

> **Точка входа в DI — `MigrationService`, а не класс миграции.**
> Регистрация namespace через `MigrationService::setSourceNamespaces()`, как
> выше, — поддерживаемый рецепт. А определение по самой миграции —
> `M...::class => ['__construct()' => ['table' => ...]]` — не даёт эффекта:
> миграцию создаёт `Injector::make()`, который резолвит аргументы конструктора
> по типу из контейнера и никогда не читает определение контейнера по имени
> создаваемого класса. Задавайте таблицу в params — собранный из них
> `OutboxTableName` и есть то, что `Injector` резолвит по типу, одинаково для
> миграции и для хранилища.

### Запись и обработка

```php
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\Yii3OutboxDb\DbOutboxStorage;

$storage = new DbOutboxStorage(db: $connection);          // ConnectionInterface
$outbox = new Outbox(storage: $storage, clock: $clock);

// request path — durable, no network call to the sink
$outbox->record(type: 'ab.exposure', payload: '{"experiment":"checkout"}');

// worker — атомарно захватить пачку типов одного потребителя и обработать
$claimed = $storage->claimReady(
    now: $now = $clock->now(),                                 // stamps the claim
    readyThresholds: $policy->readyThresholds($now),           // RetryPolicy из ядра
    maxAttempts: $policy->getMaxAttempts(),
    types: ['ab.exposure', 'ab.conversion'],
    limit: 1000,
);
```

### API хранилища

| Метод | Назначение |
|---|---|
| `save(OutboxMessage)` | запись приложения: upsert по `id`. Заменяет строку вместе с её захватом |
| `saveBatch(list<OutboxMessage>)` | один multi-row `INSERT`; это вызывает `Outbox::recordMany()`. Только новые строки: id, который уже сохранён или дважды есть в списке, бросает `DuplicateMessageException` ядра, и из батча не записывается ничего. Внутри вашей транзакции батч идёт под savepoint, поэтому транзакция остаётся рабочей — в том числе на PostgreSQL |
| `claimReady(DateTimeImmutable $now, array $readyThresholds, int $maxAttempts, array $types = [], int $limit = 1000)` | **то, что вызывает воркер.** Атомарно переводит до `limit` готовых строк из `Pending` в `Processing` и возвращает их с токеном захвата, сортировка `priority` DESC, затем `created_at` ASC |
| `findPending(array $types = [], int $limit = 1000)` | read-only список строк в статусе `Pending`, с необязательным фильтром по типу, тот же порядок |
| `release(OutboxMessage): bool` | воркер возвращает захваченное сообщение в `Pending` с его попытками. Один `UPDATE` с условием; `false`, если захват потерян |
| `markFailed(OutboxMessage): bool` | один `UPDATE` с условием в `Failed`; `false`, если захват потерян или строка уже `Published` или `Failed` |
| `markPublished(OutboxMessage)` | `UPDATE` в `Published` — или `DELETE` при `deletePublished: true`. Захват не проверяется |
| `markPublishedBatch(list<OutboxMessage>)` | то же для целого батча одним statement'ом; это вызывает `yii3-outbox-clickhouse` |
| `getById(string $id)` | одно сообщение или `null` |
| `findFailed(array $types = [], int $limit = 1000)` | строки `Failed`, `priority` DESC, затем `created_at` ASC |
| `requeue(OutboxMessage)` | один `UPDATE ... WHERE id = ? AND status = 'failed'`: обратно в `Pending`, попытки и claim сброшены. `false`, если строка уже не `Failed` |
| `stats()` | один запрос `GROUP BY status` → `OutboxStats` |
| `deleteByStatus(OutboxStatus, ?DateTimeImmutable $olderThan = null)` | очистка (например, удалить всё со статусом `Published`), опционально только строки, созданные до `$olderThan`; не нужна при `deletePublished: true` |
| `deleteByAggregate(list<string> $aggregateIds, list<string> $types = [])` | один `DELETE` всего, что outbox хранит о данных агрегатах, в любом статусе |
| `findStaleClaims(DateTimeImmutable $claimedBefore, int $limit = 1000)` | строки, всё ещё `Processing`, чей claim старше порога |
| `releaseStaleClaims(DateTimeImmutable $claimedBefore, int $limit = 1000)` | возвращает такие строки в `Pending`; отдаёт количество |

`DbOutboxStorage` реализует оба интерфейса ядра: `StorageInterface` (первые
девять методов, для приложения и воркера) и `ManageableStorageInterface`
(остальные, для оператора).

#### Backoff больше не доходит до PHP

`Processor` захватывает через `claimReady()`, поэтому сообщение, у которого не
истекла задержка повтора, из таблицы вообще не забирается. Иначе оно было бы
захвачено, отброшено в PHP и тут же записано обратно: две записи на каждое
отложенное сообщение за итерацию и слот в `batchSize`, который мог достаться
готовому.

Дополнительное условие — одно:

```sql
AND (attempts >= :maxAttempts
     OR last_attempt_at IS NULL
     OR last_attempt_at <= :thresholdForItsAttemptCount)
```

`attempts >= :maxAttempts` — не оптимизация. Сообщение с исчерпанными попытками
можно только пометить `Failed`, а `Processor` способен пометить лишь то, что
хранилище ему отдало: отфильтруйте его — и завершить его не сможет никто, оно
навсегда останется `Pending`, невидимое для алерта на `Failed`.

Ни миграции, ни нового индекса это не требует. `idx_<table>_pending`
(`status`, `type`, `created_at`) по-прежнему сужает скан (с 2.6 сортировку
обслуживает `idx_<table>_priority`, см. [Приоритет сообщений](#приоритет-сообщений)); добавленная дизъюнкция — это `OR` по двум колонкам, который целиком
не покрывается ни одним индексом, и вычисляется он на строках, уже отобранных
существующим индексом.

Для эксплуатации меняются две вещи:

- `ProcessingResult::$skipped` теперь `0` — сообщения, которые он считал, больше
  не захватываются. Чтобы знать, сколько ждёт повтора, считайте `Pending`-строки
  со свежим `last_attempt_at`.
- Сообщение с исчерпанными попытками помечается `Failed` на величину до
  `delaySeconds` позже: оно ждёт батча, в который попадёт.

#### `claimReady()` против `findPending()`

`claimReady()` — примитив, который обязан использовать воркер, и именно его
вызывает `Processor`. Он работает внутри транзакции: выбирает id готовых
ожидающих строк, проставляет им `Processing` и случайный токен `claimed_by`,
затем перечитывает ровно те строки, что несут этот токен. Два воркера,
опрашивающие таблицу одновременно, никогда не получат одно и то же сообщение.

`findPending()` — обычное чтение. Ничего не блокируется и не помечается, поэтому
два воркера получат одни и те же строки и опубликуют сообщение дважды.
Используйте его для дашбордов, админок и диагностики — но не как выборку воркера.

Каждое захваченное сообщение обязано получить исход: `markPublished()`,
`markFailed()` или `release()`, чтобы вернуть его в очередь.

#### Исход воркера не создаёт строк и не перезаписывает чужой результат

`save()` — запись приложения. Всё, что пишет воркер, — это `UPDATE` (или
`DELETE`) с `WHERE`, поэтому две прежние ошибки больше невозможны:

| Ситуация | До 3.0 | Сейчас |
|---|---|---|
| `releaseStaleClaims()` забрал захват у медленного воркера, другой воркер опубликовал сообщение, после чего медленный сообщает о повторе или об ошибке | строка возвращалась в `Pending` или становилась `Failed`; при `deletePublished: true` создавалась заново | `release()` и `markFailed()` возвращают `false`: токен захвата в их `WHERE` уже не совпадает |
| приложение удалило строку, пока воркер её доставлял, и доставка не удалась | строка записывалась обратно с прежним payload | под `WHERE` ничего не подходит; строка остаётся удалённой |

Токен — то, что `claimReady()` записал в `claimed_by`; его несёт каждое
захваченное `OutboxMessage` (`getClaimToken()`). `markPublished()` его
намеренно не проверяет — см. [ниже](#подтверждение-батча-и-судьба-отправленного).
`Processor` пишет отклонённый исход в лог как предупреждение и идёт дальше.

#### Удаление того, что outbox хранит о субъекте

```php
$db->transaction(static function () use ($users, $storage, $userId): void {
    $users->forget($userId);
    $storage->deleteByAggregate([$userId]);                     // любой статус
    // или только часть типов: deleteByAggregate([$userId], ['user.exported'])
});
```

Сообщение, которое воркер доставляет в этот момент, ещё может дойти до
потребителя. Вернуться в таблицу оно не может: исход воркера — это `UPDATE`,
который не находит строки.

**Несколько воркеров на MySQL или PostgreSQL: `skipLocked: true`.** Схема с
токеном корректна при любом числе воркеров, но их claim'ы сериализуются на
строчных блокировках: воркер, чьи строки-кандидаты пересекаются с чужими,
ждёт завершения той транзакции (на MySQL — до `innodb_lock_wait_timeout`,
50 с по умолчанию), прежде чем узнает, что строки уже забраны. С флагом
выборка id идёт через `FOR UPDATE SKIP LOCKED`, так что claim сразу берёт
свободное. Ждёт он, только если заблокированы все готовые строки: MySQL и
MariaDB ради сортировки могут заблокировать больше строк, чем лимит, поэтому
claim тогда ищет ещё раз без блокировки. Внутри вашей транзакции он этого не
делает и может вернуть пустой список:

```php
new DbOutboxStorage(db: $connection, skipLocked: true);
// или params: 'skip_locked' => true
```

Только MySQL 8+ и PostgreSQL 9.5+. У SQLite нет `FOR`, и claim отвергается
`NotSupportedException` в момент запроса — в тестовом окружении на SQLite
флаг держите выключенным.

**Пустой ответ означает, что готовых строк не было.** Если другой воркер забрал
все выбранные строки, `claimReady()` выбирает снова, до 100 раз. Внутри вашей
транзакции — до пяти раз, потому что при REPEATABLE READ транзакция всё время
видит одни и те же строки: там пустой ответ может значить и то, что другие
воркеры успели раньше.

**Изоляция на MySQL и MariaDB.** `claimReady()` и
`releaseStaleClaims()` выбирают id и затем обновляют их под guard'ом
(`status = 'pending'`, предикат зависания), который перепроверяет каждую
строку, поэтому на MySQL-драйвере их транзакция идёт в `READ COMMITTED`
независимо от уровня сессии. Под REPEATABLE READ MariaDB 11.6.2+ с
`innodb_snapshot_isolation=ON` (по умолчанию) роняет `UPDATE` ошибкой 1020
"Record has changed since last read", если другое соединение успело изменить
выбранную строку. Внутри уже открытой вами транзакции уровень не выставляется —
`yiisoft/db` не может сменить его там. PostgreSQL и так по умолчанию в
`READ COMMITTED`; SQLite не трогается. Запись в `READ COMMITTED` требует
`binlog_format` `ROW` или `MIXED` (умолчания MySQL и MariaDB), не `STATEMENT`.

#### Восстановление зависших claim'ов

Воркер, убитый между `claimReady()` и записью исхода — SIGKILL под
supervisor или k8s, OOM, таймаут демона, — оставляет свои строки в
`Processing`, и никакая логика повторов их сама не вернёт. `claimReady()` проставляет
`claimed_at`, поэтому брошенный claim отличим от свежего:

```php
$threshold = $clock->now()->modify('-15 minutes');

// Сначала посмотреть — это же и должен отдавать мониторинг.
$stuck = $storage->findStaleClaims($threshold);

// Затем вернуть; они уходят в Pending, не потратив попытку.
$released = $storage->releaseStaleClaims($threshold);
```

Запускайте освобождение из cron или хука supervisor'а с порогом, заведомо
большим самой долгой пачки: освободить claim, который ещё держит живой воркер,
значит доставить сообщение дважды — контракт at-least-once это допускает, но
радости мало. `release()` и `markFailed()` такого воркера после этого
отклоняются, а его `markPublished()` всё равно проходит. Строка в `Processing` без отметки времени считается зависшей —
и та, что осталась от версии старее колонки, и та, что записана через `save()`,
который всегда чистит `claimed_by` вместе с `claimed_at`. Ни одна из них не
удерживается живым claim'ом — ровно об этом и говорит пустой `claimed_by`.

**Сообщение, которое убивает воркер.** `releaseStaleClaims()` не тратит попытку,
поэтому политика повторов не остановит сообщение, на котором воркер каждый раз
падает, например из-за памяти. Оно возвращается бесконечно вместе с сообщениями
из той же пачки. Его id снова и снова появляется в `findStaleClaims()`.
Переведите его в `Failed` вручную, затем верните остальные:

```php
$message = $storage->getById($id);

if ($message !== null) {
    $storage->markFailed($message);
}

$storage->releaseStaleClaims($threshold);
```

Чем меньше пачка, тем меньше соседей задерживается; при пачке из одного
сообщения зависает только оно само, так его и можно найти.

Растущее число `Processing` по-прежнему повод для алерта — но теперь у него
есть и лекарство. `stats()` — способ прочитать его без SQL:

```php
$stats = $storage->stats();           // один запрос GROUP BY
$stats->processing;                   // за чем следит алерт
$stats->failed;                       // за чем следит второй алерт
$stats->oldestPendingAgeSeconds($clock->now());   // насколько отстаёт воркер
```

#### Консольные команды

Три служебные команды — `Console\PurgeOutboxCommand`,
`Console\ReleaseStaleOutboxClaimsCommand`, `Console\RequeueFailedOutboxCommand`
— зарегистрированы для `yiisoft/yii-console` (работают в любом приложении на
Symfony Console; они принимают `ManageableStorageInterface`, который
`config/di.php` биндит на `DbOutboxStorage`):

```bash
./yii outbox:release-stale --claimed-before=15m        # тот самый cron; по умолчанию 15m, --limit=1000
./yii outbox:purge --older-than=7d                     # строки Published, созданные более 7 дней назад
./yii outbox:purge --status=failed --older-than=30d    # или Failed; Pending/Processing никогда не чистятся
./yii outbox:requeue --type=order.created --limit=500  # Failed -> Pending с обнулёнными попытками; по умолчанию все типы
```

Возраст — `<число><единица>` с `s`, `m`, `h` или `d`; некорректный возраст
или лимит завершается `Command::INVALID`, не тронув ни строки. Без
`--older-than` `outbox:purge` удаляет все строки в статусе — поведение до 2.4.

#### Страховка транзакции в разработке

Паттерн outbox держится только тогда, когда `record()` выполняется внутри
бизнес-транзакции, и в production ничто не может это проверить бесплатно. В
разработке и CI цена приемлема:

```php
new DbOutboxStorage(db: $connection, requireTransaction: true);
// или params: 'require_transaction' => true
```

`save()` и `saveBatch()` — то, что вызывают `record()` и `recordMany()`, — тогда
бросают `Exception\OutboxWriteOutsideTransactionException`, если на соединении
не открыта транзакция. Воркера это не касается: он не вызывает ни тот, ни
другой, его исходы идут через `release()`, `markFailed()` и `markPublished()`.
Повторная запись уже существующего id — тоже запись приложения, поэтому
транзакция нужна и ей.

Фильтр `$types` позволяет нескольким потребителям — универсальному `Processor`
и специализированному экспортёру — совместно использовать один outbox.
Поскольку `claimReady()` отдаёт каждое сообщение ровно одному вызывающему, их наборы
типов не должны пересекаться: сообщение, подходящее обоим, дойдёт только до
того воркера, который захватил его первым.

#### Подтверждение батча и судьба отправленного

`markPublished()` — один statement на сообщение. Потребитель, доставляющий батч
целиком — `yii3-outbox-clickhouse` пишет один bulk insert на группу, —
подтверждает всю группу через `markPublishedBatch()`: один
`UPDATE … WHERE id IN (…)` на каждый различный штамп попытки, то есть для
группы, подтверждаемой вместе, — один statement. Каждая строка оказывается
ровно в том виде, в каком её оставил бы `markPublished()`.

Что происходит с подтверждённой строкой — флаг конструктора:

```php
new DbOutboxStorage(db: $connection, deletePublished: true);
// или через config-plugin:
'rasuvaeff/yii3-outbox-db' => ['delete_published' => true],
```

| `deletePublished` | Подтверждённая строка | Очистка |
|---|---|---|
| `false` (по умолчанию) | остаётся как `Published` | `deleteByStatus(OutboxStatus::Published)` из cron |
| `true` | удаляется | не нужна: в таблице только `Pending`/`Processing`/`Failed`, pending-индекс остаётся маленьким |

Флаг действует и на `markPublished()`, поэтому `Processor` и батчевый
экспортёр, делящие одну таблицу, сходятся в том, что в ней лежит. Цена `true` —
аудит отправленного: наблюдайте его на стороне sink (id события в ClickHouse —
это id outbox-строки). At-least-once не меняется в обоих режимах: падение между
записью в sink и подтверждением оставляет строку в `Processing`, освобождение
зависших claim'ов возвращает её в `Pending`, она доставляется повторно и
дедуплицируется ниже по потоку.

Guard `status = 'processing'` и проверка токена захвата в подтверждении
намеренно отсутствуют. Оно выполняется после успешной доставки, поэтому
подтвердить строку правильно в любом состоянии: строку, которую cron
освободил и второй воркер заново захватил, батч первого воркера подтверждает
всё равно, а подтверждению второго воркера остаётся ничего не делать. Guard
лишь оставил бы освобождённую строку на месте — гарантированная вторая
доставка.

### Yii3 DI

config-plugin биндит `StorageInterface` и `ManageableStorageInterface` на один
`DbOutboxStorage` из `config/di.php`. Ядро `rasuvaeff/outbox` конфигурации не
несёт, поэтому этот backend (или само приложение) — их единственный источник.
Имя таблицы задаётся в params:

```php
// config/common/params.php
'rasuvaeff/yii3-outbox-db' => [
    'table' => 'outbox',
    'delete_published' => false,    // true: подтверждённые строки удаляются, cron-очистка не нужна
    'require_transaction' => false, // true в dev/CI: record() вне транзакции бросает
    'skip_locked' => false,         // true на MySQL 8+/PostgreSQL 9.5+ при нескольких воркерах
],
```

Тот же файл регистрирует `outbox:purge`, `outbox:release-stale` и
`outbox:requeue` под `yiisoft/yii-console`.

## Безопасность

- Все значения записываются через параметризованные команды `yiisoft/db`.
- `OutboxRowMapper` валидирует каждую колонку и отбрасывает повреждённые строки
  через `InvalidOutboxRowException` — без молчаливого приведения типов.
- Payload может содержать PII; хранение и очистка — ответственность приложения
  (поможет `deleteByStatus`; `deletePublished: true` удаляет строку в момент
  подтверждения).

## Примеры

Запускаемые скрипты лежат в [`examples/`](examples/).

## Разработка

```bash
make build        # full gate: validate + normalize + require-checker + cs + psalm + test
make cs-fix
make psalm
make test
make test-coverage
make mutation
```

Набор Integration прогоняет каждый сценарий
[`rasuvaeff/outbox-testing`](https://github.com/rasuvaeff/outbox-testing)
на таблице, созданной миграциями: на SQLite и — в job `database-integration` —
на MySQL, MariaDB и PostgreSQL. Локальный запуск описан в [AGENTS.md](AGENTS.md).

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
