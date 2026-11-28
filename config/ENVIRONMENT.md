# Environment variables

Set these in `.env` at the project root (or in the server environment). Never commit real values.

## Existing

| Variable | Purpose |
|---|---|
| `APP_URL`, `APP_ENV`, `APP_NAME`, `APP_TIMEZONE` | Site settings |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Database |
| `PAYSTACK_PUBLIC_KEY`, `PAYSTACK_SECRET_KEY` | Paystack API keys (`pk_live_…` / `sk_live_…`, or test keys) |
| `PAYSTACK_TRANSACTION_CHARGE_PERCENT` | Card processing fee added on top for the payer (default `3`) |

## Added for location posts, transport payments and admin alerts

| Variable | Default | Purpose |
|---|---|---|
| `APP_DOWNLOAD_URL` | *(empty)* | Official app download link used in invitations shared from the app. The app can also be built with `--dart-define=APP_DOWNLOAD_URL=…`, which takes priority. |
| `TRANSPORT_COMMISSION_PERCENT` | `10` | Platform commission on each transport fare. **Admin > Settings** overrides it when set. Allowed range: 0–50. |
| `TRANSPORT_MIN_AMOUNT` | `500` | Smallest transport fare in naira |
| `TRANSPORT_MAX_AMOUNT` | `200000` | Largest transport fare in naira |
| `WALLET_TOPUP_MAX_AMOUNT` | `1000000` | Largest single wallet top-up in naira (minimum is 100) |
| `WITHDRAWAL_MIN_AMOUNT` | `1` | Smallest withdrawal in naira |
| `MAIL_HOST` | *(empty)* | SMTP server, e.g. `smtp.gmail.com`. Admin emails are skipped (and logged) while empty. |
| `MAIL_PORT` | `587` | SMTP port (`587` for `tls`, `465` for `ssl`) |
| `MAIL_ENCRYPTION` | `tls` | `tls` (STARTTLS), `ssl`, or `none` |
| `MAIL_USERNAME` | *(empty)* | SMTP login. For Gmail use an App Password, not the account password. |
| `MAIL_PASSWORD` | *(empty)* | SMTP password |
| `MAIL_FROM_ADDRESS` | `MAIL_USERNAME` | Sender address |
| `MAIL_FROM_NAME` | `HookUp` | Sender name |
| `ADMIN_NOTIFICATION_EMAILS` | *(empty)* | Comma-separated admin alert recipients. The **Support email** from Admin > Settings is always added. |

Example (placeholders only):

```text
APP_DOWNLOAD_URL=https://play.google.com/store/apps/details?id=your.app.id
TRANSPORT_COMMISSION_PERCENT=10
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls
MAIL_USERNAME=alerts@example.com
MAIL_PASSWORD=your-app-password
MAIL_FROM_ADDRESS=alerts@example.com
MAIL_FROM_NAME=HookUp
ADMIN_NOTIFICATION_EMAILS=admin@example.com,second-admin@example.com
```

## Push notifications (existing variables, now also used for activity notifications)

| Variable | Purpose |
|---|---|
| `FIREBASE_CREDENTIALS_PATH` | Path to the Firebase service-account JSON, stored **outside** the web root. Without it, notifications still appear in the app's notification centre but no phone push is sent. |
| `FIREBASE_PROJECT_ID` | Optional; read from the service-account file when empty. |

Schedule `php cron/retry_notification_push.php` every 5 minutes to re-send pushes that failed during a
temporary FCM outage (alongside the existing `cron/send_engagement_notifications.php`).

`PAYSTACK_BASE_URL`, `FIREBASE_OAUTH_TOKEN_URL` and `FCM_API_BASE_URL` exist only for automated tests against mock Paystack / Google servers. Leave them unset in production.

## Paystack dashboard

Set the webhook URL to `https://your-domain/actions/paystack_webhook` and the callback URL to
`https://your-domain/actions/paystack_callback`. Both wallet top-ups and transport payments use them.
