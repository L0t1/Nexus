# Nexus: developer guide

Nexus is a single Laravel application with a Vue front end served through Inertia. Shops (merchants) sell through chat channels and order forms; the inbox, orders, stock, delivery and analytics all live in this one app.

1. [Stack](#stack)
2. [Local setup](#local-setup)
3. [Checks to run before committing](#checks-to-run-before-committing)
4. [Background processes](#background-processes)
5. [Tenancy and roles](#tenancy-and-roles)
6. [Plans](#plans)
7. [Orders, stock and delivery](#orders-stock-and-delivery)
8. [Messaging and channels](#messaging-and-channels)
9. [Connecting channels](#connecting-channels)
10. [Adding a channel](#adding-a-channel)
11. [AI](#ai)
12. [Analytics](#analytics)
13. [Environment variables](#environment-variables)
14. [Deployment](#deployment)
15. [Troubleshooting](#troubleshooting)

## Stack

- **Backend:** Laravel 13 on PHP 8.3+ (developed on 8.5), Spatie Permission for the `admin` and `agent` roles.
- **Frontend:** Vue 3.5 with Inertia 3, Tailwind CSS 4, Vite 8. The Tailwind forms plugin is not loaded, so form controls need explicit classes (`input-premium`).
- **Database:** PostgreSQL in production (Neon). SQLite for local development and the test suite. MySQL works through `docker-compose.yml`.
- **Queue and scheduler:** the database queue driver by default.

## Local setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed   # local database only
php artisan serve            # terminal 1
npm run dev                  # terminal 2
php artisan queue:work       # terminal 3: sends outbound messages
php artisan schedule:work    # terminal 4: scheduled messages and follow-ups
```

`composer dev` starts the server, a queue listener, the log viewer and Vite together.

**Demo account (local only):** `admin@nexus.test` / `password`. The seeder refuses to run when `APP_ENV=production`, and sign-in and password reset refuse every `@nexus.test` account on production (`App\Support\DemoAccounts`), so these credentials never open a production account.

Never run `migrate:fresh`, `db:wipe` or the seeder against a shared or production database.

## Checks to run before committing

| Check | Command |
| --- | --- |
| PHP tests (SQLite in memory) | `composer test` |
| Static analysis (Larastan level 5, no baseline) | `composer analyse` |
| Code style | `vendor/bin/pint --test` |
| Frontend tests (Vitest) | `npm test` |
| Production build | `npm run build` |

The frontend tests check that every translation key used in the interface exists in English, that Albanian has every English key with the same `{placeholders}`, and that every page and component compiles.

## Background processes

Three processes run in production (see `docker/supervisord.conf`):

- the web server;
- `php artisan queue:work`, which sends outbound messages (`App\Jobs\SendOutboundMessage`) with retries and backoff;
- `php artisan schedule:work`, which runs:
  - `messages:send-scheduled` every minute: sends due scheduled messages once (row lock), or marks them failed with the reason, such as a closed 24-hour reply window;
  - `followups:run` every five minutes: sends follow-up sequences once per conversation and records conversions when an order follows.

Without the worker and the scheduler, replies stay "queued" and nothing scheduled is sent.

## Tenancy and roles

- Records belong to a merchant through `merchant_id` and the `BelongsToMerchant` trait. Its global scope applies **only when a user is signed in**. Public routes (order forms, the chat widget, webhooks), jobs and console commands must use `withoutGlobalScope(MerchantScope::class)` and filter by `merchant_id` themselves. Never `withoutGlobalScopes()`: it also drops `SoftDeletes`, so deleted products, orders and contacts would come back.
- A user's shop is `$user->merchant`: the shop they own, or the one that employs them (`merchant_id`). `Merchant::team()` is the owner plus their agents.
- `admin` manages settings, channels, order forms and deletions; `agent` works the inbox and orders.
- `tests/Feature/CrossTenantRoutesTest.php` sends every signed-in route that takes a record at another shop's record and expects 403 or 404 with nothing changed. A new route with a record parameter must be added to its `PARAMS` list.

## Plans

- Tiers, features and limits live in `config/plans.php`; `App\Support\Entitlements` answers "may this shop do X now" (an expired plan falls back to the default tier).
- Routes are gated with the `feature:<name>` middleware; pages lock what the plan does not include.
- There is no payment provider yet. Apply a sale with `php artisan nexus:plan <merchant id or slug> <starter|pro|ultimate> --months=1` (or `--until=YYYY-MM-DD`). Run it without a tier to see the current plan.

## Orders, stock and delivery

- `App\Enums\OrderStatus` is the state machine: `draft → confirmed → dispatched → in_transit → out_for_delivery → delivered`, with `cancelled` and `returned`. Only `OrderService` changes status (`create`, `transition`, `dispatch`), and every change writes an `OrderEvent`.
- Stock: confirming **reserves**, dispatching **consumes** the reservation, cancelling **releases** it, and a return **restocks** (`InventoryService`, with a `StockMovement` for every change). Variants hold their own stock.
- Orders come from the inbox, the AI draft, manual entry and hosted order forms (`/f/{slug}`). Order forms are public; they validate products against the form, use a per-page-view idempotency token, and send the customer to a signed thank-you URL.
- Order, invoice and return numbers carry the shop's local date.
- Cash on delivery: `Order::codPending()` lists delivered orders whose cash the courier collected but has not yet paid to the shop; a courier settlement closes them.

## Messaging and channels

- **Inbound:** `routes/api.php` webhooks → a processor per provider (`MetaWebhookProcessor`, `TelegramWebhookProcessor`) verifies the signature or secret, normalises the payload to `InboundMessage`, and hands it to `ConversationService`, which de-duplicates by provider message id, finds or creates the contact and conversation, and triggers AI extraction and auto-reply when the plan allows.
- **Outbound:** `OutboundMessageService::send()` stores the message and queues `SendOutboundMessage`, which calls the channel's adapter. Statuses: `queued`, `sent`, `delivered`, `read`, `failed` (with the provider's error, and a retry button), `logged` (manual conversations with no channel), `received` (inbound).
- **Reply windows:** WhatsApp, Messenger and Instagram accept normal replies only within 24 hours of the customer's last message (`Conversation::replyWindow()`). The inbox, scheduled messages and follow-ups all respect it.
- **Website chat:** `public/widget` is a script that calls `/api/widget/{key}/…` (CORS limited to the shop's allowed origins). Replies are stored and fetched by the widget, so they are marked sent directly. Visitor photos go to `POST /api/widget/{key}/attachments` and are stored on the private `local` disk under `webchat/{merchant_id}/`; staff see them through `/inbox/media/{message}`, the visitor through a link signed for an hour. PHP's `upload_max_filesize` must be at least 5M (the widget shrinks large photos first, so 2M usually works).
- **Inbox teamwork:** conversations can be assigned to a team member (`PATCH /inbox/{id}/assign`) and carry internal notes (`conversation_notes`) that are never sent. The list filters by Mine and Unassigned.
- **Search:** use `App\Support\Search::apply($query, $columns, $term)`. It is case-insensitive on PostgreSQL (where `LIKE` is case-sensitive) and treats `%` and `_` literally.

## Connecting channels

Every channel is optional: a shop can run on manual orders, order forms and the website chat without any Meta account.

**Meta (Messenger, Instagram, WhatsApp).** One Meta app serves every shop.

1. Create a Business app at developers.facebook.com and add Facebook Login for Business, Messenger, Instagram and WhatsApp.
2. Set `META_APP_ID`, `META_APP_SECRET`, a long random `META_VERIFY_TOKEN`, and `META_WHATSAPP_CONFIG_ID` (the Embedded Signup configuration).
3. Valid OAuth redirect URI: `https://<host>/auth/meta/callback`.
4. Webhook callback URL: `https://<host>/api/webhooks/meta` with the verify token, subscribed to `messages` for WhatsApp and Instagram. Nexus subscribes each connected Page itself to `messages`, `messaging_postbacks`, `message_deliveries` and `message_reads`.
5. Requested permissions: `pages_show_list`, `pages_messaging`, `pages_manage_metadata`, `pages_read_engagement`, `business_management`, `instagram_basic`, `instagram_manage_messages`, plus WhatsApp's through Embedded Signup. Serving shops other than your own needs Meta App Review, Advanced Access and business verification.

Without `META_APP_SECRET` the webhook answers 503 and processes nothing. Page tokens are exchanged on the server and stored encrypted on the channel.

**Telegram.** The shop creates a bot with @BotFather and pastes its token on the Channels page (Pro and up). Nexus checks it with `getMe`, then calls `setWebhook` with `https://<host>/api/webhooks/telegram/<channel key>` and a random secret that every update must carry in `X-Telegram-Bot-Api-Secret-Token`. `APP_URL` must be the public HTTPS address.

**Website chat.** The Channels page gives a snippet: `<script src="https://<host>/widget/nexus-chat.js" data-nexus-key="<key>" defer></script>`. List the sites allowed to use it (for example `https://shop.example`); requests from other origins are refused. The key identifies the shop only and is safe in page source.
## Adding a channel

1. Add the platform to `App\Enums\Platform` (label and reply window).
2. Implement `App\Channels\Contracts\ChannelAdapter` (`canSend`, `send`, `media`, `disconnect`). Adapters only translate between Nexus and the provider. Throw `ChannelApiException` with a message a shop owner can act on.
3. Register it in `App\Channels\ChannelRegistry`.
4. Add a webhook route in `routes/api.php` and a processor that verifies the provider's signature or secret before anything else, then builds `InboundMessage`s for `ConversationService`.
5. Add the connect flow to `ChannelController` and `Pages/Channels/Index.vue`. Store credentials in the channel's encrypted `credentials` column; they must never be sent to the browser (`Channel::toPublicArray()`).
6. Gate it with a plan feature if it is not in every tier.
7. Tests: signature rejection, inbound de-duplication, outbound success and provider errors (fake the HTTP client), and the cross-tenant route list.
8. Only build against a provider's documented public API. `docs/CHANNEL_EVALUATION.md` has the findings for email, SMS and Viber.

## AI

- `App\Ai\OpenAiClient` makes every model call and records it in `ai_runs`: purpose (`extraction`, `reply`, `suggestion`), model, prompt version, tokens, estimated cost (prices in `config/ai.php`), latency, and status (`succeeded`, `failed`, `invalid`).
- Extraction uses a strict JSON schema and then validates the answer again on the server; an unusable answer is marked `invalid`, costs no credit, and falls back to pattern matching.
- Draft-and-confirm: the inbox's "Draft a reply with AI" fills the reply box. Nothing is sent until the agent presses Send. Auto-reply (Ultimate, switched on per shop) sends replies itself and refuses cut-off or overlong answers.
- Change a prompt → bump its `PROMPT_VERSION` so runs can be compared.
- `php artisan ai:test` checks the configured key (it prints only the key's last four characters).

## Analytics

`App\Services\SalesMetrics` defines the numbers:

- revenue and order counts come from orders that reached `confirmed` and were not cancelled or returned, dated by `confirmed_at`;
- days and months follow the shop's time zone (Settings → time zone);
- return rate = returned ÷ (delivered + returned) for orders that finished in the period.

## Environment variables

| Variable | Needed for | Notes |
| --- | --- | --- |
| `APP_KEY` | Everything | Encrypts sessions and stored channel credentials. Changing it makes stored tokens unreadable. |
| `APP_ENV`, `APP_DEBUG`, `APP_URL` | Everything | `production`, `false`, and the public HTTPS address (webhooks are built from it). |
| `DB_URL` (or `DB_CONNECTION`, `DB_HOST`…) | Everything | PostgreSQL in production. |
| `QUEUE_CONNECTION` | Outbound messages, AI | `database` by default; needs a worker. |
| `MAIL_*` | Password reset, verification | Without mail, reset links cannot be delivered. |
| `REQUIRE_EMAIL_VERIFICATION` | Sign-up | `true` blocks unverified accounts. |
| `PLAN_TRIAL_TIER`, `PLAN_TRIAL_DAYS`, `PLAN_SALES_EMAIL` | Plans | Trial for new shops; the address shown for plan changes. |
| `META_APP_ID`, `META_APP_SECRET`, `META_VERIFY_TOKEN`, `META_WHATSAPP_CONFIG_ID`, `META_GRAPH_VERSION` | Meta channels | Optional. Graph version defaults to v26.0. |
| `OPENAI_API_KEY`, `OPENAI_CHAT_MODEL`, `OPENAI_EXTRACTION_MODEL` | AI | Optional. Without a key, AI features say they are not configured. |
| `FILESYSTEM_DISK` | Uploads | `public` on a persistent disk, or S3, in production (see Troubleshooting). |
## Deployment

- `Dockerfile` builds one image. `docker/start.sh` caches config, routes and views, runs `php artisan migrate --force` (additive migrations only; never `migrate:fresh`), then starts Apache, the queue worker and the scheduler under supervisord. Set `PROCESS_ROLE=web` to run only Apache when the worker and scheduler run elsewhere.
- `render.yaml` describes the Render service: `APP_ENV=production`, `APP_DEBUG=false`, a generated `APP_KEY`, and `DB_URL` for the Neon PostgreSQL database. A free Render instance sleeps when idle, and so do its queue worker and scheduler.
- Set these secrets in the host's dashboard, never in the repository: `APP_KEY`, `DB_URL`, `META_APP_ID`, `META_APP_SECRET`, `META_VERIFY_TOKEN`, `META_WHATSAPP_CONFIG_ID`, `OPENAI_API_KEY`, and the mail settings.
- Every response carries hardening headers (`App\Http\Middleware\SecurityHeaders`); session cookies are `secure` unless `SESSION_SECURE_COOKIE=false`.

## Troubleshooting

| Symptom | Cause and fix |
| --- | --- |
| Replies stay "queued" | No queue worker. Run `php artisan queue:work` (the container does this unless `PROCESS_ROLE=web`). |
| Scheduled messages or follow-ups never go out | No scheduler. Run `php artisan schedule:work`. |
| A message fails with "outside the 24-hour window" | The customer last wrote more than 24 hours ago. Wait for them to write, or use an approved WhatsApp template outside Nexus. |
| Meta webhook verification fails | `META_VERIFY_TOKEN` differs from the one in the Meta app, or the URL is not `https://<host>/api/webhooks/meta`. |
| Meta webhooks return 503 or 403 | 503: `META_APP_SECRET` is not set, so signatures cannot be checked. 403: the secret does not match the Meta app. |
| Telegram messages do not arrive | `APP_URL` is not the public HTTPS address; reconnect the bot after fixing it so the webhook is set again. |
| The website chat bubble does not appear | The site's origin is not in the allowed list, or the snippet's key belongs to a deleted channel. Check the browser console. |
| AI buttons say "not configured" | `OPENAI_API_KEY` is empty; `php artisan ai:test` checks it. |
| AI says no credits left | The plan's monthly AI credits are used up; they reset on the 1st in the shop's time zone. |
| Product or chat images disappear after a deploy | The container disk is temporary. Use a persistent disk or S3 for `FILESYSTEM_DISK`. |
| Pages are blank in local development | A stale `public/hot` file from an old `npm run dev`; delete it. |
| A user cannot sign in as `admin@nexus.test` on production | Intended: demo accounts are refused outside local environments. |