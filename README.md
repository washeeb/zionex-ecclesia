# ZionEX Ecclesia

Church management for one church or a whole denomination: members and attendance, pastoral care and prayer
requests, groups and ministries, events and registration, communication; with paid extras for giving and finance,
projects and tasks, inventory, live stream and podcast, and the member app. Private to SyncLytics.

Plan: [docs/PLAN.md](docs/PLAN.md).

## Development

Needs PHP 8.4, Composer and PostgreSQL 17. Composer installs ZionEX Platform from its private GitHub repo, so it
needs a GitHub token that can read it (`composer config --global github-oauth.github.com <token>`).

```
cd server
composer install
cp .env.example .env && php artisan key:generate     # then fill DB_PASSWORD and ZIONEX_AUDIT_KEY
php artisan migrate
php artisan ecclesia:install "Church name"           # prints the installation code for a licence
php artisan licence:activate <key>
php artisan test
```

The dev server runs on port 8020 (`php artisan serve --port=8020`).
