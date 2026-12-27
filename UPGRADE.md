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

## 1.0 -> 1.1

No breaking changes.
