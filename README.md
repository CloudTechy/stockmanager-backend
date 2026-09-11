### Idempotent bulk endpoints (purchases & orders)

Endpoints that accept bulk inserts support an optional Idempotency-Key header to make retries safe.

- Header: `Idempotency-Key: <client-generated-uuid-or-string>`
- Fallback: include `idempotency_key` in payload if header is not possible.
- Scope: keys are scoped per authenticated user + endpoint (e.g., purchases or orders).
- Behavior:
  - First request with a new key: processed normally and stored.
  - Repeat with same key + identical payload: returns the previous result and does not re-apply stock mutations.
  - Repeat with same key but different payload: rejected with 409 Conflict.
