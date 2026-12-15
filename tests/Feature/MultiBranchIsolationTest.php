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
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MultiBranchIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected Business $bizA;
    protected Business $bizForeign;
    protected Affiliate $branchPusat;
    protected Affiliate $branchB;
    protected Affiliate $branchForeign;

    protected User $ownerA;
    protected User $staffPusat;
    protected User $adminPusat;
    protected User $staffB;
    protected User $supervisorB;
    protected User $ownerForeign;

    protected BusinessMember $memberStaffPusat;
    protected BusinessMember $memberSupervisorB;

    protected AssetModel $modelA;
    protected Asset $unitPusat1;
    protected Asset $unitPusat2;
    protected Asset $unitB1;
    protected Asset $unitB2;

    protected Customer $customerA;
    protected PaymentMethod $cashMethod;
    protected PaymentMethod $gopayMethod;

    protected CashDrawerShift $shiftPusat;
    protected CashDrawerShift $shiftB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cashMethod = PaymentMethod::firstOrCreate(
            ['code' => 'CASH'],
            ['name' => 'Tunai', 'is_active' => true]
        );
        $this->gopayMethod = PaymentMethod::firstOrCreate(
            ['code' => 'GOPAY'],
            ['name' => 'GoPay', 'is_active' => true]
        );

        // Business A + Owner (with legacy affiliate_id pointing to Cabang Pusat to prove consolidated mode never leaks into Pusat)
        $this->ownerA = User::create([
            'name' => 'Owner Biz A',
            'email' => 'owner.iso@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->bizA = Business::create([
            'name' => 'SewaKasir MultiBranch Corp',
            'slug' => 'sewakasir-multibranch-corp',
            'owner_id' => $this->ownerA->id,
            'timezone' => 'Asia/Jakarta',
            'shift_enforcement_enabled' => true,
            'require_expense_pin' => true,
            'expense_pin_threshold' => 100000.00,
            'is_active' => true,
            'payment_methods_config' => [
                'cash_enabled' => true,
                'bank_transfer_enabled' => true,
                'qris_statis_enabled' => false,
                'ewallet_enabled' => true,
                'ewallet_providers' => [
                    'shopeepay' => true,
                    'dana' => true,
                    'gopay' => true,
                    'linkaja' => true,
                    'ovo' => true,
                ],
            ],
        ]);

        $this->branchPusat = Affiliate::create([
            'business_id' => $this->bizA->id,
            'code' => 'PST',
            'name' => 'Cabang Pusat',
            'slug' => 'cabang-pusat-iso',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->branchB = Affiliate::create([
            'business_id' => $this->bizA->id,
            'code' => 'CBB',
            'name' => 'Cabang B Selatan',
            'slug' => 'cabang-b-selatan-iso',
            'is_central' => false,
            'is_active' => true,
        ]);

        $this->ownerA->update(['affiliate_id' => $this->branchPusat->id]);

        BusinessMember::create([
            'business_id' => $this->bizA->id,
            'user_id' => $this->ownerA->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // Staff assigned strictly to Cabang Pusat (Branch A)
        $this->staffPusat = User::create([
            'name' => 'Staff Cabang Pusat',
            'email' => 'staff.pusat@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'staff',
            'affiliate_id' => $this->branchPusat->id,
            'is_active' => true,
        ]);
        $this->memberStaffPusat = BusinessMember::create([
            'business_id' => $this->bizA->id,
            'user_id' => $this->staffPusat->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $this->memberStaffPusat->id,
            'affiliate_id' => $this->branchPusat->id,
        ]);

        // Branch-restricted Admin assigned strictly to Cabang Pusat
        $this->adminPusat = User::create([
            'name' => 'Admin Cabang Pusat',
            'email' => 'admin.pusat@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'affiliate_id' => $this->branchPusat->id,
            'manager_override_pin' => Hash::make('111222'),
            'is_active' => true,
        ]);
        $memberAdminPusat = BusinessMember::create([
            'business_id' => $this->bizA->id,
            'user_id' => $this->adminPusat->id,
            'role' => 'admin',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $memberAdminPusat->id,
            'affiliate_id' => $this->branchPusat->id,
        ]);

        // Staff & Supervisor assigned strictly to Branch B
        $this->staffB = User::create([
            'name' => 'Staff Cabang B',
            'email' => 'staff.b@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'staff',
            'affiliate_id' => $this->branchB->id,
            'is_active' => true,
        ]);
        $memberStaffB = BusinessMember::create([
            'business_id' => $this->bizA->id,
            'user_id' => $this->staffB->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $memberStaffB->id,
            'affiliate_id' => $this->branchB->id,
        ]);

        $this->supervisorB = User::create([
            'name' => 'Supervisor Cabang B',
            'email' => 'supervisor.b@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'affiliate_id' => $this->branchB->id,
            'manager_override_pin' => Hash::make('009988'),
            'is_active' => true,
        ]);
        $this->memberSupervisorB = BusinessMember::create([
            'business_id' => $this->bizA->id,
            'user_id' => $this->supervisorB->id,
            'role' => 'admin',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $this->memberSupervisorB->id,
            'affiliate_id' => $this->branchB->id,
        ]);

        // Foreign Business B for cross-tenant spoofing tests
        $this->ownerForeign = User::create([
            'name' => 'Owner Foreign',
            'email' => 'owner.foreign@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'owner',
            'is_active' => true,
        ]);
        $this->bizForeign = Business::create([
            'name' => 'Foreign Rental Corp',
            'slug' => 'foreign-rental-corp',
            'owner_id' => $this->ownerForeign->id,
            'is_active' => true,
        ]);
        $this->branchForeign = Affiliate::create([
            'business_id' => $this->bizForeign->id,
            'code' => 'FRG',
            'name' => 'Cabang Foreign',
            'slug' => 'cabang-foreign-iso',
            'is_central' => true,
            'is_active' => true,
        ]);
        BusinessMember::create([
            'business_id' => $this->bizForeign->id,
            'user_id' => $this->ownerForeign->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // Shifts open at both branches
        $this->shiftPusat = CashDrawerShift::create([
            'business_id' => $this->bizA->id,
            'branch_id' => $this->branchPusat->id,
            'opened_by' => $this->staffPusat->id,
            'shift_number' => 'SHF-PST-ISO-01',
            'status' => 'open',
            'opened_at' => Carbon::now()->subHour(),
            'opening_cash_float' => 100000.00,
        ]);

        $this->shiftB = CashDrawerShift::create([
            'business_id' => $this->bizA->id,
            'branch_id' => $this->branchB->id,
            'opened_by' => $this->staffB->id,
            'shift_number' => 'SHF-CBB-ISO-01',
            'status' => 'open',
            'opened_at' => Carbon::now()->subHour(),
            'opening_cash_float' => 150000.00,
        ]);

        // Catalog, Pricing, Units, Customer
        $cat = AssetCategory::create([
            'business_id' => $this->bizA->id,
            'name' => 'Kamera',
            'slug' => 'kamera-iso',
            'is_addon' => false,
            'is_active' => true,
        ]);

        $this->modelA = AssetModel::create([
            'business_id' => $this->bizA->id,
            'category_id' => $cat->id,
            'brand' => 'Sony',
            'name' => 'Sony A7 IV',
            'slug' => 'sony-a7-iv-iso',
            'is_addon' => false,
            'is_active' => true,
        ]);

        PricingTier::create([
            'model_id' => $this->modelA->id,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'price' => 200000.00,
            'extension_hourly_rate' => 20000.00,
            'is_active' => true,
        ]);

        $this->unitPusat1 = Asset::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->branchPusat->id,
            'model_id' => $this->modelA->id,
            'asset_code' => 'PST-CAM-01',
            'serial_number' => 'SN-PST-01',
            'status' => 'ready',
        ]);
        $this->unitPusat2 = Asset::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->branchPusat->id,
            'model_id' => $this->modelA->id,
            'asset_code' => 'PST-CAM-02',
            'serial_number' => 'SN-PST-02',
            'status' => 'ready',
        ]);

        $this->unitB1 = Asset::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->branchB->id,
            'model_id' => $this->modelA->id,
            'asset_code' => 'CBB-CAM-01',
            'serial_number' => 'SN-CBB-01',
            'status' => 'ready',
        ]);
        $this->unitB2 = Asset::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->branchB->id,
            'model_id' => $this->modelA->id,
            'asset_code' => 'CBB-CAM-02',
            'serial_number' => 'SN-CBB-02',
            'status' => 'ready',
        ]);

        $this->customerA = Customer::create([
            'business_id' => $this->bizA->id,
            'name' => 'Pelanggan MultiBranch',
            'phone' => '081234500099',
        ]);
    }

    protected function headersFor(User $user, ?int $businessId = null, ?int $branchId = null): array
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('iso-test')->plainTextToken;
        $headers = [
            'Authorization' => "Bearer {$token}",
            'X-Business-Id' => (string) ($businessId ?? $this->bizA->id),
        ];
        if ($branchId !== null) {
            $headers['X-Branch-Id'] = (string) $branchId;
        }
        return $headers;
    }

    protected function createActiveBooking(Affiliate $branch, Asset $unit, User $creator, string $code): Booking
    {
        $unit->update(['status' => 'rented']);
        $booking = Booking::withoutGlobalScopes()->create([
            'business_id' => $branch->business_id,
            'affiliate_id' => $branch->id,
            'booking_code' => $code,
            'asset_model_id' => $unit->model_id,
            'asset_unit_id' => $unit->id,
            'customer_id' => $this->customerA->id,
            'created_by' => $creator->id,
            'start_at' => Carbon::now()->subHours(2),
            'end_at' => Carbon::now()->addHours(22),
            'duration_hours' => 24,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'status' => 'rented',
            'subtotal_amount' => 200000,
            'primary_subtotal' => 200000,
            'total_bill' => 200000,
            'remaining_balance' => 0,
            'payment_status' => 'paid',
        ]);

        BookingItem::create([
            'booking_id' => $booking->id,
            'asset_id' => $unit->id,
            'asset_model_id' => $unit->model_id,
            'item_type' => 'primary',
            'unit_price' => 200000,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'status' => 'active',
        ]);

        return $booking;
    }

    public function test_staff_from_branch_a_cannot_read_update_void_return_or_exchange_branch_b_records(): void
    {
        $bookingB = $this->createActiveBooking($this->branchB, $this->unitB1, $this->staffB, 'BK-CBB-IDOR-1');

        $txB = PaymentTransaction::withoutGlobalScopes()->create([
            'business_id' => $this->bizA->id,
            'branch_id' => $this->branchB->id,
            'shift_id' => $this->shiftB->id,
            'transaction_code' => 'TX-CBB-IDOR-1',
            'receipt_number' => 'REC-CBB-IDOR-1',
            'booking_id' => $bookingB->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffB->id,
            'type' => 'settlement',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 200000,
            'cash_received' => 200000,
            'cash_change' => 0,
            'transacted_at' => Carbon::now(),
        ]);

        $expenseB = BranchExpense::withoutGlobalScopes()->create([
            'business_id' => $this->bizA->id,
            'branch_id' => $this->branchB->id,
            'shift_id' => $this->shiftB->id,
            'expense_number' => 'EXP-CBB-IDOR-1',
            'category' => 'supplies',
            'title' => 'Pengeluaran Cabang B',
            'amount' => 50000,
            'payment_source' => 'cash_drawer',
            'status' => 'disbursed',
            'requested_by' => $this->staffB->id,
            'approved_by' => $this->staffB->id,
            'disbursed_at' => Carbon::now(),
        ]);

        // 1. Booking IDOR (show, extend, return, exchange) -> 404
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->getJson("/api/v1/bookings/{$bookingB->id}")
            ->assertStatus(404);

        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson("/api/v1/bookings/{$bookingB->id}/extend", ['additional_hours' => 6])
            ->assertStatus(404);

        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson("/api/v1/bookings/{$bookingB->id}/return", [
                'condition_grade' => 'A',
                'checklist_results' => ['screen_good' => true],
            ])
            ->assertStatus(404);

        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson("/api/v1/bookings/{$bookingB->id}/exchange", [
                'old_asset_id' => $this->unitB1->id,
                'new_asset_id' => $this->unitB2->id,
                'reported_issue_category' => 'function_performance',
                'customer_complaint' => 'Lensa blur',
            ])
            ->assertStatus(404);

        // 2. Asset IDOR (show, update, destroy) -> 404
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->getJson("/api/v1/assets/{$this->unitB2->id}")
            ->assertStatus(404);

        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->putJson("/api/v1/assets/{$this->unitB2->id}", ['notes' => 'Tampered'])
            ->assertStatus(404);

        // Even branch-assigned Admin from Branch A cannot edit/delete Branch B assets or Branch B payment settings
        $this->withHeaders($this->headersFor($this->adminPusat, $this->bizA->id, $this->branchPusat->id))
            ->deleteJson("/api/v1/assets/{$this->unitB2->id}")
            ->assertStatus(404);

        $this->withHeaders($this->headersFor($this->adminPusat, $this->bizA->id, $this->branchPusat->id))
            ->putJson('/api/v1/payment-settings', [
                'branch_id' => $this->branchB->id,
                'cash_enabled' => false,
            ])
            ->assertStatus(403);

        // 3. Payment Transaction void & receipt IDOR -> 404
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson("/api/v1/cashier/transactions/{$txB->id}/void", [
                'reason' => 'Cross branch void attempt',
                'manager_pin' => '111222',
            ])
            ->assertStatus(404);

        $receiptRes = $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->getJson("/api/v1/cashier/transactions/{$txB->receipt_number}/receipt");
        $this->assertTrue(in_array($receiptRes->status(), [403, 404], true));

        // 4. Branch Expense void, approve & receipt IDOR -> 404
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson("/api/v1/cashier/expenses/{$expenseB->id}/void", [
                'reason' => 'Cross branch expense void',
                'manager_pin' => '111222',
            ])
            ->assertStatus(404);

        $this->withHeaders($this->headersFor($this->adminPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson("/api/v1/cashier/expenses/{$expenseB->id}/approve")
            ->assertStatus(404);

        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->getJson("/api/v1/cashier/expenses/{$expenseB->id}/receipt-file")
            ->assertStatus(404);

        // 5. Shift close & open & history cross-branch attempts -> 403/404
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson('/api/v1/cashier/shift/open', [
                'branch_id' => $this->branchB->id,
                'opening_cash_float' => 50000,
            ])
            ->assertStatus(403);

        $closeRes = $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson('/api/v1/cashier/shift/close', [
                'shift_id' => $this->shiftB->id,
                'actual_cash_counted' => 150000,
            ]);
        $this->assertTrue(in_array($closeRes->status(), [403, 404, 422], true));
        $this->assertSame('open', $this->shiftB->fresh()->status);

        // Verify Branch B records remain untouched
        $this->assertSame('completed', $txB->fresh()->status);
        $this->assertSame('disbursed', $expenseB->fresh()->status);
        $this->assertSame('rented', $bookingB->fresh()->status);
        $this->assertSame('ready', $this->unitB2->fresh()->status);
    }

    public function test_spoofed_x_branch_id_from_another_business_or_unauthorized_branch_is_rejected_with_403(): void
    {
        // Owner A spoofing foreign Business B's branch in X-Branch-Id header -> 403
        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id, $this->branchForeign->id))
            ->getJson('/api/v1/bookings')
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        // Owner A spoofing foreign X-Branch-Id EVEN with all_branches=1 -> still 403
        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id, $this->branchForeign->id))
            ->getJson('/api/v1/cashier/closing-summary?all_branches=1')
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        // Staff A spoofing sibling Branch B in X-Branch-Id -> 403
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchB->id))
            ->getJson('/api/v1/assets')
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        // Branch-assigned Admin A spoofing sibling Branch B in X-Branch-Id -> 403
        $this->withHeaders($this->headersFor($this->adminPusat, $this->bizA->id, $this->branchB->id))
            ->getJson('/api/v1/dashboard/kpi')
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        // Owner A probing foreign branch via payment-settings / payment-methods query param -> 403 & no cache poisoning
        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->getJson('/api/v1/payment-settings?branch_id=' . $this->branchForeign->id)
            ->assertStatus(403);
        $this->assertFalse(Cache::has("branch_{$this->branchForeign->id}_payment_settings"));

        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->getJson('/api/v1/cashier/payment-methods?branch_id=' . $this->branchForeign->id)
            ->assertStatus(403);
        $this->assertFalse(Cache::has("branch_{$this->branchForeign->id}_payment_methods"));
    }

    public function test_non_owner_staff_omitting_x_branch_id_cannot_access_consolidated_all_branch_data(): void
    {
        $bookingPusat = $this->createActiveBooking($this->branchPusat, $this->unitPusat1, $this->staffPusat, 'BK-PST-CONSOL');
        $bookingB = $this->createActiveBooking($this->branchB, $this->unitB1, $this->staffB, 'BK-CBB-CONSOL');

        PaymentTransaction::withoutGlobalScopes()->create([
            'business_id' => $this->bizA->id,
            'branch_id' => $this->branchPusat->id,
            'shift_id' => $this->shiftPusat->id,
            'transaction_code' => 'TX-PST-C1',
            'receipt_number' => 'REC-PST-C1',
            'booking_id' => $bookingPusat->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffPusat->id,
            'type' => 'settlement',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 200000,
            'transacted_at' => Carbon::now(),
        ]);

        PaymentTransaction::withoutGlobalScopes()->create([
            'business_id' => $this->bizA->id,
            'branch_id' => $this->branchB->id,
            'shift_id' => $this->shiftB->id,
            'transaction_code' => 'TX-CBB-C1',
            'receipt_number' => 'REC-CBB-C1',
            'booking_id' => $bookingB->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffB->id,
            'type' => 'settlement',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 350000,
            'transacted_at' => Carbon::now(),
        ]);

        BranchExpense::withoutGlobalScopes()->create([
            'business_id' => $this->bizA->id,
            'branch_id' => $this->branchB->id,
            'shift_id' => $this->shiftB->id,
            'expense_number' => 'EXP-CBB-CONSOL',
            'category' => 'supplies',
            'title' => 'Secret Branch B Expense',
            'amount' => 75000,
            'payment_source' => 'cash_drawer',
            'status' => 'disbursed',
            'requested_by' => $this->staffB->id,
            'approved_by' => $this->staffB->id,
            'disbursed_at' => Carbon::now(),
        ]);

        // Even Cabang Pusat (is_central=true) staff omitting X-Branch-Id MUST stay restricted to Cabang Pusat
        $bookingsRes = $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id))
            ->getJson('/api/v1/bookings');
        $bookingsRes->assertOk();
        $bookingCodes = collect($bookingsRes->json('data.data'))->pluck('booking_code')->all();
        $this->assertContains('BK-PST-CONSOL', $bookingCodes);
        $this->assertNotContains('BK-CBB-CONSOL', $bookingCodes);

        $this->shiftPusat->update(['status' => 'closed', 'closed_at' => Carbon::now()]);

        $closingRes = $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id))
            ->getJson('/api/v1/cashier/closing-summary');
        $closingRes->assertOk()
            ->assertJsonPath('data.is_consolidated', false)
            ->assertJsonPath('data.branch_id', $this->branchPusat->id)
            ->assertJsonPath('data.total_revenue', 200000);

        $expensesRes = $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id))
            ->getJson('/api/v1/cashier/expenses');
        $expensesRes->assertOk()
            ->assertJsonPath('data.is_consolidated', false)
            ->assertJsonPath('data.branch_id', $this->branchPusat->id)
            ->assertJsonPath('data.summary.total_expenses', 0);

        $shiftHistRes = $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id))
            ->getJson('/api/v1/cashier/shift/history');
        $shiftHistRes->assertOk();
        $shiftBranchIds = collect($shiftHistRes->json('data'))->pluck('branch_id')->unique()->all();
        $this->assertSame([$this->branchPusat->id], $shiftBranchIds);

        // Explicit all_branches=1 rejected with 403 for non-owner staff (even Cabang Pusat staff)
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id))
            ->getJson('/api/v1/bookings?all_branches=1')
            ->assertStatus(403);
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id))
            ->getJson('/api/v1/cashier/closing-summary?all_branches=1')
            ->assertStatus(403);
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id))
            ->getJson('/api/v1/cashier/expenses?all_branches=1')
            ->assertStatus(403);
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id))
            ->getJson('/api/v1/cashier/shift/history?all_branches=1')
            ->assertStatus(403);
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id))
            ->getJson('/api/v1/dashboard/kpi?all_branches=1')
            ->assertStatus(403);
    }

    public function test_consolidated_mode_write_operations_require_explicit_branch_id_with_422(): void
    {
        // Owner omits X-Branch-Id and branch_id -> MUST return 422 (never silently fall back to Cabang Pusat)
        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->postJson('/api/v1/bookings', [
                'customer_name' => 'No Branch Booking',
                'customer_phone' => '081900001234',
                'asset_ids' => [$this->unitPusat1->id],
                'duration_hours' => 24,
                'payment_method_id' => $this->cashMethod->id,
                'cash_received' => 200000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['branch_id']);

        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->postJson('/api/v1/assets', [
                'model_id' => $this->modelA->id,
                'asset_code' => 'NO-BR-01',
                'serial_number' => 'SN-NOBR-01',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'BRANCH_REQUIRED');

        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->postJson('/api/v1/inventory/bulk-import', [
                'items' => [
                    ['model_name' => 'Sony A7 IV', 'daily_rate' => 200000, 'unit_code' => 'BULK-NOBR-01'],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'BRANCH_REQUIRED');

        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->postJson('/api/v1/cashier/shift/open', [
                'opening_cash_float' => 100000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['branch_id']);

        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->postJson('/api/v1/cashier/shift/close', [
                'actual_cash_counted' => 100000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['branch_id']);

        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->postJson('/api/v1/cashier/expenses', [
                'title' => 'No Branch Expense',
                'amount' => 25000,
                'category' => 'supplies',
                'payment_source' => 'petty_cash',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['branch_id']);
    }

    public function test_booking_exchange_transfer_and_pin_reject_cross_branch_foreign_keys_with_422(): void
    {
        // Disable GoPay strictly on Cabang Pusat while leaving it enabled on Branch B
        $this->branchPusat->update([
            'payment_methods_config_override' => [
                'ewallet_enabled' => true,
                'ewallet_providers' => ['gopay' => false, 'dana' => true, 'ovo' => true, 'shopeepay' => true, 'linkaja' => true],
                'cash_enabled' => true,
                'bank_transfer_enabled' => true,
            ],
        ]);

        // 1. Booking at Cabang Pusat using Branch B's unit -> 422
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson('/api/v1/bookings', [
                'branch_id' => $this->branchPusat->id,
                'customer_name' => 'Cross Unit Customer',
                'customer_phone' => '081234567001',
                'asset_ids' => [$this->unitB1->id],
                'duration_hours' => 24,
                'payment_method_id' => $this->cashMethod->id,
                'cash_received' => 200000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['asset_ids']);

        // 2. Booking at Cabang Pusat using GoPay (disabled for Pusat, enabled for Branch B) -> 422
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson('/api/v1/bookings', [
                'branch_id' => $this->branchPusat->id,
                'customer_name' => 'Disabled Method Customer',
                'customer_phone' => '081234567002',
                'asset_ids' => [$this->unitPusat1->id],
                'duration_hours' => 24,
                'payment_method_id' => $this->gopayMethod->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_method_id']);

        // 3. Exchange on Cabang Pusat booking using Branch B replacement unit -> 422
        $bookingPusat = $this->createActiveBooking($this->branchPusat, $this->unitPusat1, $this->staffPusat, 'BK-PST-EXC-1');
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson("/api/v1/bookings/{$bookingPusat->id}/exchange", [
                'old_asset_id' => $this->unitPusat1->id,
                'new_unit_id' => $this->unitB2->id,
                'reported_issue_category' => 'function_performance',
                'customer_complaint' => 'Shutter macet',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_asset_id']);

        // 4. Transfer specifying mismatched from_branch_id (Branch B) for an asset at Cabang Pusat -> 422
        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->postJson('/api/v1/transfers', [
                'asset_id' => $this->unitPusat2->id,
                'from_branch_id' => $this->branchB->id,
                'to_branch_id' => $this->branchPusat->id,
                'recipient_id' => $this->staffPusat->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['from_branch_id']);

        // 5. Setting Branch B Manager PIN on a member assigned strictly to Cabang Pusat -> 422
        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->putJson("/api/v1/businesses/{$this->bizA->id}/members/{$this->memberStaffPusat->id}/pin", [
                'pin' => '654321',
                'branch_id' => $this->branchB->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['member_id']);

        $this->assertDatabaseMissing('branch_members', [
            'business_member_id' => $this->memberStaffPusat->id,
            'affiliate_id' => $this->branchB->id,
        ]);
    }

    public function test_branch_admin_cannot_change_business_wide_policy(): void
    {
        $headers = $this->headersFor($this->adminPusat, $this->bizA->id, $this->branchPusat->id);

        $this->withHeaders($headers)
            ->putJson("/api/v1/businesses/{$this->bizA->id}/rental-rules", [
                'addons_enabled' => false,
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        $this->withHeaders($headers)
            ->putJson("/api/v1/businesses/{$this->bizA->id}", [
                'allow_cashier_late_fee_waiver' => false,
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        $this->withHeaders($headers)
            ->putJson("/api/v1/businesses/{$this->bizA->id}/collateral-settings", [
                'enable_collateral' => true,
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');
    }

    public function test_owner_consolidated_mode_actions_update_and_verify_branch_b_without_touching_cabang_pusat(): void    {
        // 1. Owner in Consolidated mode (no X-Branch-Id) disables GoPay for Branch B via explicit branch_id
        $paySettingsRes = $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->putJson('/api/v1/payment-settings', [
                'branch_id' => $this->branchB->id,
                'ewallet_enabled' => true,
                'ewallet_providers' => [
                    'gopay' => false,
                ],
            ]);

        $paySettingsRes->assertOk()
            ->assertJsonPath('data.branch_id', $this->branchB->id)
            ->assertJsonPath('data.config.ewallet_providers.gopay', false);

        // Cabang Pusat GoPay MUST remain true & its override untouched
        $this->assertTrue($this->bizA->fresh()->isPaymentMethodEnabled($this->gopayMethod, $this->branchPusat->id));
        $this->assertFalse($this->bizA->fresh()->isPaymentMethodEnabled($this->gopayMethod, $this->branchB->id));
        $this->assertNull($this->branchPusat->fresh()->payment_methods_config_override);

        // 2. Owner in Consolidated mode sets Branch B Manager PIN for Branch B supervisor -> verifies on Branch B, rejected on Pusat
        $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->putJson("/api/v1/businesses/{$this->bizA->id}/members/{$this->memberSupervisorB->id}/pin", [
                'pin' => '004455',
                'current_pin' => '009988',
                'branch_id' => $this->branchB->id,
            ])
            ->assertOk();

        // Branch B staff uses Branch B supervisor's PIN on Branch B expense -> 201
        $this->withHeaders($this->headersFor($this->staffB, $this->bizA->id, $this->branchB->id))
            ->postJson('/api/v1/cashier/expenses', [
                'branch_id' => $this->branchB->id,
                'title' => 'Servis Lensa Cabang B',
                'amount' => 150000,
                'category' => 'maintenance',
                'payment_source' => 'cash_drawer',
                'manager_pin' => '004455',
            ])
            ->assertStatus(201);

        // Branch Pusat staff CANNOT use Branch B supervisor's PIN -> 422
        $this->withHeaders($this->headersFor($this->staffPusat, $this->bizA->id, $this->branchPusat->id))
            ->postJson('/api/v1/cashier/expenses', [
                'branch_id' => $this->branchPusat->id,
                'title' => 'Coba Pakai PIN Cabang B',
                'amount' => 150000,
                'category' => 'maintenance',
                'payment_source' => 'cash_drawer',
                'manager_pin' => '004455',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['manager_pin']);

        // 3. Owner in Consolidated mode (ownerA.affiliate_id == Cabang Pusat!) settles Branch B unpaid booking -> attaches to Branch B shift & branch_id
        $unpaidBookingB = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->branchB->id,
            'booking_code' => 'BK-CBB-SETTLE-1',
            'asset_model_id' => $this->modelA->id,
            'asset_unit_id' => $this->unitB1->id,
            'customer_id' => $this->customerA->id,
            'created_by' => $this->staffB->id,
            'start_at' => Carbon::now()->subHour(),
            'end_at' => Carbon::now()->addHours(23),
            'duration_hours' => 24,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'status' => 'rented',
            'subtotal_amount' => 200000,
            'primary_subtotal' => 200000,
            'total_bill' => 200000,
            'remaining_balance' => 200000,
            'payment_status' => 'unpaid',
        ]);
        BookingItem::create([
            'booking_id' => $unpaidBookingB->id,
            'asset_id' => $this->unitB1->id,
            'asset_model_id' => $this->modelA->id,
            'item_type' => 'primary',
            'unit_price' => 200000,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'status' => 'active',
        ]);
        $this->unitB1->update(['status' => 'rented']);

        $settleRes = $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->postJson('/api/v1/cashier/pay', [
                'booking_id' => $unpaidBookingB->id,
                'payment_method_id' => $this->cashMethod->id,
                'amount' => 200000,
                'cash_received' => 200000,
            ]);
        $settleRes->assertStatus(201);

        $this->assertDatabaseHas('payment_transactions', [
            'booking_id' => $unpaidBookingB->id,
            'branch_id' => $this->branchB->id,
            'shift_id' => $this->shiftB->id,
            'amount' => 200000.00,
        ]);

        // 4. Owner in Consolidated mode processes return of Branch B booking with damage_fee using Branch B Manager PIN -> penalty recorded on Branch B (NOT Pusat)
        $returnRes = $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->postJson("/api/v1/bookings/{$unpaidBookingB->id}/return", [
                'condition_grade' => 'B',
                'checklist_results' => ['screen_good' => true],
                'damage_fee' => 50000,
                'manager_pin' => '004455',
                'penalty_payment_method_id' => $this->cashMethod->id,
                'cash_received' => 50000,
            ]);
        $returnRes->assertOk();

        $this->assertDatabaseHas('payment_transactions', [
            'booking_id' => $unpaidBookingB->id,
            'type' => 'penalty',
            'branch_id' => $this->branchB->id,
            'shift_id' => $this->shiftB->id,
            'amount' => 50000.00,
        ]);

        // 5. Owner in Consolidated mode creates stock transfer from Branch B to Cabang Pusat cleanly
        $transferRes = $this->withHeaders($this->headersFor($this->ownerA, $this->bizA->id))
            ->postJson('/api/v1/transfers', [
                'asset_id' => $this->unitB2->id,
                'from_branch_id' => $this->branchB->id,
                'to_branch_id' => $this->branchPusat->id,
                'recipient_id' => $this->staffPusat->id,
            ]);
        $transferRes->assertStatus(201)
            ->assertJsonPath('data.from_affiliate_id', $this->branchB->id)
            ->assertJsonPath('data.to_affiliate_id', $this->branchPusat->id);
    }
}
