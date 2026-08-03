# Elastic Sender

Bulk HTML email sender for **Cloudways**-hosted PHP apps. Uses the **Elastic Email
REST API v4** (not SMTP), a **MySQL-backed asynchronous queue**, and a
**per-minute cron worker** so large sends never hit a PHP `max_execution_time`
timeout. Supports dynamic `{tag}` replacement, automatic **CSS inlining**, and
RFC-compliant **`List-Unsubscribe`** headers with a one-click unsubscribe endpoint.

---

## How it works

```
 bin/enqueue.php                     bin/dispatch.php  (cron, every minute)
 ───────────────                     ────────────────────────────────────
 1. Inline CSS once  ─┐              1. Reclaim crashed rows
 2. Create campaign   │   MySQL      2. Atomically claim a batch (N rows)
 3. Insert 1 queue    ├─► email_ ◄── 3. Per row: replace {tags}, add
    row per recipient │   campaigns      List-Unsubscribe headers
                      │   email_queue 4. POST to Elastic Email v4 API
                      │   suppressions 5. Mark sent / retry w/ backoff / failed
```

The template (with CSS already inlined) is stored **once** in `email_campaigns`.
Queue rows are lightweight — recipient address plus merge fields — so the list
scales without duplicating the HTML body per recipient. The dispatcher only does
cheap tag replacement at send time.

### Why it can't time out
A single cron run processes at most `DISPATCH_BATCH_SIZE` messages and exits. A
list of any size is drained across many one-minute runs. Nothing runs inside a
web request, so PHP's web timeout never applies.

### Why overlapping runs are safe
- A MySQL **advisory lock** (`GET_LOCK`) means only one dispatcher runs at a time;
  a slow run makes the next minute's run exit immediately.
- Even without it, `claimBatch()` uses a **single atomic `UPDATE ... LIMIT`** that
  stamps a unique run token onto `pending` rows before reading them, so no row can
  be claimed by two workers. (No MySQL 8 `SKIP LOCKED` required — works on MariaDB.)
- Rows stuck in `processing` (worker crash) are reclaimed after
  `LOCK_TIMEOUT_MINUTES`.

---

## Requirements

- PHP **8.0+** with `pdo_mysql`, `curl`, `json`, `dom` extensions
- MySQL 5.7+ / MariaDB 10.2+
- Composer (for the CSS-inlining library)
- An Elastic Email account with an API key scoped to **Email → Send**, and a
  verified sending domain/identity

---

## Setup

```bash
# 1. Install the one dependency (CSS inliner)
composer install

# 2. Configure
cp .env.example .env
#   edit .env — DB creds, ELASTIC_EMAIL_API_KEY, MAIL_FROM_*, UNSUBSCRIBE_*
#   generate the unsubscribe secret:
php -r "echo bin2hex(random_bytes(32));"

# 3. Create the tables
mysql -u YOUR_DB_USER -p YOUR_DB_NAME < schema.sql
```

> The queue works even before `composer install`, but **CSS inlining silently
> no-ops** without the dependency. Install it before creating real campaigns.

---

## Usage

### 1. Queue a campaign

```bash
php bin/enqueue.php \
  --name="August Newsletter" \
  --subject="Hi {first_name}, your August update" \
  --html=examples/template.html \
  --recipients=examples/recipients.csv
```

- `--html` — your template. `<style>` CSS is inlined automatically, once.
- `--recipients` — CSV with a header row. An **`email`** column is required. An
  optional **`name`** column sets the display name. **Every other column becomes a
  merge field** — a `first_name` column powers `{first_name}`.
- Optional: `--from`, `--from-name`, `--reply-to` (default to `.env`), `--text`
  (plaintext template; auto-generated from the HTML if omitted).

Re-running with the same recipients is safe — a unique `(campaign_id, email)` key
makes enqueue idempotent, and suppressed addresses are skipped.

### 2. Dispatch runs automatically via cron

Add a Cloudways **Cron Job** (Application → Cron Job Management), running every
minute:

```
* * * * * /usr/bin/php /home/master/applications/APPNAME/public_html/bin/dispatch.php >> /home/master/applications/APPNAME/logs/dispatch.log 2>&1
```

Replace `APPNAME` and the path with your app's real path (find it under
*Access Details* / *Application Settings* in Cloudways). Use the PHP CLI binary
Cloudways reports (often `/usr/bin/php` or a version-specific path).

You can also run it by hand to test:

```bash
php bin/dispatch.php
```

---

## Dynamic tags

Use `{tag}` anywhere in the **subject**, **HTML**, or **text** template. Available
tags per recipient:

| Tag | Source |
|-----|--------|
| `{email}` | recipient address |
| `{name}` | the CSV `name` column |
| `{first_name}`, `{...}` | any other CSV column, by lowercased header |
| `{unsubscribe_url}` | per-recipient one-click unsubscribe link |
| `{unsubscribe_email}` | your `UNSUBSCRIBE_MAILTO` |

Any `{tag}` with no supplied value is removed, so raw placeholders never ship.

---

## Unsubscribe / deliverability

Every message carries:

```
List-Unsubscribe: <https://yourdomain.com/unsubscribe?e=...&t=...>, <mailto:unsubscribe@yourdomain.com?subject=unsubscribe>
List-Unsubscribe-Post: List-Unsubscribe=One-Click
```

Deploy `public/unsubscribe.php` at your public web root so `UNSUBSCRIBE_URL`
resolves to it. It verifies the HMAC token (keyed with `UNSUBSCRIBE_SECRET`),
adds the address to `email_suppressions`, and handles both a browser click (GET)
and Gmail/Apple one-click (POST). Suppressed addresses are skipped at enqueue and
re-checked at send time.

To suppress an address manually:

```sql
INSERT INTO email_suppressions (email, reason) VALUES ('someone@example.com', 'manual');
```

---

## Configuration reference

See [.env.example](.env.example). Key knobs:

| Key | Meaning |
|-----|---------|
| `DISPATCH_BATCH_SIZE` | messages per cron run — keep below your per-minute send limit |
| `MAX_ATTEMPTS` | tries before a message is permanently `failed` |
| `LOCK_TIMEOUT_MINUTES` | when to reclaim a crashed run's rows |
| `RETRY_BACKOFF_SECONDS` | base for exponential backoff (`base × attempt²`) |

Tune `DISPATCH_BATCH_SIZE` to your Elastic Email plan's rate limit. At 100/minute
you send ~6,000/hour; raise it only as far as your plan and server allow.

---

## Monitoring a send

```sql
SELECT status, COUNT(*) FROM email_queue WHERE campaign_id = 1 GROUP BY status;
```

`pending` → not yet sent · `processing` → in flight · `sent` → delivered to
Elastic Email · `failed` → gave up after `MAX_ATTEMPTS` (see `last_error`) ·
`cancelled` → suppressed before send.

## Project layout

```
bin/enqueue.php          create campaign + load recipients (inlines CSS once)
bin/dispatch.php         per-minute cron worker (claims batch, sends, retries)
public/unsubscribe.php   one-click List-Unsubscribe endpoint
schema.sql               MySQL tables
bootstrap.php            autoload + .env + PDO
src/Config.php           .env loader
src/Database.php         PDO factory (UTC, strict, real prepares)
src/ElasticEmailClient.php   Elastic Email REST API v4 (cURL)
src/TemplateRenderer.php CSS inlining + {tag} replacement + html→text
src/Unsubscribe.php      HMAC tokens + List-Unsubscribe headers
src/CampaignRepository.php   email_campaigns persistence
src/QueueRepository.php  email_queue claim/retry/suppression logic
examples/                sample template + recipients CSV
```
