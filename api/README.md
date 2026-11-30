# HookUp REST API

All endpoints return JSON and live under `/api`.

## Authentication

Register:

```http
POST /api/users.php?action=register
Content-Type: application/json
```

Login:

```http
POST /api/users.php?action=login
Content-Type: application/json
```

Use the returned token on protected requests:

```http
Authorization: Bearer YOUR_TOKEN
```

## Table Endpoints

Each database table has a matching endpoint file:

- `users.php`
- `profiles.php`
- `profile_media.php`
- `user_verifications.php`
- `interests.php`
- `profile_interests.php`
- `matches.php`
- `conversations.php`
- `conversation_members.php`
- `messages.php`
- `posts.php`
- `post_reactions.php`
- `post_comments.php`
- `wallet_accounts.php`
- `gift_catalog.php`
- `gift_purchases.php`
- `wallet_transactions.php`
- `wallet_topups.php`
- `withdrawal_requests.php`
- `dates.php`
- `reports.php`
- `settings.php`

Most table endpoints support:

- `GET /api/table.php`
- `GET /api/table.php?id=1`
- `POST /api/table.php`
- `PATCH /api/table.php?id=1`
- `DELETE /api/table.php?id=1`

Important app actions:

- `GET /api/profiles.php?action=discovery`
- `GET /api/profiles.php?action=public`
- `GET /api/posts.php?action=feed`
- `POST /api/matches.php?action=match`
- `GET /api/matches.php?action=mine`
- `POST /api/conversations.php?action=direct`
- `GET /api/conversations.php?action=mine`
- `GET /api/messages.php?action=conversation&conversation_id=1`
- `POST /api/messages.php`
- `POST /api/post_reactions.php`
- `DELETE /api/post_reactions.php?post_id=1`
- `GET /api/post_comments.php?action=for_post&post_id=1`
- `GET /api/wallet_accounts.php?action=mine`
- `POST /api/wallet_accounts.php?action=convert_gifts`
- `GET /api/wallet_transactions.php?action=mine`
- `POST /api/wallet_topups.php?action=fund`
- `POST /api/gift_purchases.php?action=send`
- `GET /api/gift_purchases.php?action=conversation&conversation_id=1`
- `POST /api/withdrawal_requests.php?action=request`
- `GET /api/dates.php?action=upcoming`

Post locations:

- `GET /api/locations.php` - countries, states (regions) and LGAs (localities)
- `GET|POST /api/locations.php?action=mine` - read or save your location (`country_code`, `region`, `locality`)
- `POST /api/posts.php?action=create` - `body`, optional image `post_media`, and `audience` = `general` (default) or `location` with `target_country_code`, optional `target_region`, optional `target_locality`
- `POST /api/posts.php?action=audience&id=1` - change who can see your post (same audience fields)
- `GET /api/posts.php?action=feed` - only returns posts the caller may see

Transport payments (escrow, Paystack):

- `GET /api/transport_payments.php?action=quote&amount=5000` - commission, processing fee and net amount
- `POST /api/transport_payments.php?action=initiate` - `recipient_id`, `amount`, optional `conversation_id`; returns `authorization_url`
- `POST /api/transport_payments.php?action=verify` - `id`; re-checks the payment with Paystack
- `GET /api/transport_payments.php?action=mine` - payments you made or received
- `POST /api/transport_payments.php?action=confirm_arrival` - recipient only; `id`, `code` (from the payer)
- `POST /api/transport_payments.php?action=dispute` - `id`, `reason`
- `POST /api/transport_payments.php?action=cancel` - payer only, unpaid payments
- `POST /api/transport_payments.php?action=initiate` with `funding_source: "wallet"` (and an
  `idempotency_key`) - pays from the available wallet balance: the fare is deducted and held at once
  (status `awaiting_arrival`, no card fee). `201` new, `200` with `duplicate: true` for a repeated key.
- `POST /api/transport_payments.php?action=accept` - recipient only; `id`. Claims the payment; the
  payer can no longer reverse it.
- `POST /api/transport_payments.php?action=reverse` - payer only; `id`. Allowed only 24 hours after
  `paid_at` (server clock) while the payment is awaiting arrival and not accepted. The fare returns to
  the payer's available balance (also for card payments; the card fee is not refunded).
- Each payment row includes `funding_source`, `accepted_at`, `reversed_at`, `reversible_at`,
  `reversal_status` (`locked`, `available`, `accepted`, `closed`), `seconds_until_reversible`
  (from the server clock: count it down, don't compare with the device clock), `can_reverse` and
  `can_accept`.

Times: every `*_at` value in API responses is ISO 8601 UTC, e.g. `2026-11-28T19:22:08Z`. Convert to
the user's time zone for display.

Notifications:

- `GET /api/notifications.php?action=list&limit=30&before_id=…` - notification centre, newest first, with `unread_count`
- `GET /api/notifications.php?action=unread_count`
- `POST /api/notifications.php?action=read` - `ids` (array); omit to mark all read
- `GET|POST /api/notifications.php?action=preferences` - `messages`, `social`, `transactions`, `engagement` (booleans, phone push only)
- `GET /api/posts.php?action=show&id=1` - one post (404 when outside the viewer's location)

Wallet (same records as the website Wallet page):

- `GET /api/wallet_accounts.php?action=overview` - available balance, unreleased transport funds, transport fares held from your wallet (`held_transport`), pending withdrawal, gift balance, total funded/withdrawn, ledger (with references), withdrawals, top-ups
- `POST /api/wallet_topups.php?action=fund` - `amount`; returns the Paystack checkout. Credited only after server-side verification with Paystack
- `POST /api/wallet_topups.php?action=verify` - `reference` (your own top-up); re-checks with Paystack, credits at most once
- `POST /api/withdrawal_requests.php?action=request` - `amount`, `payout_method`, `payout_details`, `idempotency_key` (recommended: one random key per request, reused for retries; a repeat returns the original request with `duplicate: true`)
- `POST /api/wallet_accounts.php?action=convert_gifts` - `amount`

`gift_catalog` is read-only for members.

Wallet privacy:

- `GET /api/wallet_accounts.php?action=summary&user_id=1` - another member's balances only when they made them public (`visible: false` otherwise); the owner and admins always see them
- `POST /api/wallet_accounts.php?action=privacy` - `show_wallet_balance` (boolean)

App settings:

- `GET /api/app_config.php` - public settings (download link, transport commission and limits)

`wallet_accounts`, `wallet_topups` and `withdrawal_requests` are read-only through the generic table
endpoints for members; balances change only through the actions above.


Profile media and Recent Videos:

- `POST /api/profile_media.php?action=upload` - multipart `media_file` (JPG/PNG/WEBP/GIF up to 8MB,
  MP4/WEBM/MOV up to 50MB), optional `caption` (180 chars) and `visibility` (`public`/`private`).
  Same checks and storage as the website's profile media form.
- `GET /api/profile_media.php?action=recent_videos&limit=20&before_id=` - public videos shared in the
  last 24 hours, newest first, with the owner's name, username and photo, `expires_at` and
  `seconds_left`. Videos leave this list after 24 hours; nothing is deleted. Owners whose personal page
  is "Only me" are not listed; "Matched users only" owners are listed only for their matches.

Paging:

- `GET /api/profiles.php?action=discovery&limit=12&offset=0&seed=123` - keep the same `seed` while
  increasing `offset` to page through one shuffled list without duplicates (without `seed` the order is
  random each time, as before).
- `GET /api/matches.php?action=mine&limit=20&offset=0&city=` - optional paging (limit up to 50);
  without `limit` every match is returned, as before.
