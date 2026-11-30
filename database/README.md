# HookUp Database

Import these files in order:

```sql
SOURCE database/schema.sql;
SOURCE database/seed.sql;
```

For an existing database created before the gender/preference update, run:

```sql
SOURCE database/migration_2026_10_12_profiles_gender.sql;
```

For an existing database created before the wallet/gift update, run:

```sql
SOURCE database/migration_2026_10_12_wallet_gifts.sql;
```

For an existing database created before profile media, profile privacy, and naira gift pricing, run:

```sql
SOURCE database/migration_2026_10_12_profile_media_naira.sql;
```

For Paystack wallet funding and uploaded post/profile media, run:

```sql
SOURCE database/migration_2026_10_12_paystack_uploads.sql;
```

For phone, address, and Nigeria NIN account verification, run:

```sql
SOURCE database/migration_2026_10_12_user_verifications.sql;
```

For online profile indicators, run:

```sql
SOURCE database/migration_2026_10_13_user_presence.sql;
```

Paystack wallet funding needs these environment values or matching entries in `config/config.php`:

```text
PAYSTACK_PUBLIC_KEY=pk_test_or_live_key
PAYSTACK_SECRET_KEY=sk_test_or_live_key
PAYSTACK_TRANSACTION_CHARGE_PERCENT=3
```

Set the Paystack webhook URL to:

```text
https://your-domain.example/actions/paystack_webhook
```

Default local accounts use the password `password123`:

- `admin@hookup.local`
- `alex@example.com`

For production, create a dedicated MySQL user with only the privileges this database needs, update `config/config.php`, and replace all seeded passwords.

For engagement push notifications (requires the online-indicator migration above), and to make
existing upload URLs host independent, run:

```sql
SOURCE database/migration_2026_11_25_push_notifications.sql;
```

For location-targeted posts (country / state / LGA) and escrowed transport payments, run:

```sql
SOURCE database/migration_2026_11_28_post_locations_transport.sql;
```

It adds location columns to `profiles` and `posts`, creates `transport_payments`, and adds the
`transport_received` wallet ledger type. Existing posts stay visible to everyone. New environment
variables are listed in `config/ENVIRONMENT.md`.

For the notification centre (in-app + push for messages, likes, comments, matches, payments, wallet and
account events) and wallet balance privacy, run after the two migrations above:

```sql
SOURCE database/migration_2026_11_29_notifications_wallet_privacy.sql;
```

It creates `notifications`, adds per-category push preferences to `users`, and adds
`profiles.show_wallet_balance` (hidden by default).

For the wallet security audit (ledger references, withdrawal idempotency keys and reviewer, and
database CHECKs on withdrawal and top-up amounts), run:

```sql
SOURCE database/migration_2026_11_30_wallet_audit.sql;
```

For transport payments from the wallet, recipient acceptance and payer reversal (new
`transport_payments` columns `funding_source`, `idempotency_key`, `accepted_at`, `reversed_at`, the
`reversed` status, and the `transport_payment` / `transport_reversal` ledger types), run:

```sql
SOURCE database/migration_2026_12_01_transport_reversal.sql;
```

### Timestamps are UTC (run once)

Every `DATETIME` is now stored and compared in UTC: `app/Database.php` sets the connection
`time_zone` to `+00:00`, the API sends ISO 8601 UTC (`2026-11-28T19:22:08Z`) and the website and
app convert to the viewer's time zone (WAT for Nigeria). Rows written before this release are in
the database server's old local time, so convert them once, **right after uploading the new code**:

```sh
php database/migrate_timestamps_to_utc.php           # dry run: shows the detected zone and tables
php database/migrate_timestamps_to_utc.php --apply   # converts every DATETIME column, once
```

It uses the server's own zone rules (daylight saving included), converts all `DATETIME` columns of
a table in one statement (so `ON UPDATE CURRENT_TIMESTAMP` columns are converted, not reset), runs
in one transaction, and records `timestamps_utc_migrated_at` in `settings` so it can never run
twice. If the old zone can't be detected, pass it, for example `--from=-05:00`.
