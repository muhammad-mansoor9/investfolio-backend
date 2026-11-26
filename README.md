# PSX Backend

Laravel 10 REST API, Filament admin panel (`/admin`) and MCP server (`/mcp`) for the Investfolio PSX analysis platform. The Next.js frontend lives in `../psx-react`.

- Developer guide (stack, auth, billing, cache hooks, env, testing): [`CLAUDE.md`](CLAUDE.md)
- Project overview: [`../CLAUDE.md`](../CLAUDE.md)
- Database schema (no migrations): [`../schema.sql`](../schema.sql)

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan serve              # http://127.0.0.1:8000
php vendor/bin/phpunit         # tests run against a local psx_test database only
```
