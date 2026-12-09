# SewaKasir Shared API Contract (`/api/v1`)

Canonical HTTP contract shared by the Flutter client (`C:/Users/VyndhyCell/Projects/sewakasir`) and the Laravel 12 backend (`C:/laragon/www/sewakasir_backend`).

- **Base URL (Production):** `https://api.rentcore.id/api/v1` (configured via `--dart-define=API_BASE_URL=...` in `lib/core/constants/api_constants.dart`).
- **Route Prefix:** `/api/v1` (`routes/api.php`).
- **Rate Limits (`app/Providers/AppServiceProvider.php`):**
  - `throttle:auth`: 15 req/min per IP (bypassed in `testing` env).
  - `throttle:api`: 120 req/min per `business:user` (or 60 req/min per IP if unauthenticated).
  - Manager PIN verification: 5 failed attempts / 5 min per `business:branch:user` (`429 PIN_RATE_LIMITED`).

---

## 1. Shared HTTP Headers

| Header | Required | Rules & Semantics |
| :--- | :--- | :--- |
| `Accept` / `Content-Type` | Always | `application/json` (except `multipart/form-data` for file/image uploads). |
| `Authorization` | Protected routes | `Bearer <sanctum_token>` stored in `SecureTokenStorage` (`lib/core/services/secure_token_storage.dart`). |
| `X-Business-Id` | Tenant routes | Active business integer ID (`active_business_id`). Required when user belongs to >1 business (`400 BUSINESS_SELECTION_REQUIRED` if omitted). |
| `X-Branch-Id` | Branch-scoped routes | Active branch (`affiliate_id`) integer ID. Validated strictly by `TenantContextMiddleware` — invalid, inactive, cross-business, or unauthorized branch IDs return `403 BRANCH_ACCESS_DENIED` even when `all_branches=1` is passed. **Consolidated Owner reads:** Flutter MUST pass `Options(headers: {'X-Branch-Id': ''})` (which strips the auto-injected header in `ApiClient`) plus query param `all_branches=1`. |
| `X-Idempotency-Key` | Critical mutations | Sticky per-attempt RFC 4122 UUID v4 (`IdempotencyHelper.generateUuidV4()`), max 128 chars (also accepted in body as `idempotency_key`). Backend (`IdempotencyService`) caches `2xx` responses for `300s` per business and replays them as HTTP `200` with `is_idempotent: true` and response header `X-Idempotent-Replay: true`. Concurrent duplicates return `409 IDEMPOTENCY_IN_PROGRESS`. |

---

## 2. Timestamp & Timezone Conventions

- **Storage & Server Math (UTC):** Backend stores timestamps in UTC and resolves business-local day ranges (`date`, `start_date`, `end_date` in `YYYY-MM-DD`) via `TimezoneService::resolveQueryBounds` (default `Asia/Jakarta`).
- **Client -> Backend DateTimes:** Always serialize with explicit local UTC offset using `DateFormatter.formatIsoWithOffset(dt)` (e.g., `2026-12-02T20:15:00+07:00`). Never send naive local timestamps without offset.
- **Backend -> Client DateTimes:** Parse once into local device time via `DateFormatter.parseLocal(value)`. Never call `.toUtc().toLocal()` manually.
- **Scheduled Start Buffer:** Immediate walk-ins (`is_scheduled: false`, `start_at: null`) skip future-date validation; scheduled bookings (`is_scheduled: true`) permit up to a **5-minute past-start buffer**.

---

## 3. Standard Response & Error Payload Shapes

### Success Envelope (`200` / `201`)
```json
{
  "success": true,
  "message": "...",
  "data": {}
}
```
Paginated list endpoints return Laravel pagination inside `data` (`data`, `current_page`, `last_page`, `per_page`, `total`).

### Error Shapes & Client Mapping (`ApiException.fromDioException`)

| HTTP | `code` / `error_code` | Payload Shape | Trigger |
| :--- | :--- | :--- | :--- |
| `400` | `BUSINESS_SELECTION_REQUIRED` | `{"success":false,"message":"...","code":"BUSINESS_SELECTION_REQUIRED"}` | Multi-business user omitted `X-Business-Id`. |
| `401` | — | `{"success":false,"message":"Unauthenticated."}` | Expired/missing Sanctum token (`bootstrap/app.php`). Triggers `ApiClient.onUnauthorized` (except `/auth/login`, `/auth/google`, `/auth/logout`). |
| `403` | `BRANCH_ACCESS_DENIED` | `{"success":false,"message":"Akses cabang ditolak...","code":"BRANCH_ACCESS_DENIED"}` | Invalid/unauthorized `X-Branch-Id`, cross-branch `branch_id` param, or cross-branch record action. |
| `403` | `NO_BRANCH_ASSIGNMENT` / `NO_BUSINESS_MEMBERSHIP` / `BUSINESS_ACCESS_DENIED` | `{"success":false,"message":"...","code":"..."}` | Unassigned staff or non-member tenant access. |
| `403` | `OWNER_REQUIRED` | `{"success":false,"message":"Hanya Owner yang dapat menghapus model.","code":"OWNER_REQUIRED"}` | Non-owner calls `DELETE /products/{id}` or the `/asset-models/{id}` alias. |
| `404` | `BUSINESS_NOT_FOUND` (or default) | `{"success":false,"message":"..."}` | Record missing or hidden by fail-closed `TenantScope`. |
| `409` | `IDEMPOTENCY_IN_PROGRESS` | `{"success":false,"message":"Transaksi yang sama sedang diproses...","code":"IDEMPOTENCY_IN_PROGRESS"}` | Concurrent duplicate request with same `X-Idempotency-Key`. |
| `409` | `IDEMPOTENCY_PAYLOAD_MISMATCH` | `{"success":false,"message":"Kunci idempotensi sudah digunakan untuk permintaan yang berbeda.","code":"IDEMPOTENCY_PAYLOAD_MISMATCH"}` | Same `X-Idempotency-Key` reused with another endpoint/scope or a different payload while the 300s registration is alive. |
| `422` | `BRANCH_REQUIRED` | `{"success":false,"message":"...","code":"BRANCH_REQUIRED"}` | Consolidated-mode write missing `branch_id` (`/assets`, `/inventory/bulk-import`). |
| `422` | `MODEL_HAS_ACTIVE_UNITS` | `{"success":false,"message":"...","code":"MODEL_HAS_ACTIVE_UNITS"}` | `DELETE /products/{id}` (or alias) while any unit is `rented`, `reserved`, or `in_transit`. |
| `422` | `MODEL_HAS_UNITS` | `{"success":false,"message":"...","code":"MODEL_HAS_UNITS"}` | `DELETE /products/{id}` (or alias) while any unit still exists (any status), or a concurrent unit insert hits the FK. |
| `422` | `MODEL_REFERENCED_BY_BOOKINGS` | `{"success":false,"message":"...","code":"MODEL_REFERENCED_BY_BOOKINGS"}` | `DELETE /products/{id}` (or alias) while a booking or booking item still references the model. |
| `422` | `SHIFT_NOT_ACTIVE` | `{"message":"Shift belum dibuka...","success":false,"code":"SHIFT_NOT_ACTIVE","errors":{"shift":["..."],"cash_shift":["..."],"code":["SHIFT_NOT_ACTIVE"]}}` | Payment/cash mutation attempted without an open branch shift (`ShiftEnforcementService` + `bootstrap/app.php`). |
| `422` | Validation (standard Laravel) | `{"message":"...","errors":{"field":["..."]}}` | Missing `branch_id` on `/bookings`, `/cashier/shift/*`, `/cashier/expenses`; invalid `manager_pin`; cross-branch FK; missing `late_fee_waiver_reason`; schedule collision. |
| `429` | `PIN_RATE_LIMITED` | `{"success":false,"message":"...","code":"PIN_RATE_LIMITED","retry_after":300}` | 5 failed Manager PIN attempts in 5 minutes (or API rate limit). |

### Client Retry Rules (`IdempotentGetRetryInterceptor`)
- **GET only:** Max 2 retries (`1s` -> `2s`, or `Retry-After` capped at `10s`) on `429`, `502`, `503`, timeouts, or `SocketException`. Opt-out via `extra['_no_retry'] = true`.
- **Mutations (`POST`/`PUT`/`PATCH`/`DELETE`):** NEVER auto-retried; rely on sticky `X-Idempotency-Key` for safe user-initiated retry.

---

## 4. Key Endpoint Contracts

### Public & Auth
- `GET /app-config` — App version/maintenance gate.
- `POST /auth/login`, `POST /auth/google` (alias `/auth/google-sign-in`), `POST /auth/logout`, `GET /auth/me`, `PUT /auth/profile`, `PUT /auth/password`, `POST /auth/walkthrough-completed`.

### Businesses, Branches, Members & Rules
- `GET /businesses`, `POST /businesses`, `GET /businesses/{id}` (auth-only, non-tenant-scoped).
- `PUT /businesses/{id}` — Store profile, late-fee policy (`return_grace_period_minutes` / `late_fee_grace_minutes`, `late_fee_grace_mode`, `late_fee_rounding_mode` / `late_fee_rounding`, `cap_late_fee_at_daily_rate`, `default_hourly_late_fee`, `late_fee_default_type`, `late_fee_addon_policy`, `allow_cashier_late_fee_waiver`), `branch_unit_registration_policy` (Owner-only), collateral settings.
- `GET|PUT /businesses/{id}/rental-rules`, `GET|PUT /businesses/{id}/collateral-settings`.
- `GET|POST /businesses/{id}/branches`, `PUT|PATCH /businesses/{id}/branches/{branchId}`, `GET|PUT /branches/{branchId}/booking-rules`.
- `GET|POST /businesses/{id}/members`, `PUT|DELETE /businesses/{id}/members/{memberId}`, `POST .../reassign-branch`, `DELETE .../branches/{branchId}`, `PUT|DELETE .../pin`.
- Resignations: `GET|POST /businesses/{id}/resignation-requests` (alias `POST .../resign`), `GET .../resign-status`, `POST .../{requestId}/cancel|approve|reject`.

### Inventory, Catalog & Pricing
- `GET|POST /categories`, `GET|PUT|DELETE /categories/{id}`.
- `GET|POST /products`, `GET|PUT|DELETE /products/{id}` (`DELETE` alias `/asset-models/{id}`; Owner-only — `403 OWNER_REQUIRED`; blocked with `422 MODEL_HAS_ACTIVE_UNITS`, `422 MODEL_HAS_UNITS`, or `422 MODEL_REFERENCED_BY_BOOKINGS`), `PUT /products/{id}/rates`, `POST /pricing/calculate`.
- `GET|POST /assets`, `GET|PUT|DELETE /assets/{id}`, `GET /assets/models`, `GET /assets/models/availability`, `GET /assets/{id}/availability`, `POST /assets/{id}/approve|reject` (Owner-only).
- `GET /inventory/import-template`, `POST /inventory/bulk-import` (`X-Idempotency-Key`, requires explicit `branch_id` -> `422 BRANCH_REQUIRED` if consolidated).

### Bookings Lifecycle
- `GET /bookings` (supports `branch_id` or Owner `all_branches=1`), `POST /bookings` (`X-Idempotency-Key`, requires explicit `branch_id` -> `422`, checks `ShiftEnforcementService`).
- `GET /bookings/availability` (accepts `start_at`, `end_at`, optional `turnaround_buffer_minutes`), `GET /bookings/{id}`, `GET /bookings/{id}/available-units`.
- `POST /bookings/{id}/check-in` (alias `/handover`), `POST /bookings/{id}/no-show`, `POST /bookings/{booking}/cancel`, `POST /bookings/{id}/extend-grace` (alias `/extend-pickup`), `PATCH /bookings/{id}/reschedule`.
- `POST /bookings/{id}/extend`, `POST /bookings/{id}/adjust-duration` (`X-Idempotency-Key`, manual fee override requires `manager_pin`).
- `GET /bookings/{id}/late-fee-preview`, `POST /bookings/{id}/return` (`X-Idempotency-Key`, `damage_fee > 0` requires `manager_pin`, waiver requires `late_fee_waiver_reason`).
- `GET /bookings/{id}/available-replacements`, `POST /bookings/{id}/exchange` (`X-Idempotency-Key`).

### Cashier, Payments, Expenses & Shifts
- `GET /dashboard/kpi`, `GET /cashier/closing-summary`, `GET /cashier/payment-methods`.
- `POST /cashier/pay` (`X-Idempotency-Key`, requires open shift), `POST /cashier/transactions/{id}/void` (`X-Idempotency-Key`, Staff requires `manager_pin`; Owner/Admin auto-bypass), `GET /cashier/transactions/{id}/receipt`.
- `GET|PUT|POST /payment-settings`, `GET|POST /payment-settings/qris-image`.
- `GET|POST /cashier/expenses` (alias `/expenses`; requires explicit `branch_id`, Staff > threshold requires `manager_pin`; Owner/Admin auto-bypass), `GET /cashier/expenses/{id}/receipt-file`, `POST /cashier/expenses/{id}/approve|void`.
- `GET /cashier/shift/current`, `GET /cashier/shift/history`, `GET|PUT /cashier/shift/schedule`, `POST /cashier/shift/open`, `POST /cashier/shift/close` (`X-Idempotency-Key`, explicit `branch_id` required in consolidated mode).

### Transfers, Customers, Vouchers & Notifications
- `GET|POST /transfers`, `GET /transfers/destinations`, `GET /transfers/recipients?branch_id=...`, `POST /transfers/{id}/approve|reject|receive|cancel` (`X-Idempotency-Key`).
- `GET|POST /customers`, `GET /customers/lookup`, `GET|POST /customers/{id}/identity-document`, `PUT /customers/{id}/blacklist`.
- `GET|POST /vouchers`, `GET|PUT|DELETE /vouchers/{id}`, `PATCH /vouchers/{id}/toggle-status`, `POST /vouchers/validate`, `GET /vouchers/{code}/print-slip`.
- `GET /notifications`, `PATCH /notifications/{id}/read`, `POST /notifications/read-all`, `GET /audit-logs` (Owner-only).
