# Supervisor stock shortages (MS3)

`GET /api/agendamiento/internal/supervisor/stock-shortages` returns `200` with only `{"shortageCount":2}` (example), including `{"shortageCount":0}` for a complete scan with no shortages. A shortage is `stock_actual <= stock_minimo`, including equality. No inventory rows, identifiers, or quantities are returned.

The existing Keycloak middleware verifies the bearer signature, issuer and MS3 audience. This route requires an explicitly configured `KEYCLOAK_PUBLIC_KEY` and two additional non-blank settings:

- `SUPERVISOR_STOCK_AZP`: exact signed `azp` of the dedicated client.
- `SUPERVISOR_STOCK_SUBJECT`: exact signed `sub` of that client's service account, not its display name or a human subject.

The only exposed signed role may be `supervisor-stock-read`; role aliases, human tokens, `ADMIN` and role headers do not grant access. Missing identity settings leave access disabled. Missing/invalid authentication is `401`; a verified token outside the route's service identity policy is `403`. These restrictions apply only to this route.

### AWS configuration prerequisites

- Explicitly set `KEYCLOAK_ISSUER_URI` to the full issuer URL in the service account token's `iss` claim, and set `KEYCLOAK_REALM` and `KEYCLOAK_BASE_URL` to the matching realm and base URL. The explicit issuer takes precedence; changing the realm alone does not override the Compose issuer default. The shared authentication defaults are unchanged.
- Configure `KEYCLOAK_PUBLIC_KEY` for that issuer and ensure the dedicated service account's signed token includes the MS3 audience (`KEYCLOAK_AUDIENCE`, default `ms3-agenda-stock`). Configure the token so `supervisor-stock-read` is the only distinct role across `realm_access.roles`, top-level `roles` and all `resource_access` client roles; additional roles cause rejection.
- Provide `SUPERVISOR_STOCK_AZP` and `SUPERVISOR_STOCK_SUBJECT` to Compose for interpolation into `ms3-agenda`. If either value is unset or empty, Compose passes it as empty and the route stays disabled. Keycloak must issue the pinned identity only to that service account; this change does not provision Keycloak.

The endpoint reads the existing DynamoDB `insumos` table through all scan pages, including empty pages with a continuation. It never seeds, uses memory fallback, or returns partial results. Disabled, unavailable, or invalid DynamoDB evidence gives `503` with `{"error":"Stock evidence unavailable."}`. Callers must treat this as unknown, not zero. Strongly consistent scan reads do not provide snapshot isolation across concurrent inventory changes.

The synthetic PHPUnit test `tests/Feature/SupervisorStockTest.php` verifies the HTTP contract with signed fake JWTs and a fake DynamoDB client. This endpoint supplies the MS3 stock signal for T3 (S3, S7); it does not run a scheduler or verify cross-service orchestration or Telegram/n8n delivery.
