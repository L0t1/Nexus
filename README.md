# NEXUS CRM

> Chat-to-cart commerce for shops in the Balkans. Messages from WhatsApp, Instagram, Messenger, Telegram and a website chat land in one inbox, become orders, and are tracked through stock, delivery and cash on delivery. Shops can also share hosted order forms.

## Documentation

- **[User guide](./docs/USER_GUIDE.md):** getting started, orders, the inbox, inventory.
- **[Developer guide](./docs/DEVELOPER_GUIDE.md):** architecture, local setup, tenancy, channels (and how to add one), AI, checks, deployment.
- **[Channel evaluation](./docs/CHANNEL_EVALUATION.md):** what email, SMS and Viber would take, with sources.

## Quick start (local development)

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed   # local database only
composer dev                 # server, queue, logs and Vite together
```

**Demo account (local only):** `admin@nexus.test` / `password`. It is refused on production, and the seeder does not run there.

## Checks

```bash
composer test               # PHP tests
composer analyse            # Larastan
vendor/bin/pint --test      # code style
npm test                    # frontend tests
npm run build               # production build
```
