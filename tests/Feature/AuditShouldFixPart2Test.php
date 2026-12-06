<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\BranchExpense;
use App\Models\BranchMember;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CashDrawerShift;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\PricingTier;
use App\Models\StaffResignationRequest;
use App\Models\TenantNotification;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherUsage;
use App\Services\NotificationService;
use App\Services\TelegramAlertService;
use Carbon\Carbon;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class AuditShouldFixPart2Test extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Affiliate $branchA;
    protected Affiliate $branchB;
    protected User $owner;
    protected User $branchAdminA;
    protected User $staffA;
    protected AssetModel $model;
    protected Asset $asset1;
    protected Customer $customer;
    protected PaymentMethod $cashMethod;
    protected PaymentMethod $qrisMethod;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Cache::store('file')->flush();

        $this->cashMethod = PaymentMethod::create([
            'code' => 'CASH',
            'name' => 'Tunai (Cash)',
            'type' => 'cash',
            'is_active' => true,
        ]);

        $this->qrisMethod = PaymentMethod::create([
            'code' => 'QRIS',
            'name' => 'QRIS',
            'type' => 'qris',
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'name' => 'Owner SF2',
            'email' => 'owner.sf2@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->business = Business::create([
            'name' => 'Rental SF2',
            'slug' => 'rental-sf2',
            'owner_id' => $this->owner->id,
            'timezone' => 'Asia/Jakarta',
            'shift_enforcement_enabled' => true,
            'shift_opening_time' => '09:00',
            'shift_closing_time' => '21:00',
            'shift_grace_period_minutes' => 30,
            'is_active' => true,
        ]);

        $this->branchA = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'SF2-A',
            'slug' => 'sf2-a',
            'name' => 'Cabang SF2 A',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->branchB = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'SF2-B',
            'slug' => 'sf2-b',
            'name' => 'Cabang SF2 B',
            'is_central' => false,
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'manager_override_pin' => Hash::make('123456'),
            'is_active' => true,
        ]);

        $this->branchAdminA = User::create([
            'name' => 'Admin SF2 A',
            'email' => 'admin.sf2@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'affiliate_id' => $this->branchA->id,
            'is_active' => true,
        ]);
        $adminMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->branchAdminA->id,
            'role' => 'admin',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $adminMember->id,
            'affiliate_id' => $this->branchA->id,
        ]);

        $this->staffA = User::create([
            'name' => 'Staff SF2 A',
            'email' => 'staff.sf2@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'staff',
            'affiliate_id' => $this->branchA->id,
            'is_active' => true,
        ]);
        $staffMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->staffA->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $staffMember->id,
            'affiliate_id' => $this->branchA->id,
        ]);

        $category = AssetCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Smartphones',
            'slug' => 'smartphones-sf2',
            'is_addon' => false,
            'is_active' => true,
        ]);

        $this->model = AssetModel::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'iPhone 15 SF2',
            'slug' => 'iphone-15-sf2',
            'brand' => 'Apple',
            'hourly_late_fee' => 25000,
            'is_addon' => false,
            'is_active' => true,
        ]);

        PricingTier::create([
            'model_id' => $this->model->id,
            'duration_unit' => 'day',
            'duration_value' => 1,
            'duration_hours' => 24,
            'price' => 200000,
            'extension_hourly_rate' => 15000,
            'is_active' => true,
        ]);

        $this->asset1 = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->model->id,
            'asset_code' => 'SF2-IP15-01',
            'serial_number' => 'SN-SF2-01',
            'status' => 'ready',
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Pelanggan SF2',
            'phone' => '081233344455',
            'email' => 'customer.sf2@sewakasir.test',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function headersFor(User $user, ?int $branchId = null): array
    {
        auth()->forgetGuards();
        $token = $user->createToken('test')->plainTextToken;
        $headers = [
            'Authorization' => "Bearer {$token}",
            'X-Business-Id' => (string) $this->business->id,
        ];
        if ($branchId !== null) {
            $headers['X-Branch-Id'] = (string) $branchId;
        }
        return $headers;
    }

    public function test_telegram_alert_sanitizes_pii_survives_cache_outage_and_defers_to_terminating(): void
    {
        config([
            'services.telegram_alerts.enabled' => true,
            'services.telegram_alerts.bot_token' => 'test-bot-token',
            'services.telegram_alerts.chat_id' => '-100123456',
            'cache.default' => 'database', // Production default: broken DB must not silence file-cache dedup
        ]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $service = app(TelegramAlertService::class);

        // #15a: QueryException + URL query params + PII are sanitized before sending
        $request = Request::create(
            '/api/v1/customers?token=supersecret123&phone=081299988877&nik=3201010101010001',
            'POST'
        );
        $request->headers->set('X-Business-Id', (string) $this->business->id);

        $sqlEx = new QueryException(
            'mysql',
            'insert into customers (name, phone, email, nik) values (?, ?, ?, ?)',
            ['Budi', '081299988877', 'budi@example.com', '3201010101010001'],
            new RuntimeException(
                "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '081299988877' for key 'phone'; Bearer eyJhbGciOiJIUzI1NiJ9.secret; email=budi@example.com; pin=987654; nik=3201010101010001"
            )
        );

        $formatted = $service->formatExceptionMessage($sqlEx, $request);
        $this->assertStringNotContainsString('supersecret123', $formatted);
        $this->assertStringNotContainsString('081299988877', $formatted);
        $this->assertStringNotContainsString('3201010101010001', $formatted);
        $this->assertStringNotContainsString('budi@example.com', $formatted);
        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $formatted);
        $this->assertStringNotContainsString('987654', $formatted);
        $this->assertStringNotContainsString('insert into customers', $formatted);
        $this->assertStringContainsString('/api/v1/customers', $formatted);
        $this->assertStringNotContainsString('?token=', $formatted);

        // #15b: Even when Cache::store('file') throws (e.g. disk/cache outage), alert is still delivered
        Cache::shouldReceive('store')
            ->with('file')
            ->once()
            ->andThrow(new RuntimeException('File cache disk read-only'));

        $delivered = $service->reportException(new RuntimeException('DB connection refused'), $request);
        $this->assertTrue($delivered);
        Http::assertSentCount(1);
    }

    public function test_exception_handler_defers_telegram_alert_to_terminating(): void
    {
        config([
            'services.telegram_alerts.enabled' => true,
            'services.telegram_alerts.bot_token' => 'test-bot-token',
            'services.telegram_alerts.chat_id' => '-100123456',
            'cache.default' => 'database',
        ]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        app(ExceptionHandler::class)->report(new RuntimeException('Deferred 500 boom'));
        Http::assertNothingSent();

        $this->app->terminate();
        Http::assertSentCount(1);
    }

    public function test_blind_closing_redacts_total_revenue_and_cash_transactions_for_non_owner_staff(): void
    {
        $shift = CashDrawerShift::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'opened_by' => $this->staffA->id,
            'shift_number' => 'SHF-BLIND-SF2',
            'opening_cash_float' => 500000,
            'status' => 'open',
            'opened_at' => Carbon::now()->subHour(),
        ]);

        $booking = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-BLIND-SF2',
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'start_at' => Carbon::now()->subHour(),
            'end_at' => Carbon::now()->addHours(23),
            'duration_hours' => 24,
            'status' => 'rented',
            'total_bill' => 400000,
            'remaining_balance' => 0,
            'payment_status' => 'paid',
        ]);

        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $shift->id,
            'transaction_code' => 'TX-CASH-SF2',
            'receipt_number' => 'REC-CASH-SF2',
            'booking_id' => $booking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'settlement',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 250000,
            'cash_received' => 300000,
            'cash_change' => 50000,
            'transacted_at' => Carbon::now()->subMinutes(20),
        ]);

        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $shift->id,
            'transaction_code' => 'TX-QRIS-SF2',
            'receipt_number' => 'REC-QRIS-SF2',
            'booking_id' => $booking->id,
            'payment_method_id' => $this->qrisMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'settlement',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 150000,
            'cash_received' => 0,
            'cash_change' => 0,
            'transacted_at' => Carbon::now()->subMinutes(10),
        ]);

        // Non-owner staff cannot reverse-calculate cash revenue from total_revenue or recent_transactions
        $staffResp = $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->getJson('/api/v1/cashier/closing-summary?branch_id=' . $this->branchA->id)
            ->assertOk();

        $this->assertNull($staffResp->json('data.total_revenue'));
        $this->assertNull($staffResp->json('data.breakdown_by_branch.0.total_revenue'));
        $this->assertNull($staffResp->json('data.breakdown_by_branch.0.cash_revenue'));

        $txs = collect($staffResp->json('data.recent_transactions'));
        $cashTx = $txs->firstWhere('transaction_code', 'TX-CASH-SF2');
        $qrisTx = $txs->firstWhere('transaction_code', 'TX-QRIS-SF2');

        $this->assertNotNull($cashTx);
        $this->assertNull($cashTx['amount']);
        $this->assertNull($cashTx['cash_received']);
        $this->assertNull($cashTx['cash_change']);
        $this->assertTrue($cashTx['is_blind_close']);

        $this->assertNotNull($qrisTx);
        $this->assertEquals(150000.0, (float) $qrisTx['amount']);
        $this->assertFalse($qrisTx['is_blind_close']);

        // Owner retains visibility of total_revenue & transaction amounts
        $ownerResp = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->getJson('/api/v1/cashier/closing-summary?branch_id=' . $this->branchA->id)
            ->assertOk();

        $this->assertEquals(400000.0, (float) $ownerResp->json('data.total_revenue'));
        $ownerCashTx = collect($ownerResp->json('data.recent_transactions'))->firstWhere('transaction_code', 'TX-CASH-SF2');
        $this->assertEquals(250000.0, (float) $ownerCashTx['amount']);
    }

    public function test_closed_overnight_shift_drawer_totals_are_scoped_by_shift_id(): void
    {
        // Today in WIB is 2026-12-06; overnight shift ran 2026-12-05 22:00 WIB -> 2026-12-06 06:00 WIB
        Carbon::setTestNow(Carbon::parse('2026-12-06 08:00:00', 'Asia/Jakarta')->utc());

        $openedAtUtc = Carbon::parse('2026-12-05 22:00:00', 'Asia/Jakarta')->utc();
        $preMidnightTxUtc = Carbon::parse('2026-12-05 23:15:00', 'Asia/Jakarta')->utc();
        $postMidnightTxUtc = Carbon::parse('2026-12-06 02:00:00', 'Asia/Jakarta')->utc();
        $closedAtUtc = Carbon::parse('2026-12-06 06:00:00', 'Asia/Jakarta')->utc();

        $overnightShift = CashDrawerShift::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'opened_by' => $this->staffA->id,
            'closed_by' => $this->staffA->id,
            'shift_number' => 'SHF-OVERNIGHT-01',
            'opening_cash_float' => 500000,
            'expected_cash_total' => 700000,
            'actual_cash_counted' => 700000,
            'cash_difference' => 0,
            'status' => 'closed',
            'opened_at' => $openedAtUtc,
            'closed_at' => $closedAtUtc,
        ]);

        $booking = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-OVN-01',
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'start_at' => $preMidnightTxUtc,
            'end_at' => $preMidnightTxUtc->copy()->addDay(),
            'duration_hours' => 24,
            'status' => 'rented',
            'total_bill' => 250000,
            'remaining_balance' => 0,
            'payment_status' => 'paid',
        ]);

        // Pre-midnight (yesterday WIB) inflow 200k + refund outflow 30k belonging to overnightShift
        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $overnightShift->id,
            'transaction_code' => 'TX-OVN-PRE-IN',
            'receipt_number' => 'REC-OVN-1',
            'booking_id' => $booking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'settlement',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 200000,
            'cash_received' => 200000,
            'cash_change' => 0,
            'transacted_at' => $preMidnightTxUtc,
        ]);

        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $overnightShift->id,
            'transaction_code' => 'TX-OVN-PRE-OUT',
            'receipt_number' => 'REC-OVN-2',
            'booking_id' => $booking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'refund',
            'status' => 'completed',
            'direction' => 'outflow',
            'amount' => 30000,
            'cash_received' => 0,
            'cash_change' => 0,
            'transacted_at' => $preMidnightTxUtc->copy()->addMinutes(5),
        ]);

        // Post-midnight (today WIB) inflow 50k + cash drawer expense 20k belonging to overnightShift
        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $overnightShift->id,
            'transaction_code' => 'TX-OVN-POST-IN',
            'receipt_number' => 'REC-OVN-3',
            'booking_id' => $booking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'extension',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 50000,
            'cash_received' => 50000,
            'cash_change' => 0,
            'transacted_at' => $postMidnightTxUtc,
        ]);

        BranchExpense::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $overnightShift->id,
            'expense_number' => 'EXP-OVN-01',
            'category' => 'operational',
            'title' => 'Beli Air Galon',
            'amount' => 20000,
            'payment_source' => 'cash_drawer',
            'status' => 'disbursed',
            'requested_by' => $this->staffA->id,
            'approved_by' => $this->owner->id,
            'disbursed_at' => $postMidnightTxUtc,
        ]);

        // Orphaned cash tx today (shift_id = null) must NOT pollute shift-scoped drawer reconciliation
        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => null,
            'transaction_code' => 'TX-OVN-ORPHAN',
            'receipt_number' => 'REC-OVN-ORPHAN',
            'booking_id' => $booking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'settlement',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 99000,
            'cash_received' => 99000,
            'cash_change' => 0,
            'transacted_at' => $postMidnightTxUtc->copy()->addHour(),
        ]);

        $resp = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->getJson('/api/v1/cashier/closing-summary?branch_id=' . $this->branchA->id . '&date=2026-12-06')
            ->assertOk();

        // Expected: 500k float + (200k + 50k) - 30k refund - 20k expense = 700k (exact match with closed shift)
        $this->assertEquals(500000.0, (float) $resp->json('data.cash_reconciliation.opening_cash_float'));
        $this->assertEquals(220000.0, (float) $resp->json('data.cash_reconciliation.net_cash_revenue'));
        $this->assertEquals(20000.0, (float) $resp->json('data.cash_reconciliation.cash_drawer_expenses'));
        $this->assertEquals(700000.0, (float) $resp->json('data.cash_reconciliation.expected_cash_in_drawer'));
    }

    public function test_shift_schedule_get_and_put_enforce_roles_and_branch_overrides(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06 23:00:00', 'Asia/Jakarta')->utc());

        // Non-owner staff cannot update shift schedule
        $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->putJson('/api/v1/cashier/shift/schedule', [
                'shift_opening_time' => '10:00',
            ])
            ->assertStatus(403);

        // Branch-restricted admin cannot update another branch's schedule
        $this->withHeaders($this->headersFor($this->branchAdminA, $this->branchA->id))
            ->putJson('/api/v1/cashier/shift/schedule', [
                'branch_id' => $this->branchB->id,
                'branch_opening_override' => '08:00',
                'branch_closing_override' => '20:00',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        // Owner updates business schedule + branchA overnight override (22:00 -> 06:00)
        $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->putJson('/api/v1/cashier/shift/schedule', [
                'shift_enforcement_enabled' => true,
                'shift_opening_time' => '08:30',
                'shift_closing_time' => '21:30',
                'shift_grace_period_minutes' => 45,
                'branch_id' => $this->branchA->id,
                'branch_opening_override' => '22:00',
                'branch_closing_override' => '06:00',
            ])
            ->assertOk()
            ->assertJsonPath('data.shift_opening_time', '22:00')
            ->assertJsonPath('data.shift_closing_time', '06:00')
            ->assertJsonPath('data.shift_grace_period_minutes', 45)
            ->assertJsonPath('data.is_overnight', true);

        // GET /cashier/shift/schedule at 23:00 WIB for branchA (no open shift) -> opening_required
        $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->getJson('/api/v1/cashier/shift/schedule?branch_id=' . $this->branchA->id)
            ->assertOk()
            ->assertJsonPath('data.shift_opening_time', '22:00')
            ->assertJsonPath('data.shift_closing_time', '06:00')
            ->assertJsonPath('data.is_overnight', true)
            ->assertJsonPath('data.operational_state', 'opening_required')
            ->assertJsonPath('data.has_active_shift', false);
    }

    public function test_n_plus_one_and_unbounded_scan_guards(): void
    {
        // #18a: DashboardController::kpi eager-loads business & items.assetModel (no N+1 per overdue booking)
        for ($i = 1; $i <= 5; $i++) {
            $b = Booking::withoutGlobalScopes()->create([
                'business_id' => $this->business->id,
                'affiliate_id' => $this->branchA->id,
                'asset_model_id' => $this->model->id,
                'asset_unit_id' => $this->asset1->id,
                'customer_id' => $this->customer->id,
                'created_by' => $this->staffA->id,
                'booking_code' => "BK-KPI-OVR-{$i}",
                'start_at' => Carbon::now()->subHours(30),
                'end_at' => Carbon::now()->subHours(3),
                'duration_hours' => 24,
                'status' => 'rented',
                'total_bill' => 200000,
                'payment_status' => 'paid',
            ]);
            BookingItem::create([
                'booking_id' => $b->id,
                'asset_id' => $this->asset1->id,
                'asset_model_id' => $this->model->id,
                'item_type' => 'primary',
                'unit_price' => 200000,
                'status' => 'active',
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->getJson('/api/v1/dashboard/kpi?branch_id=' . $this->branchA->id)
            ->assertOk()
            ->assertJsonCount(5, 'data.overdue_alerts');
        $kpiQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $businessLookups = collect($kpiQueries)->filter(
            fn ($q) => str_contains(strtolower($q['query']), 'from "businesses"')
        )->count();
        // Should be <= 3 (middleware + kpi business + single eager-load), never 5+ N+1 queries
        $this->assertLessThanOrEqual(3, $businessLookups);

        // #18b: Booking::active_item memoizes across repeated accessor reads without repeating SQL queries
        $freshBooking = Booking::withoutGlobalScopes()->where('booking_code', 'BK-KPI-OVR-1')->firstOrFail();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $first = $freshBooking->active_item;
        $second = $freshBooking->primary_item;
        $asset1 = $freshBooking->active_asset;
        $asset2 = $freshBooking->primary_asset;
        $memoQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotNull($first);
        $this->assertSame($first->id, $second?->id);
        $this->assertSame($asset1?->id, $asset2?->id);
        $bookingItemQueries = collect($memoQueries)->filter(
            fn ($q) => str_contains(strtolower($q['query']), 'from "booking_items"')
        )->count();
        $this->assertSame(1, $bookingItemQueries);

        // #18c: NotificationService::markResignationNotificationDecided filters in SQL (dedup_key & json payload)
        $staffMember = BusinessMember::where('business_id', $this->business->id)
            ->where('user_id', $this->staffA->id)
            ->firstOrFail();

        $resignA = StaffResignationRequest::create([
            'business_id' => $this->business->id,
            'business_member_id' => $staffMember->id,
            'user_id' => $this->staffA->id,
            'status' => 'approved',
            'reason' => 'Resign A',
            'decision_notes' => 'Disetujui',
        ]);
        $resignOther = StaffResignationRequest::create([
            'business_id' => $this->business->id,
            'business_member_id' => $staffMember->id,
            'user_id' => $this->staffA->id,
            'status' => 'pending',
            'reason' => 'Resign Other',
        ]);

        $notifDedup = TenantNotification::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'category' => 'membership',
            'type' => 'staff.resignation_submitted',
            'title' => 'Resign A (dedup)',
            'body' => 'Body',
            'dedup_key' => "resignation.submitted:{$resignA->id}",
            'action_payload' => ['resignation_request_id' => $resignA->id, 'status' => 'pending'],
        ]);
        $notifLegacyPayload = TenantNotification::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'category' => 'membership',
            'type' => 'resignation_request',
            'title' => 'Resign A (legacy payload only)',
            'body' => 'Body',
            'dedup_key' => null,
            'action_payload' => ['resignation_id' => $resignA->id, 'status' => 'pending'],
        ]);
        $notifUnrelated = TenantNotification::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'category' => 'membership',
            'type' => 'staff.resignation_submitted',
            'title' => 'Resign Other',
            'body' => 'Body',
            'dedup_key' => "resignation.submitted:{$resignOther->id}",
            'action_payload' => ['resignation_request_id' => $resignOther->id, 'status' => 'pending'],
        ]);

        app(NotificationService::class)->markResignationNotificationDecided($resignA);

        $this->assertSame('approved', $notifDedup->fresh()->action_payload['status']);
        $this->assertNotNull($notifDedup->fresh()->read_at);
        $this->assertSame('approved', $notifLegacyPayload->fresh()->action_payload['status']);
        $this->assertNotNull($notifLegacyPayload->fresh()->read_at);
        $this->assertSame('pending', $notifUnrelated->fresh()->action_payload['status']);
        $this->assertNull($notifUnrelated->fresh()->read_at);

        // #18d: VoucherController::show requires Owner and paginates usages
        $voucher = Voucher::create([
            'business_id' => $this->business->id,
            'created_by' => $this->owner->id,
            'code' => 'PAGE20',
            'name' => 'Paginated Voucher',
            'discount_percentage' => 20,
            'min_transaction_amount' => 50000,
            'start_at' => Carbon::now()->subDay(),
            'end_at' => Carbon::now()->addMonth(),
            'is_active' => true,
        ]);

        $anyBooking = Booking::withoutGlobalScopes()->firstOrFail();
        for ($u = 1; $u <= 4; $u++) {
            VoucherUsage::create([
                'voucher_id' => $voucher->id,
                'booking_id' => $anyBooking->id,
                'customer_id' => $this->customer->id,
                'discount_amount' => 10000 * $u,
                'used_at' => Carbon::now()->subMinutes(10 - $u),
            ]);
        }

        // Non-owner staff is forbidden from viewing voucher details & customer usage list
        $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->getJson("/api/v1/vouchers/{$voucher->id}")
            ->assertStatus(403);

        // Owner receives paginated usages (per_page=2 -> 2 items, total=4, last_page=2)
        $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->getJson("/api/v1/vouchers/{$voucher->id}?per_page=2")
            ->assertOk()
            ->assertJsonPath('data.code', 'PAGE20')
            ->assertJsonCount(2, 'data.usages')
            ->assertJsonPath('data.usages_pagination.total', 4)
            ->assertJsonPath('data.usages_pagination.per_page', 2)
            ->assertJsonPath('data.usages_pagination.last_page', 2);
    }
}
