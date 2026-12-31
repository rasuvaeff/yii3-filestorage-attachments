# Yii3 Filestorage Attachments

`rasuvaeff/yii3-filestorage-attachments` предоставляет сервис связей файлов
Yii3 Filestorage с произвольными владельцами. Он покрывает обычный сценарий
полиморфных вложений без зависимости от Active Record.

## Установка

```bash
composer require rasuvaeff/yii3-filestorage-attachments
```

Пакет требует `rasuvaeff/yii3-filestorage` `^1.0` и
`rasuvaeff/yii3-filestorage-db` `^1.0`. Он работает на базах данных, которые
поддерживает `-db`, — это закрытый список: SQLite, MySQL 8.0.17+, MariaDB 10.4+
и PostgreSQL (CI гоняет MySQL 8.4, MariaDB 11.8 и PostgreSQL 17). Сначала
примените миграции `-db`, затем зарегистрируйте namespace миграций этого
пакета:

```php
MigrationService::class => [
    'setSourceNamespaces()' => [[
        'Rasuvaeff\\Yii3FilestorageDb\\Migration',
        'Rasuvaeff\\Yii3FilestorageAttachments\\Migration',
    ]],
],
```

Config plugin предоставляет `AttachmentTableName` и `Attachments`. Контракт
`FileScopeProviderInterface` он не связывает: приложение с tenant-моделью
связывает его один раз, и тот же provider используют `yii3-filestorage-db`.

## Использование

```php
$attachments->attach(
    file: $file,
    ownerType: 'order',
    ownerId: (string) $orderId,
    role: 'invoice',
);

$invoices = $attachments->forOwner(
    ownerType: 'order',
    ownerId: (string) $orderId,
    role: 'invoice',
);
```

Владелец — это три строки, они сравниваются побайтно и ограничены в байтах, а
не в символах:

| Аргумент | Не больше | Примечания |
|---|---|---|
| `ownerType` | 128 байт | Непустой, без NUL-байта |
| `ownerId` | 191 байт | Непустой, без NUL-байта |
| `role` | 64 байта | Непустой, без NUL-байта; `'default'`, если не указан |

Всё остальное — `InvalidArgumentException` до обращения к базе. Файл, который
нельзя привязать, — другая ошибка, и у неё своё исключение,
`Exception\FileNotAttachableException` (тоже `InvalidArgumentException` и
член семейства `FilestorageException` ядра): `attach()` и `sync()` бросают
его, когда файл не виден в текущем scope — его нет, он принадлежит другому
тенанту или передан под другим написанием id, — и когда файл удалили между
этой проверкой и вставкой; тогда исключение драйвера лежит в нём как
предыдущее.

`attach()` идемпотентен и возвращает `false`, если такая связь уже есть.
`forOwner()` возвращает `list<Attachment>` в порядке добавления; без `role`
возвращаются все роли. `detachOwner()` удаляет все связи владельца, его нужно
вызывать из lifecycle приложения или Active Record перед удалением владельца.

«Ровно один счёт на заказ» — это `sync()`: замена набора файлов роли в одной
транзакции, чтобы обрыв между attach и detach не оставил два счёта вместо
одного:

```php
$result = $attachments->sync(
    files: [$newInvoice],
    ownerType: 'order',
    ownerId: (string) $orderId,
    role: 'invoice',
);
// ['added' => 1, 'removed' => 1]
```

Связи с файлами не из списка удаляются, недостающие добавляются — всё в одной
транзакции базы. Выжившие связи сохраняют порядок добавления (порядок списка —
не порядок сортировки; колонки сортировки намеренно нет), и каждый файл обязан
быть виден в текущем scope до первой записи.

Конкурентность: синхронизации одной роли идут по очереди, и набор определяет
та, что закоммитилась последней.

- **PostgreSQL**: `sync()` держит advisory lock на роль до конца транзакции.
  Внутри своей транзакции вызывайте его при READ COMMITTED (это уровень по
  умолчанию): при REPEATABLE READ он работает со снимком, с которого началась
  ваша транзакция, и не видит связей соседнего вызова.
- **MySQL, MariaDB**: delete блокирует строки роли. Две одновременные
  синхронизации пустой роли обычно кончаются тем, что одна падает с deadlock
  (ошибка 1213). Она ничего не записала; повторите вызов. Так при REPEATABLE
  READ, это уровень по умолчанию. При READ COMMITTED в пустой роли нечего
  блокировать, и остаются оба набора: выстраивайте такие вызовы в очередь сами.

У таблицы есть настоящий внешний ключ на `filestorage_file`, поэтому удаление
строки файла автоматически удаляет связи. Универсальный внешний ключ на
таблицу владельца невозможен и намеренно не создаётся.

> **Пререквизит SQLite:** SQLite применяет `ON DELETE CASCADE` только когда
> каждое соединение включает `PRAGMA foreign_keys = ON`. Пакет не настраивает
> переданные ему соединения — включите pragma в конфигурации соединения
> приложения. В PostgreSQL каскад работает по умолчанию.

> **PostgreSQL и SQLite: каскаду нужен индекс по `file_id`.**
> `M261227000000AddFilestorageAttachmentFileIdIndex` (0.6.2) добавляет
> `idx_<table>_file_id` по `(file_id)`. До неё ни один индекс не начинался с
> этой колонки — `idx_<table>_file` это `(scope_id, file_id)`, в уникальном
> ключе она последняя, — поэтому удаление файла читало всю таблицу связей,
> чтобы найти его связи. После обновления выполните `migrate:up`. Миграция
> ничего не добавляет там, где индекс уже начинается с `file_id`: на MySQL и
> MariaDB, которые сами индексируют внешний ключ, и там, где вы создали его
> вручную. На PostgreSQL обычный `CREATE INDEX` блокирует запись в таблицу на
> время построения; для большой нагруженной таблицы создайте его заранее:
> `CREATE INDEX CONCURRENTLY idx_filestorage_attachment_file_id ON
> filestorage_attachment (file_id)` — миграция тогда только отметит себя
> применённой.

> **MySQL:** он игнорирует `REFERENCES` на уровне колонки в миграции
> таблицы, поэтому ограничение создаёт следующая миграция
> `M261127000000AddFilestorageAttachmentFileForeignKey`. Перед этим она
> **удаляет связи, чей файл уже не существует**: на установке, где миграция
> таблицы применена раньше, каждый удалённый с тех пор файл оставил свои связи.
> Вывод миграции показывает число удалённых строк (`Deleted N rows`); если они
> нужны, сначала сделайте резервную копию таблицы. Атомарной она быть не может:
> MySQL фиксирует `DELETE` до `ALTER TABLE`, и если добавить ограничение не
> удалось, удалённые связи останутся удалёнными. На SQLite, PostgreSQL и
> MariaDB 10.5+ — она создаёт внешний ключ из клаузы колонки — миграция находит
> ограничение и ничего не делает.

> **MySQL/MariaDB по умолчанию сравнивают без учёта регистра.** Владельцы `aB` и
> `Ab` были там одним владельцем: `forOwner()` показывал, а `detachOwner()`
> удалял связи другого. `M261128000000MakeFilestorageAttachmentKeysCaseSensitive`
> (0.6.0) переводит `scope_id`, `owner_type`, `owner_id` и `role` в бинарную
> NO PAD collation — `utf8mb4_0900_bin` на MySQL 8.0.17+, `utf8mb4_nopad_bin`
> на MariaDB, — так что значимы регистр, акценты и хвостовые пробелы: владельцы
> `42` и `42 ` — два владельца (`utf8mb4_bin` — PAD SPACE и сделала бы их
> одним). В MySQL старше 8.0.17 такой collation нет, и миграция там бросает
> исключение. После обновления выполните `migrate:up`; она пересобирает таблицу
> и на это время блокирует запись в неё (см. `UPGRADE.md`). На SQLite и
> PostgreSQL, где сравнение и так точное, она ничего не делает.

> **Id файлов сравниваются побайтно.** У `file_id` та же collation, что у
> `filestorage_file.id`, — внешнему ключу нужны одинаковые стороны, — а на
> MySQL и MariaDB она не различает регистр и акценты. `File` с id `ABC`,
> переданный в `attach()`, привязывался как файл `abc`, а `detach()` для `ABC`
> удалял связь файла `abc`. С 0.6.1 `attach()` и `sync()` отклоняют файл, чей
> id не совпадает в точности с id видимого файла
> (`FileNotAttachableException`), `detach()` удаляет только связь ровно с этим
> id, а `forOwner()` никогда не показывает связь под другим написанием id
> файла. Миграции для этого нет. На этих серверах два id файла, отличающиеся
> только регистром, по-прежнему не могут существовать одновременно (см.
> `yii3-filestorage-db`); встроенные генераторы id выдают UUID в нижнем
> регистре, так что столкнуться с этим может только собственный генератор.

## Имена таблиц и scope

При конфликте имён настройте параметры
`rasuvaeff/yii3-filestorage-attachments.attachmentTable` и `tablePrefix`.
Миграция и runtime используют один типизированный `AttachmentTableName`.

`tablePrefix` у этого пакета свой: `tablePrefix` пакета
`rasuvaeff/yii3-filestorage-db` **не** наследуется. Установка, которая задаёт
префикс таблицам файлов, должна задать тот же префикс и здесь, иначе таблица
связей будет создана без него:

```php
// config/common/params.php
'rasuvaeff/yii3-filestorage-db' => ['tablePrefix' => 'app_'],
'rasuvaeff/yii3-filestorage-attachments' => ['tablePrefix' => 'app_'],
```

Внешний ключ сам следует за именем таблицы файлов из `-db` — миграция берёт
его из `FileTableName`.

Без scope provider связи используют внутренний пустой ключ scope. При наличии
`FileScopeProviderInterface` каждая операция ограничена текущим scope, а файл
можно привязать только если он виден в этом scope. Привязанный провайдер,
вернувший `null`, — это тенант, который не определился: каждый метод бросает
`MissingScopeException` из `yii3-filestorage-db`, а не переходит на пустой
ключ (до 0.6.0 переходил, и поиск файла шёл без тенантного предиката).
`forOwner()` читает файлы владельца одним запросом со scope
(`DbRepository::findMany()`), а не по запросу на связь.

## Проверка

```bash
make build
make test-integration
make rector
```

Интеграционный suite применяет настоящие миграции `yii3-filestorage-db` и
attachments на SQLite и проверяет документированный путь миграций. Тот же suite
гоняется на MySQL или PostgreSQL, если `FILESTORAGE_TEST_DB` называет сервер (CI
гоняет оба); образу нужны `pdo_mysql`/`pdo_pgsql`, которых нет в `composer:2`:

```bash
docker run --rm --network host -v "$PWD":/app -w /app \
  -e FILESTORAGE_TEST_DB=mysql -e FILESTORAGE_TEST_MYSQL_PORT=3306 \
  <php-image-with-pdo_mysql-and-pdo_pgsql> vendor/bin/testo --suite=Integration
```
