# AGENTS.md — SewaKasir Laravel 12 Backend

## Project Onboarding & Verification Gate (Mandatory)

Before planning or editing any file in this repository, every AI agent MUST:

1. **Read the Architecture & Contract First:**
   - Read `ARCHITECTURE.md`, `API_CONTRACT.md`, and `graphify-out/GRAPH_REPORT.md` before planning edits.
   - When `graphify-out/graph.json` exists, query the knowledge graph (`graphify query` / `query_graph`) before broad grepping.
2. **Reuse Existing Services & Tenancy Guardrails:**
   - Reuse the core services and invariants listed in `ARCHITECTURE.md` (`TenantContext`, `TenantContextMiddleware`, `TenantScope`, `ManagerPinVerificationService`, `IdempotencyService`, `ShiftEnforcementService`, `TimezoneService`, `BookingService`, `BookingAvailabilityService`, `LateFeeCalculatorService`, `ReturnService`, `ExchangeService`). Never duplicate or bypass them.
3. **Verify Before Marking Done:**
   - Run `php artisan test` after every code change.
   - After modifying code files, run `graphify update .` to keep `graphify-out/` current.
   - **Never** mark a task complete while `php artisan test` fails.

---

## Ponytail Engineering Rules

Solve the whole problem with the least new code. The best code is the code never written.

### Before You Write
- Read the task and every file it touches. List every caller, test, migration, route, and policy affected.
- Check what the change could break for tenants (cross-tenant/branch leaks, double-charges, broken API contracts). That is scope. Extra features are not.

### The Smallest Complete Change
1. Does it need to exist? Skip unrequested features, options, and flexibility, and state what you skipped in one line.
2. Already in this codebase (service, scope, middleware, helper)? Use it the way the surrounding code does.
3. Standard PHP / Laravel feature? Use it unless the project has its own house service.
4. Installed Composer package? Use it; never add a dependency for a few lines.
5. Otherwise, write the minimum clear code that fully works.

- Finish every part the task needs, including callers, tests, and fixtures your change breaks.
- No speculative abstractions, wrappers, boilerplate, or "for later" code. Deletion beats addition.
- Keep validation at trust boundaries, `TenantScope` / `TenantContext` isolation, `DB::transaction` + `lockForUpdate()`, `IdempotencyService`, and `ManagerPinVerificationService` intact.
- Comment only the *why* the code cannot show, in one line.
- For bug fixes: grep every caller before editing, then fix the root cause once in shared code.
- New non-trivial logic (branch, loop, money, tenancy, or security) must include a focused feature/unit test.
- Mark any deliberate shortcut with a known limit as `shortcut: <the limit>, <when to upgrade>`.
- End your reply with 1–2 lines stating what you skipped or did not check, and any risk the user should know.
