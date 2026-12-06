# SewaKasir Laravel 12 Backend — Architecture & Guardrails

Canonical onboarding and engineering guardrail specification for the SewaKasir API backend (`C:/laragon/www/sewakasir_backend`). Any contributor or AI model MUST preserve these multi-tenant, branch-isolation, PIN, and concurrency invariants.

---

## 1. Folder Structure

```text
app/
├── Console/                      # Scheduled commands (ProcessLatePickupsCommand, ProcessBookingNoShowCommand, etc.)
├── Http/
│   ├── Controllers/Api/V1/       # Thin REST controllers (Auth, Business, Asset, Product, Category, Booking, Cashier, Expense, Shift, Transfer, Customer, Voucher, Dashboard, AuditLog, Notification, PaymentSettings, Resignation, AppConfig)
│   ├── Middleware/               # TenantContextMiddleware (alias: tenant.context)
│   └── Requests/                 # FormRequest validators
├── Models/                       # Eloquent models (13 tenant-scoped via TenantScope)
├── Providers/                    # AppServiceProvider (TenantContext singleton + api/auth rate limiters)
├── Scopes/                       # TenantScope (row-level business & branch isolation, fail-closed)
├── Services/                     # Transactional domain logic:
│                                 #   BookingService, BookingAvailabilityService, ReturnService, ExchangeService,
│                                 #   PricingService, LateFeeCalculatorService, ManagerPinVerificationService,
│                                 #   IdempotencyService, ShiftEnforcementService, TimezoneService,
│                                 #   VoucherService, QrisService, AuditLogService, NotificationService,
│                                 #   BusinessPresetService, TelegramAlertService
└── Tenancy/                      # TenantContext request-scoped singleton
bootstrap/app.php                 # Middleware alias registration & JSON exception renderers (401, 422 SHIFT_NOT_ACTIVE)
routes/api.php                    # All /api/v1 endpoints (public -> auth:sanctum -> tenant.context)
tests/Feature/                    # Multi-branch isolation, idempotency, late-fee, concurrency, PIN & shift tests
```

---

## 2. Multi-Tenancy & Branch Isolation Invariants

### `TenantContext` (`app/Tenancy/TenantContext.php`)
Registered as a container singleton in `app/Providers/AppServiceProvider.php`. Holds active `Business`, `BusinessMember`, optional `Affiliate` (`branch`), `$isBranchRestricted`, and `$allowedBranchIds`.

### `TenantContextMiddleware` (`app/Http/Middleware/TenantContextMiddleware.php`, alias `tenant.context`)
Guards all tenant-scoped `/api/v1/*` routes in `routes/api.php`:
1. **Business Resolution:** Reads `X-Business-Id` header or `business_id` param; falls back to branch lookup or sole active membership; rejects multi-business ambiguity with `400 BUSINESS_SELECTION_REQUIRED` and missing membership with `403 NO_BUSINESS_MEMBERSHIP` / `BUSINESS_ACCESS_DENIED`.
2. **Role & Branch Restriction:**
   - `owner` (and platform/super admins): unrestricted (`$isBranchRestricted = false`), may omit `X-Branch-Id` or pass `all_branches=1` for consolidated **read** queries.
   - `staff`: strictly branch-restricted (`$isBranchRestricted = true`). Staff with zero assigned branches are rejected with `403 NO_BRANCH_ASSIGNMENT`.
   - `admin`: if assigned to specific `branch_members`, restricted strictly to `$allowedBranchIds`; if unassigned, unrestricted within the business.
3. **Strict `X-Branch-Id` Validation:** Any non-empty `X-Branch-Id` (other than `null`/`all`/`-1`) MUST be a positive integer belonging to an active branch in the active business AND permitted for the user — **even when `all_branches=1` is also sent**. Violations return `403` with `code: 'BRANCH_ACCESS_DENIED'`.
4. **Explicit `branch_id` Param Validation:** For branch-restricted users, any numeric `branch_id` query/body param outside `$allowedBranchIds` returns `403 BRANCH_ACCESS_DENIED` (sole read exception: `GET /api/v1/transfers/recipients?branch_id=...`, which looks up destination branch recipients).

### `TenantScope` (`app/Scopes/TenantScope.php`)
Applied in `booted()` on **13 models**: `Affiliate`, `Asset`, `AssetModel`, `Booking`, `BookingItem`, `BranchExpense`, `BusinessMember`, `CashDrawerShift`, `Customer`, `InventoryTransfer`, `PaymentTransaction`, `RentalUnitExchange`, and `Voucher`.
- Always enforces `{$table}.business_id = $context->getBusinessId()`.
- When `$context->isBranchRestricted()` is true:
  - `InventoryTransfer`: grouped `WHERE (from_affiliate_id = ? OR to_affiliate_id = ?)`.
  - `PaymentTransaction`: grouped `WHERE (branch_id = ? OR (branch_id IS NULL AND booking.affiliate_id = ?))`.
  - `Voucher`: grouped `WHERE (affiliate_id IS NULL OR affiliate_id = ?)`.
  - Other models with `affiliate_id` or `branch_id` in `$fillable`: exact equality on active `$branchId`.
- **Fail-Closed Guarantee:** If no active business context exists (and caller is neither SuperAdmin nor unauthenticated CLI), `TenantScope` injects `whereRaw('0 = 1')` so zero rows leak.

---

## 3. Multi-Branch Write, PIN & Booking Timing Rules

### Consolidated Mode Write Protection (`422`)
Consolidated mode (`X-Branch-Id` omitted or `all_branches=1`) is **read-only**. Every branch-scoped write endpoint MUST require an explicit, valid `branch_id` (or `X-Branch-Id`) and reject omission with **HTTP 422** (`errors.branch_id` or `code: 'BRANCH_REQUIRED'`):
- `POST /api/v1/bookings` (`errors.branch_id`)
- `POST /api/v1/assets` (`code: 'BRANCH_REQUIRED'`)
- `POST /api/v1/inventory/bulk-import` (`code: 'BRANCH_REQUIRED'`)
- `POST /api/v1/cashier/shift/open` & `/close` (`errors.branch_id`)
- `POST /api/v1/cashier/expenses` (`errors.branch_id`)
- Cross-branch foreign keys (`asset_ids`, disabled branch payment methods, exchanges, transfers) MUST fail with **HTTP 422**.

### Owner vs Staff PIN Rules (`app/Services/ManagerPinVerificationService.php`)
- `ManagerPinVerificationService::verify(...)` scopes candidate managers to `is_active = true`, non-null `manager_override_pin`, same `business_id`, and branch eligibility:
  - `owner` PIN can authorize **any branch** in the business.
  - `admin` PIN must match `$branchId` (via `users.affiliate_id` or `branch_members`) or be an unrestricted business admin.
  - Optional `$allowBranchStaffWithPin = true` (used on branch expenses) permits branch-assigned staff explicitly granted a Manager PIN.
- **Brute-Force Lockout:** `RateLimiter` allows `MAX_ATTEMPTS = 5` per `DECAY_SECONDS = 300` (5 min) per `business/branch/actor`. Exceeding throws `429` (`code: 'PIN_RATE_LIMITED'`, `retry_after`) and logs `security.pin_brute_force_lockout` via `AuditLogService`.
- **Owner/Admin Auto-Bypass vs Mandatory PIN:**
  - **Auto-bypass for Owner/Admin:** Branch expenses (`ExpenseController::store` — staff requires PIN when `require_expense_pin` is true and `amount > (branch.expense_pin_threshold_override ?? business.expense_pin_threshold ?? 100000)`) and payment voids (`CashierController::voidTransaction`).
  - **Mandatory PIN on sensitive overrides:** Damage fees (`damage_fee > 0` in `ReturnService`), arbitrary late-fee overrides, manual booking/duration price overrides (`BookingService`, `BookingController`, `ExchangeService`).
  - **Late-fee waivers (`ReturnService`):** If `business.allow_cashier_late_fee_waiver == false`, non-Owner receives `403`. Every waiver/reduction requires non-empty `late_fee_waiver_reason` (`422`).

### Booking Timing, Grace Periods & Turnaround Buffers
- **Immediate Walk-In (`is_scheduled = false`):** Skips future-date start validation.
- **Scheduled Bookings (`is_scheduled = true`):** Allows a **5-minute past-start buffer** for cashier form completion; timestamps >5 minutes in the past fail with `422`.
- **Pickup Grace (`booking_grace_period_minutes`):** Default `60` min (range `5..1440`), computed via `BookingAvailabilityService::computeGraceExpiresAt`.
- **Return Late-Fee Grace (`return_grace_period_minutes`):** Default `15` min, evaluated by `LateFeeCalculatorService` (4-step cascade: unit -> model -> business fixed/% daily -> 0, with `forfeit`/`deductive` grace mode and `hourly_ceil`/`half_hourly_ceil`/`exact_minute` rounding).
- **Turnaround Buffer (`turnaround_buffer_minutes`):** Flutter clients send `turnaround_buffer_minutes` on availability queries and rules forms and enforce gaps client-side; backend currently persists `booking_grace_period_minutes` and `return_grace_period_minutes`. Any backend addition of `turnaround_buffer_minutes` MUST be branch/business-scoped and applied symmetrically to overlap windows in `BookingAvailabilityService`.

---

## 4. Service-Layer Concurrency, Idempotency & Timezone Rules

1. **Transactions & Row Locking:** All multi-step state mutations (booking creation, check-in, return, exchange, cancellation, void, transfer approval/receive) MUST execute inside `DB::transaction(...)` with `->lockForUpdate()` on contested `Asset`, `Booking`, and `CashDrawerShift` rows inside `app/Services/*`.
2. **Idempotency (`app/Services/IdempotencyService.php`):** Wrap critical mutations in `IdempotencyService::execute($request, $businessId, $scope, fn () => ...)`. Uses atomic `Cache::add` (`300s` TTL): replays cached `2xx` responses as `200` with `is_idempotent: true` + `X-Idempotent-Replay: true`, returns `409 IDEMPOTENCY_IN_PROGRESS` on concurrent duplicate, and releases the lock on `4xx`/`5xx`/exceptions.
3. **Shift Enforcement (`app/Services/ShiftEnforcementService.php`):** Call `ShiftEnforcementService::requireActiveShift($branchId, $user, $isCash, $action)` before cash/payment mutations; throws `422` rendered by `bootstrap/app.php` with `code: 'SHIFT_NOT_ACTIVE'`.
4. **Timezone & UTC (`app/Services/TimezoneService.php`):** Store and compare all DB timestamps in UTC. Always convert report/filter dates (`date`, `start_date`, `end_date`) using `TimezoneService::resolveQueryBounds(..., $business->timezone ?? 'Asia/Jakarta')`.

---

## 5. Forbidden Query & Coding Anti-Patterns

- **DO NOT** write ungrouped `->orWhere(...)` / `->orWhereHas(...)` on any `TenantScope`-guarded model — SQL operator precedence (`WHERE business_id = 1 AND a = 1 OR b = 2`) breaks tenant isolation! Always wrap inside `->where(function ($q) { $q->where(...)->orWhere(...); })`.
- **DO NOT** silently fall back to `$business->branches()->first()` or Cabang Pusat when `branch_id` / `X-Branch-Id` is omitted on a write request — always fail with `422`.
- **DO NOT** call `withoutGlobalScopes()` / `withoutGlobalScope(TenantScope::class)` without immediately constraining `->where('business_id', $businessId)` (and branch authorization checks).
- **DO NOT** perform raw `password_verify` against `manager_override_pin` in controllers — always delegate to `ManagerPinVerificationService::verify(...)` so branch scoping, rate limiting, and audit logging stay intact.
- **DO NOT** run multi-table booking/inventory/payment mutations directly in controllers without `DB::transaction` + `lockForUpdate()` in a Service.
- **DO NOT** query local calendar days against UTC columns using naive `whereDate('created_at', $date)` — use `TimezoneService::resolveQueryBounds` (`whereBetween(..., [$bounds['start_utc'], $bounds['end_utc']])`).
- **DO NOT** finish a task while `php artisan test` fails.
