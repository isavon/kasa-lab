# kasa-lab: Pet FinTech API

A small payment API built with Symfony as a portfolio project. It focuses on the things that matter when handling money: exact amounts, safe retries and tested behaviour. No real money is moved.

## Stack

PHP 8.5, Symfony 7.4 LTS, Doctrine ORM, PostgreSQL 16, FrankenPHP, Docker Compose, PHPUnit, PHPStan (level 8), PHP CS Fixer, GitHub Actions.

The Docker setup is based on [dunglas/symfony-docker](https://github.com/dunglas/symfony-docker).

## Getting started

Requirements: Docker with Docker Compose, `make` and Bash (Linux, macOS or WSL). Ports 80 and 443 must be free.

```bash
git clone https://github.com/isavon/kasa-lab.git
cd kasa-lab
make up
curl -k https://localhost/health
```

The first start builds the image, installs dependencies and applies database migrations. The local TLS certificate is self-signed, hence `-k`.

Stop the containers with `make down`.

## Development

Run `make help` to see all commands.

| Command | Purpose |
|---|---|
| `make test-db-prepare` | Recreate the test database (run before tests and after new migrations) |
| `make test` | Run PHPUnit, e.g. `make test ARGS="--filter=PaymentTest"` |
| `make phpstan` | Static analysis |
| `make cs-check` / `make cs-fix` | Check or fix code style |
| `make audit` | Check locked dependencies for security advisories |
| `make db-migrate` / `make db-diff` / `make db-status` | Work with migrations |
| `make db-validate` | Check that the mapping and the schema are in sync |
| `make db-reset` | Drop and recreate the development database |

CI runs code style, static analysis, tests and the dependency audit on every pull request.

## API

| Method | Path | Description |
|---|---|---|
| `POST` | `/payments` | Create a payment |
| `GET` | `/payments/{id}` | Get a payment |
| `GET` | `/health` | Health check |

### Create a payment

```bash
curl -k -i https://localhost/payments \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: order-123' \
  -d '{"amount": 1250, "currency": "UAH"}'
```

The response is `201 Created` with a `Location: /payments/{id}` header:

```json
{
  "id": "019a1b2c-3d4e-7f60-8a9b-0c1d2e3f4a5b",
  "amount": 1250,
  "currency": "UAH",
  "status": "pending",
  "createdAt": "2026-12-31T12:00:00+00:00"
}
```

- `amount` is a positive integer in minor units (`1250` is 12.50 UAH). Floats and numeric strings are rejected.
- `currency` is `UAH`, `USD` or `EUR`.
- The maximum amount in minor units is 9999999999 for UAH, 999999999 for USD and 99999999 for EUR.
- A new payment is always `pending`. Processing is not implemented yet.

### Get a payment

```bash
curl -k https://localhost/payments/{id}
```

Returns `200 OK` with the same body as above.

### Errors

Errors are returned as JSON with a `detail` field.

| Status | When |
|---|---|
| `400` | Missing or invalid `Idempotency-Key`, malformed JSON or empty body |
| `404` | Unknown or invalid payment id |
| `422` | Validation failed, or the key was already used with a different payload |

## Idempotency

A client that does not receive a response can safely send the same request again.

- `Idempotency-Key` is required for `POST /payments`: 1 to 255 visible ASCII characters, case-sensitive.
- Same key and same payload: the original payment is returned with `201`, and nothing new is created.
- Same key and different payload: `422`.
- A request that fails validation does not consume the key.
- Payloads are compared by a SHA-256 fingerprint of `amount` and `currency`, so field order and unknown fields do not matter.
- The payment and the key are saved in one transaction. A unique index protects against concurrent requests with the same key: only one payment is created.

## Design decisions

- Money is stored as an integer (`BIGINT`), never as a float.
- Invariants are enforced in the domain model, and positive amounts are also guaranteed by a database `CHECK` constraint.
- Payment ids are UUID v7.

## Current limitations

- There is no authentication, so idempotency keys are unique globally.
- Idempotency keys do not expire.
- Concurrent requests are covered by a simulated race in tests, not by a real parallel load test.

## Planned

- Asynchronous processing of pending payments with Symfony Messenger and RabbitMQ, using a fake provider
- Retries and failure handling
- Transactional outbox
- Kafka
- Publishing the Docker image to GitHub Container Registry
