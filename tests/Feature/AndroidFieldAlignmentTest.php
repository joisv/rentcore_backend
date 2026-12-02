<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\Booking;
use App\Models\BranchMember;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CashDrawerShift;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\PricingTier;
use App\Models\User;
use App\Models\Voucher;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AndroidFieldAlignmentTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $staffBranchA;
    protected User $supervisorBranchA;
    protected User $supervisorBranchB;
    protected Business $business;
    protected BusinessMember $supervisorMemberA;
    protected BusinessMember $supervisorMemberB;
    protected Affiliate $branchA;
    protected Affiliate $branchB;
    protected AssetModel $model;
    protected Asset $unitA;
    protected Customer $customer;
    protected PaymentMethod $cashMethod;
    protected PaymentMethod $gopayMethod;
    protected CashDrawerShift $shiftA;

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

        $this->owner = User::create([
            'name' => 'Owner Alignment',
            'email' => 'owner.align@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->business = Business::create([
            'name' => 'SewaKasir Alignment Rental',
            'slug' => 'sewakasir-alignment',
            'owner_id' => $this->owner->id,
            'timezone' => 'Asia/Jakarta',
            'expense_pin_threshold' => 100000.00,
            'require_expense_pin' => true,
            'shift_enforcement_enabled' => true,
            'is_active' => true,
            'payment_methods_config' => [
                'cash_enabled' => true,
                'qris_statis_enabled' => false,
                'bank_transfer_enabled' => true,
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

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->branchA = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'ALN-A',
            'name' => 'Cabang Alignment A',
            'slug' => 'cabang-alignment-a',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->branchB = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'ALN-B',
            'name' => 'Cabang Alignment B',
            'slug' => 'cabang-alignment-b',
            'is_central' => false,
            'is_active' => true,
        ]);

        $this->staffBranchA = User::create([
            'name' => 'Kasir Cabang A',
            'email' => 'kasir.a@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'staff',
            'affiliate_id' => $this->branchA->id,
            'business_id' => $this->business->id,
            'is_active' => true,
        ]);
        $staffMemberA = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->staffBranchA->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $staffMemberA->id,
            'affiliate_id' => $this->branchA->id,
        ]);

        $this->supervisorBranchA = User::create([
            'name' => 'Supervisor Cabang A',
            'email' => 'supervisor.a@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'staff',
            'affiliate_id' => $this->branchA->id,
            'business_id' => $this->business->id,
            'is_active' => true,
        ]);
        $this->supervisorMemberA = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->supervisorBranchA->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $this->supervisorMemberA->id,
            'affiliate_id' => $this->branchA->id,
        ]);

        $this->supervisorBranchB = User::create([
            'name' => 'Supervisor Cabang B',
            'email' => 'supervisor.b@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'staff',
            'affiliate_id' => $this->branchB->id,
            'business_id' => $this->business->id,
            'is_active' => true,
        ]);
        $this->supervisorMemberB = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->supervisorBranchB->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $this->supervisorMemberB->id,
            'affiliate_id' => $this->branchB->id,
        ]);

        $this->shiftA = CashDrawerShift::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'opened_by' => $this->owner->id,
            'shift_number' => 'SHF-ALN-0001',
            'status' => 'open',
            'opened_at' => Carbon::now()->subHour(),
            'opening_cash_float' => 200000.00,
        ]);

        $category = AssetCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Smartphones',
            'slug' => 'smartphones-align',
            'is_addon' => false,
            'is_active' => true,
        ]);

        $this->model = AssetModel::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'brand' => 'Apple',
            'name' => 'iPhone 14 Alignment',
            'slug' => 'iphone-14-alignment',
            'is_addon' => false,
            'is_active' => true,
        ]);

        PricingTier::create([
            'model_id' => $this->model->id,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'price' => 150000.00,
            'is_active' => true,
        ]);

        $this->unitA = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->model->id,
            'asset_code' => 'ALN-IP14-01',
            'serial_number' => 'SN-ALN-01',
            'status' => 'ready',
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Pelanggan Alignment',
            'phone' => '081234500001',
        ]);
    }

    protected function headersFor(User $user, ?int $branchId = null): array
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test-token')->plainTextToken;
        $headers = [
            'Authorization' => "Bearer {$token}",
            'X-Business-Id' => (string) $this->business->id,
        ];
        if ($branchId !== null) {
            $headers['X-Branch-Id'] = (string) $branchId;
        }
        return $headers;
    }

    /**
     * Fix #4: Persist ewallet_providers.gopay strictly per branch via X-Branch-Id or branch_id.
     */
    public function test_gopay_toggle_persists_per_branch_using_header_and_isolates_other_branches(): void
    {
        // Disable GoPay for Branch A using only X-Branch-Id header (no branch_id in body)
        $updateRes = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->putJson('/api/v1/payment-settings', [
                'ewallet_enabled' => true,
                'ewallet_providers' => [
                    'gopay' => false,
                    'dana' => true,
                ],
            ]);

        $updateRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.branch_id', $this->branchA->id)
            ->assertJsonPath('data.config.ewallet_providers.gopay', false)
            ->assertJsonPath('data.config.ewallet_providers.dana', true);

        // Read back Branch A -> GoPay remains false
        $readBranchA = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->getJson('/api/v1/payment-settings');
        $readBranchA->assertOk()
            ->assertJsonPath('data.branch_id', $this->branchA->id)
            ->assertJsonPath('data.config.ewallet_providers.gopay', false);

        // Read Branch B -> unaffected, GoPay remains true
        $readBranchB = $this->withHeaders($this->headersFor($this->owner, $this->branchB->id))
            ->getJson('/api/v1/payment-settings');
        $readBranchB->assertOk()
            ->assertJsonPath('data.branch_id', $this->branchB->id)
            ->assertJsonPath('data.config.ewallet_providers.gopay', true);

        // Payment methods endpoint for Branch A excludes GOPAY while Branch B includes GOPAY
        $methodsA = collect(
            $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
                ->getJson('/api/v1/cashier/payment-methods')
                ->assertOk()
                ->json('data')
        );
        $methodsB = collect(
            $this->withHeaders($this->headersFor($this->owner, $this->branchB->id))
                ->getJson('/api/v1/cashier/payment-methods')
                ->assertOk()
                ->json('data')
        );

        $this->assertNull($methodsA->firstWhere('code', 'GOPAY'));
        $this->assertNotNull($methodsB->firstWhere('code', 'GOPAY'));
    }

    /**
     * Fix #6: Allow nullable payment_method_id on zero-payable (100%-off voucher) bookings.
     */
    public function test_zero_payable_100_percent_voucher_booking_succeeds_without_payment_method_id(): void
    {
        Voucher::create([
            'business_id' => $this->business->id,
            'code' => 'FREE100',
            'name' => 'Promo Gratis 100%',
            'discount_type' => 'percentage',
            'discount_value' => 100,
            'discount_percentage' => 100,
            'start_at' => Carbon::now()->subDay(),
            'end_at' => Carbon::now()->addWeek(),
            'is_active' => true,
            'created_by' => $this->owner->id,
        ]);

        $res = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->postJson('/api/v1/bookings', [
                'branch_id' => $this->branchA->id,
                'shift_id' => $this->shiftA->id,
                'booking_mode' => 'direct',
                'is_scheduled' => false,
                'customer_name' => 'Pelanggan Gratis',
                'customer_phone' => '081900001111',
                'asset_ids' => [$this->unitA->id],
                'duration_unit' => 'hour',
                'duration_value' => 24,
                'voucher_code' => 'FREE100',
                'paid_amount' => 0,
                'payment_method_id' => null,
            ]);

        $res->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment_status', 'paid');

        $this->assertEquals(0.0, (float) $res->json('data.total_bill'));
        $this->assertEquals(150000.0, (float) $res->json('data.discount_amount'));
    }

    /**
     * Fix #7: Availability overlap handles timezone offsets, excludes cancelled/completed/returned,
     * and enforces strict half-open intervals [start, end).
     */
    public function test_availability_check_respects_timezone_excludes_inactive_statuses_and_half_open_boundaries(): void
    {
        // Booking 1: cancelled overlapping the exact requested window -> MUST be ignored
        Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-CAN-001',
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => $this->unitA->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->owner->id,
            'start_at' => Carbon::parse('2026-12-10T22:00:00+07:00')->utc(),
            'end_at' => Carbon::parse('2026-12-11T22:00:00+07:00')->utc(),
            'duration_hours' => 24,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'status' => 'cancelled',
            'subtotal_amount' => 150000,
            'total_bill' => 150000,
            'remaining_balance' => 150000,
            'payment_status' => 'unpaid',
        ]);

        // Booking 2: completed overlapping the exact requested window -> MUST be ignored
        Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-CMP-001',
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => $this->unitA->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->owner->id,
            'start_at' => Carbon::parse('2026-12-10T22:00:00+07:00')->utc(),
            'end_at' => Carbon::parse('2026-12-11T22:00:00+07:00')->utc(),
            'duration_hours' => 24,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'status' => 'completed',
            'subtotal_amount' => 150000,
            'total_bill' => 150000,
            'remaining_balance' => 0,
            'payment_status' => 'paid',
        ]);

        // Booking 3: active scheduled booking 2026-12-10 10:00+07:00 -> 2026-12-10 22:00+07:00
        Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-ACT-001',
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => $this->unitA->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->owner->id,
            'start_at' => Carbon::parse('2026-12-10T10:00:00+07:00')->utc(),
            'end_at' => Carbon::parse('2026-12-10T22:00:00+07:00')->utc(),
            'duration_hours' => 12,
            'duration_unit' => 'hour',
            'duration_value' => 12,
            'status' => 'booked',
            'subtotal_amount' => 100000,
            'total_bill' => 100000,
            'remaining_balance' => 100000,
            'payment_status' => 'unpaid',
        ]);

        // Touching boundary: starts right at 2026-12-10T22:00:00+07:00 (existing_end == requested_start) -> MUST be available!
        $boundaryRes = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->getJson('/api/v1/assets/' . $this->unitA->id . '/availability?' . http_build_query([
                'branch_id' => $this->branchA->id,
                'start_at' => '2026-12-10T22:00:00+07:00',
                'end_at' => '2026-12-11T22:00:00+07:00',
            ]));

        $boundaryRes->assertOk()
            ->assertJsonPath('all_available', true)
            ->assertJsonPath('data.is_available', true);

        // Overlapping by 1 minute (starts at 21:59+07:00) -> MUST be unavailable!
        $overlapRes = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->getJson('/api/v1/assets/' . $this->unitA->id . '/availability?' . http_build_query([
                'branch_id' => $this->branchA->id,
                'start_at' => '2026-12-10T21:59:00+07:00',
                'end_at' => '2026-12-11T21:59:00+07:00',
            ]));

        $overlapRes->assertOk()
            ->assertJsonPath('all_available', false)
            ->assertJsonPath('data.is_available', false);
    }

    /**
     * Fix #11: Manager PIN with leading zeros set on branch staff member verifies on POST /cashier/expenses
     * strictly for that branch_id (rejecting other branch staff PINs).
     */
    public function test_branch_staff_manager_pin_with_leading_zeros_verifies_for_assigned_branch_only(): void
    {
        // Owner assigns leading-zero PIN "007123" to Branch A supervisor (role: staff)
        $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->putJson("/api/v1/businesses/{$this->business->id}/members/{$this->supervisorMemberA->id}/pin", [
                'pin' => '007123',
                'branch_id' => $this->branchA->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        // Owner assigns leading-zero PIN "009876" to Branch B supervisor (role: staff)
        $this->withHeaders($this->headersFor($this->owner, $this->branchB->id))
            ->putJson("/api/v1/businesses/{$this->business->id}/members/{$this->supervisorMemberB->id}/pin", [
                'pin' => '009876',
                'branch_id' => $this->branchB->id,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        // Branch B supervisor's PIN MUST fail for Branch A expense
        $this->withHeaders($this->headersFor($this->staffBranchA, $this->branchA->id))
            ->postJson('/api/v1/cashier/expenses', [
                'branch_id' => $this->branchA->id,
                'title' => 'Beli Kabel Charger',
                'amount' => 150000,
                'category' => 'supplies',
                'payment_source' => 'cash_drawer',
                'manager_pin' => '009876',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['manager_pin']);

        // Branch A supervisor's leading-zero PIN "007123" MUST succeed for Branch A expense
        $expenseRes = $this->withHeaders($this->headersFor($this->staffBranchA, $this->branchA->id))
            ->postJson('/api/v1/cashier/expenses', [
                'branch_id' => $this->branchA->id,
                'title' => 'Beli Kabel Charger',
                'amount' => 150000,
                'category' => 'supplies',
                'payment_source' => 'cash_drawer',
                'manager_pin' => '007123',
            ]);

        $expenseRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'disbursed');
    }

    /**
     * Fix #12: Cancelling a paid booking with refund_amount & refund_method=cash records a cash drawer
     * outflow transaction on the active shift so Tutup Shift deducts the refunded cash accurately.
     */
    public function test_booking_cancel_with_cash_refund_amount_deducts_expected_cash_on_close_shift(): void
    {
        // Create a scheduled booking with Rp 100.000 cash DP during active shift (opening float = 200.000)
        $createRes = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->postJson('/api/v1/bookings', [
                'branch_id' => $this->branchA->id,
                'shift_id' => $this->shiftA->id,
                'is_scheduled' => true,
                'booking_mode' => 'scheduled',
                'customer_name' => 'Pelanggan Batal Refund',
                'customer_phone' => '081922223333',
                'asset_ids' => [$this->unitA->id],
                'asset_model_id' => $this->model->id,
                'start_at' => Carbon::now()->addDay()->toIso8601String(),
                'duration_unit' => 'hour',
                'duration_value' => 24,
                'payment_method_id' => $this->cashMethod->id,
                'paid_amount' => 100000,
                'dp_amount' => 100000,
                'cash_received' => 100000,
            ])
            ->assertStatus(201);

        $bookingId = (int) $createRes->json('data.id');

        // Over-refunding (> 100.000 paid) must be rejected with 422
        $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->postJson("/api/v1/bookings/{$bookingId}/cancel", [
                'reason' => 'Coba refund lebih',
                'refund_amount' => 120000,
                'refund_method' => 'cash',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['refund_amount']);

        // Partial cash refund of Rp 75.000 on cancel
        $cancelRes = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->postJson("/api/v1/bookings/{$bookingId}/cancel", [
                'reason' => 'Pelanggan batal dengan potongan admin',
                'refund_amount' => 75000,
                'refund_method' => 'cash',
            ]);

        $cancelRes->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('payment_transactions', [
            'booking_id' => $bookingId,
            'shift_id' => $this->shiftA->id,
            'payment_method_id' => $this->cashMethod->id,
            'type' => 'refund',
            'direction' => 'outflow',
            'status' => 'completed',
            'amount' => 75000.00,
        ]);

        // Close shift: expected cash = 200.000 (float) + 100.000 (DP) - 75.000 (refund) = 225.000
        $closeRes = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->postJson('/api/v1/cashier/shift/close', [
                'shift_id' => $this->shiftA->id,
                'actual_cash_counted' => 225000,
            ]);

        $closeRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.cash_inflow', 100000)
            ->assertJsonPath('data.cash_outflow', 75000)
            ->assertJsonPath('data.expected_cash_total', 225000)
            ->assertJsonPath('data.cash_difference', 0);
    }
}
