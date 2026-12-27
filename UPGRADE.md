# Upgrade guide

## 1.1 -> 1.2

No breaking changes. 1.2.0 adds one migration, `elgibor_sequences` (used by `Numbering\Sequence`), which the
service provider loads:

```bash
php artisan migrate
```

To keep the migration in the app instead (custom connection, review process), publish it and stop the provider
from loading it:

```bash
php artisan vendor:publish --tag=elgibor-migrations
```

```php
// config/elgibor.php
'numbering' => ['migrations' => false],
```

On MySQL older than 8.0.17 the table uses `utf8mb4_bin` (no `utf8mb4_0900_bin` there): counter keys and tenants that
differ only by trailing spaces share a counter. Case is still compared exactly. MySQL 8.0.17+, MariaDB, PostgreSQL
and SQLite compare exactly.

## 1.0 -> 1.1

No breaking changes.
