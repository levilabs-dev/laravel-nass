# Changelog

All notable changes to `levilabs/laravel-nass` will be documented in this file.

## Unreleased

### Added

- NASS E-Payment Gateway portal flow: login, create transaction, status check, notify callback parsing.
- Nass Wallet merchant flow: login (`grantType`), initTransaction, checkTransaction (`transactionStatus` mapping), checkout URL builder (`transactionId` or `id` query param), callback verification via `parseCallback`.
- Basic auth header accepts raw base64 or full `Basic …` value; wallet API retries once on HTTP 401 after clearing cached token.
- Cached bearer tokens per merchant, DTOs, events, optional persistence tables, and sync commands.
- Pest tests, PHPStan level 8, GitHub Actions CI matrix (Laravel 11–13).

### Fixed

- **Security:** `NassGatewayPayment::parseCallback()` no longer trusts the unsigned notification. It confirms the result with `status()` first, and accepts an optional merchant key.
- Transaction creation is never retried, and failed retries throw the package exception instead of Laravel's `RequestException`.
- The gateway gets a new token once when the cached one is rejected with HTTP 401.
- `create()` throws when NASS returns no payment URL.
- Sync commands check the least recently checked rows first, so rows that keep failing no longer block newer ones.
- Wallet status checks keep the stored `order_id` when NASS does not return one.
- Payment URLs, checkout URLs, and wallet tokens are stored as `text`. Run `php artisan migrate`.
- Order ids are encoded in the status URL.
