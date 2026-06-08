# Webhook Delivery Service

A Laravel API that accepts events from content creators, fans them out to registered webhook subscribers, and records delivery outcomes.

Creators register subscriber URLs, publish events, and inspect per-event delivery history. Delivery is asynchronous: the API responds immediately and workers handle the HTTP calls.

---

## Quick start

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate

# Terminal 1 — API
php artisan serve

# Terminal 2 — process queued jobs (required for delivery)
php artisan queue:work

# Run tests
php artisan test
```

---

## API

All routes are under `/api`.

| Method | Endpoint | Description |
|--------|----------|-------------|
| `GET` | `/api` | Health check |
| `GET` | `/api/subscribers?creator_id=` | List subscribers for a creator (paginated) |
| `POST` | `/api/subscribers` | Register a webhook URL |
| `PATCH` | `/api/subscribers/{id}` | Re-enable an auto-disabled subscriber |
| `DELETE` | `/api/subscribers/{id}` | Remove a subscriber |
| `POST` | `/api/events` | Publish an event (async delivery) |
| `GET` | `/api/events/{id}/deliveries` | Delivery attempts for an event |

### Publish an event

```http
POST /api/events
Content-Type: application/json
Idempotency-Key: order-42-created   # optional

{
  "creator_id": "creator-1",
  "type": "order.created",
  "payload": "{\"order_id\": 42}"
}
```

- Returns `202 Accepted` with `{ "event_id": "<uuid>" }` on first publish.
- Reusing the same `Idempotency-Key` for the same `creator_id` returns `200` with the original `event_id` and does **not** enqueue duplicate deliveries.
- Rate limit: **60 requests per minute** per `creator_id`.

### Webhook payload sent to subscribers

```json
{
  "creator_id": "creator-1",
  "type": "order.created",
  "payload": { "order_id": 42 }
}
```

If the subscriber has a `secret`, the request includes:

```http
X-Webhook-Signature: <HMAC-SHA256 of the JSON body>
```

---

## Database schema

Three application tables. Standard Laravel tables (`jobs`, `cache`, etc.) support the queue and framework.

```
┌─────────────┐       ┌──────────────────┐       ┌─────────────┐
│ subscribers │       │ delivery_attempts │       │   events    │
├─────────────┤       ├──────────────────┤       ├─────────────┤
│ id (PK)     │◄──────│ subscriber_id    │       │ id (UUID)   │
│ creator_id  │       │ event_id ────────┼──────►│ creator_id  │
│ url         │       │ attempt          │       │ idempotency │
│ secret      │       │ status           │       │   _key      │
│ timestamps  │       │ response_code    │       │ type        │
└─────────────┘       │ attempted_at     │       │ payload     │
                      │ timestamps       │       │ timestamps  │
                      └──────────────────┘       └─────────────┘
```

### `subscribers`

Webhook endpoints owned by a creator.

| Column | Purpose |
|--------|---------|
| `creator_id` | Groups subscribers; fan-out matches on this field |
| `url` | POST target for deliveries |
| `secret` | Optional signing key, encrypted at rest |
| `status` | `active` or `auto_disabled` |
| `consecutive_failures` | Permanent failures since last success (circuit breaker) |
| `last_response_code` | Last HTTP status seen |
| `last_success_at` / `last_failure_at` | Health timestamps |
| `disabled_at` / `disabled_reason` | Set when auto-disabled (e.g. `http_404`) |

### `events`

An immutable published event.

| Column | Purpose |
|--------|---------|
| `id` | UUID primary key |
| `creator_id` | Which creator published it |
| `idempotency_key` | Optional deduplication key, unique per `(creator_id, idempotency_key)` |
| `type` | Event name (e.g. `order.created`) |
| `payload` | JSON object |

### `delivery_attempts`

One row per delivery try. Retries produce multiple rows for the same event/subscriber pair.

| Column | Purpose |
|--------|---------|
| `event_id` | FK → `events` |
| `subscriber_id` | FK → `subscribers` |
| `attempt` | Try number (1–4) |
| `status` | `delivered`, `failed`, or `permanently_failed` |
| `response_code` | HTTP status when available; `null` on connection errors |
| `attempted_at` | When the try happened |

---

## Queue approach

Delivery is a three-stage pipeline so the API never blocks on HTTP calls to subscriber URLs.

```
POST /api/events
      │
      ▼
  Save event ──► FanOutEventJob           (queued)
                      │
                      ▼
              BatchDeliveryJob            (queued, one per 1000 subscribers)
                      │
                      ▼
              DeliveryWebhookJob          (queued, one per subscriber)
                      │
                      ▼
              POST subscriber URL
              Record delivery_attempt
```

### `FanOutEventJob`

- Loads subscribers where `creator_id` matches the event.
- Chunks by ID (1000 per batch) and dispatches one `BatchDeliveryJob` per chunk.
- Keeps fan-out work bounded: 20M subscribers → 20,000 batch jobs, not 20M dispatches in a single job.

### `BatchDeliveryJob`

- Receives an `event_id` and a list of `subscriber_ids` (slim queue payload).
- Loads the event and subscribers, then dispatches one `DeliveryWebhookJob` per subscriber.
- Failures and retries stay per-subscriber inside `DeliveryWebhookJob`.

### `DeliveryWebhookJob`

- POSTs the event payload to the subscriber URL (5s timeout).
- Signs the body with HMAC-SHA256 when a secret is set.
- Records a `delivery_attempts` row after each try.
- On failure, Laravel retries with exponential backoff:

| After attempt | Wait before next try |
|---------------|----------------------|
| 1 | 5 seconds |
| 2 | 25 seconds |
| 3 | 125 seconds |

The job allows **4 tries** (1 initial attempt + 3 retries). After the final failure, `failed()` records a `permanently_failed` attempt.

### Circuit breaker (`SubscriberCircuitBreaker`)

Dead or persistently failing URLs are auto-disabled so the system stops hammering them.

| Trigger | Action |
|---------|--------|
| HTTP `401`, `403`, `404`, `410` | **Fail fast** — no retries, immediate `auto_disabled` |
| HTTP `429` | Retry with backoff, subscriber stays `active` |
| HTTP `5xx` / timeouts | Retry up to 4 times; each exhausted job increments `consecutive_failures` |
| `consecutive_failures` ≥ 10 | `auto_disabled` with reason `consecutive_permanent_failures` |
| Successful delivery | Resets `consecutive_failures` to 0 |

`FanOutEventJob` only fans out to `active` subscribers. Re-enable via:

```http
PATCH /api/subscribers/{id}
{ "status": "active" }
```

### Running workers

```bash
php artisan queue:work
```

Use Redis or database as the queue driver in production (`QUEUE_CONNECTION` in `.env`). The default `sync` driver runs jobs inline and is suitable only for local development without a worker.

---

## Deliberate simplifications

These are intentional trade-offs for a focused MVP, not oversights.

| Area | What we did | What we deferred |
|------|-------------|------------------|
| **Fan-out** | `BatchDeliveryJob` chunks of 1000 → `DeliveryWebhookJob` per subscriber | Kafka/SQS sharding, concurrent HTTP inside a batch |
| **Delivery history** | One row per attempt | Aggregated summary table, partitioning, archival |
| **Subscriber health** | Circuit breaker + auto-disable, `PATCH` to re-enable | Creator email/Slack alerts on auto-disable |
| **Auth** | Open API | API keys, OAuth, per-creator tokens |
| **Event filtering** | Every subscriber gets every event for their `creator_id` | Per-subscriber event type subscriptions |
| **Delivery listing** | Full list per event | Paginated failures-only view, summary endpoint |
| **Idempotency** | Header + DB unique constraint | TTL on idempotency keys, payload comparison on replay |
| **Rate limiting** | 60 req/min per `creator_id` on `POST /events` | Global limits, subscriber registration limits |
| **Retries** | Fail-fast on 401/403/404/410; retry 429 and 5xx | Custom thresholds per creator |

If requirements change (e.g. a creator with millions of subscribers, or auto-disabling failing webhooks), clarify scope first — those paths affect schema and queue design significantly.

---

## Testing philosophy

Tests describe **outcomes**, not implementation details.

```php
// Good — states what the system does for a user/operator
it('returns the same event for duplicate idempotency keys')
it('rate limits events to 60 requests per minute per creator')
it('records a permanently_failed attempt when the job exhausts retries')

// Avoid — ties tests to internals
it('calls FanOutEventJob::dispatch with Event model')
it('uses chunkById with batch size 1000')
```

API tests use `Queue::fake()` so HTTP tests stay fast and only assert that work was enqueued. Job tests use `Http::fake()` and run `DeliveryWebhookJob` directly to verify delivery outcomes (success, failure, permanent failure, signing).

```bash
php artisan test                              # all tests
php artisan test tests/Feature/EventApiTest.php
php artisan test tests/Feature/DeliveryWebhookJobTest.php
```

---

## Design principles

1. **Ask before assuming** — Fan-out scale, retry policy, and failure handling vary widely. Confirm requirements (subscriber count, retry count, disable-on-failure) before changing architecture.
2. **Names match behavior** — `FanOutEventJob` fans out; `DeliveryWebhookJob` delivers one webhook; `delivery_attempts` stores tries, not final state only.
3. **API stays fast** — Accept event → persist → enqueue → `202`. Never wait on subscriber HTTP from the request thread.
4. **Idempotency is explicit** — Clients opt in via `Idempotency-Key`; without it, each `POST` is a new event.

---

## Project structure

```
app/
  Http/Controllers/     EventController, SubscriberController
  Http/Middleware/      ThrottleEventsByCreator
  Http/Requests/        Validation for store/list endpoints
  Jobs/                 FanOutEventJob, BatchDeliveryJob, DeliveryWebhookJob
  Services/             SubscriberCircuitBreaker
  Models/               Event, Subscriber, DeliveryAttempt
routes/api.php          API routes
tests/Feature/          Outcome-focused API and job tests
```

---

## License

MIT
