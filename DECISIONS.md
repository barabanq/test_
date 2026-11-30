# Architecture & Design Decisions

## 1. Money Safety & `externalTrxId` Design
- **Two-layer idempotency:**
  1. **Database constraint:** `charge_attempts` has a `UNIQUE(subscriber_id, billing_date)` index. It is physically impossible to persist two charge records for the same subscriber on the same billing day.
  2. **Deterministic `externalTrxId`:** `dp_` + first 24 hex chars of `sha256("{subscriberId}|{billingDate}")`.
- If a network timeout or retry occurs, the exact same `externalTrxId` is sent to the Platform. If the first request already succeeded on the carrier side, the Platform responds with `E1337` (Duplicate) instead of charging twice.
- The key never leaks raw MSISDNs into logs or external references.

## 2. Error Classification & Retry Policy
- **`S1000` (Success):** Mark `SUCCESS`, reset `grace_attempts = 0`, persist `referenceId`, send receipt SMS.
- **`E1337` (Duplicate):** Terminal non-retryable. Mark `DUPLICATE` — never retry.
- **`E1308` (Permanent error):** Terminal non-retryable. Mark `PERMANENT_FAILED` and immediately transition subscriber to `SUSPENDED`.
- **`E1326` (Insufficient balance — transient):** Mark `RETRYABLE_FAILED` and increment `grace_attempts`. Subscriber stays `ACTIVE` for up to 3 attempts (`CARRIER_MAX_GRACE_ATTEMPTS`), allowing future billing runs to retry once they top up; after 3 failures, transitions to `SUSPENDED`.
- **`E1318` (Throttle) & network 5xx/timeouts:** Bounded in-flight retry (up to 3 attempts) with exponential backoff using the **same** `externalTrxId`.

## 3. Opt-out (`STOP`) vs In-Flight Charge Race
- `BillingService::chargeSubscriber` acquires a row-level lock (`SELECT ... FOR UPDATE`) on `subscribers` and `charge_attempts` before initiating any HTTP call, re-checking `status === ACTIVE`.
- The DB transaction commits (`PENDING` row created) **before** the HTTP call so DB connections are not held open across network I/O.
- **Known gap:** If `STOP` arrives during the milliseconds an HTTP Direct Debit packet is already in flight over TCP, the carrier may still complete that charge. In that case we still record the charge for financial audit, keep the subscriber `INACTIVE`, and never charge or retry them again.

## 4. Masked MSISDN & Security
- `subscriberId` is validated as `^tel:[A-Za-z0-9:_\-.]+$` and stored as an opaque `VARCHAR(128)` — no phone-number parsing or integer casting.
- `CARRIER_APP_ID` and `CARRIER_PASSWORD` come strictly from environment variables and are stripped via `Arr::except` before any error logging.

## 5. Deliberately Out of Scope
- Production web server (Nginx + PHP-FPM) — `php artisan serve` is used for a clean single-command local setup.
- Distributed queue workers (Redis/Horizon), auth/SSO, DLR handling, USSD, multi-currency, and frontend UI.
