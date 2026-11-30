# Daily Pass — Carrier-Billing Daily Subscription

Paid daily subscription service (`service/`, PHP 8.4 + Laravel + PostgreSQL) with a local Carrier Platform mock (`platform-mock/`, PHP 8.3 + SQLite).

## Quick Start

```bash
docker compose up --build
```

- **Subscription Service:** `http://localhost:8080`
- **Platform Mock:** `http://localhost:8082`

Migrations run automatically on container startup. No local PHP/Composer required.

## Run Automated Tests

```bash
docker compose exec service php artisan test
```

## Demo Scenarios (curl)

### 1. Opt-in (F1) & Welcome SMS
```bash
curl -s -X POST http://localhost:8080/api/subscriptions/opt-in \
  -H "Content-Type: application/json" \
  -d '{"subscriberId":"tel:1000000001"}'

curl -s http://localhost:8082/mock/sms
```

### 2. Daily Charge Success & Idempotency (F3)
```bash
curl -s -X POST http://localhost:8080/api/admin/billing/run \
  -H "Content-Type: application/json" \
  -d '{"date":"2026-11-30"}'

curl -s -X POST http://localhost:8080/api/admin/billing/run \
  -H "Content-Type: application/json" \
  -d '{"date":"2026-11-30"}'

curl -s http://localhost:8082/mock/charges
```

### 3. Insufficient Balance (`E1326`) vs Permanent Error (`E1308`)
```bash
curl -s -X POST http://localhost:8080/api/subscriptions/opt-in -H "Content-Type: application/json" -d '{"subscriberId":"tel:1000000002"}'
curl -s -X POST http://localhost:8080/api/subscriptions/opt-in -H "Content-Type: application/json" -d '{"subscriberId":"tel:1000000003"}'

curl -s -X POST http://localhost:8082/mock/config -H "Content-Type: application/json" -d '{"subscriberId":"tel:1000000002","nextChargeStatus":"E1326"}'
curl -s -X POST http://localhost:8082/mock/config -H "Content-Type: application/json" -d '{"subscriberId":"tel:1000000003","nextChargeStatus":"E1308"}'

curl -s -X POST http://localhost:8080/api/admin/billing/run -H "Content-Type: application/json" -d '{"date":"2026-12-01"}'

curl -s http://localhost:8080/api/subscribers/tel:1000000002
curl -s http://localhost:8080/api/subscribers/tel:1000000003
```

### 4. Duplicate Subscription Notification Webhook (F2)
```bash
curl -s -X POST http://localhost:8082/mock/trigger/webhook \
  -H "Content-Type: application/json" \
  -d '{"subscriberId":"tel:1000000004","status":"REGISTERED","timeStamp":"20261130120000"}'

curl -s -X POST http://localhost:8082/mock/trigger/webhook \
  -H "Content-Type: application/json" \
  -d '{"subscriberId":"tel:1000000004","status":"REGISTERED","timeStamp":"20261130120000"}'
```

### 5. Opt-out via MO SMS `STOP` (F4) & Status Check (F5)
```bash
curl -s -X POST http://localhost:8082/mock/trigger/mo-sms \
  -H "Content-Type: application/json" \
  -d '{"sourceAddress":"tel:1000000001","message":"STOP"}'

curl -s -X POST http://localhost:8080/api/admin/billing/run \
  -H "Content-Type: application/json" \
  -d '{"date":"2026-12-02"}'

curl -s http://localhost:8080/api/subscribers/tel:1000000001
```
