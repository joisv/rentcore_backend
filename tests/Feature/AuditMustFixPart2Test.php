<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\BranchMember;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CashDrawerShift;
use App\Models\Customer;
use App\Models\InventoryTransfer;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\PricingTier;
use App\Models\RentalExtension;
use App\Models\StaffResignationRequest;
use App\Models\TenantNotification;
use App\Models\User;
use App\Models\Voucher;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditMustFixPart2Test extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $staffA;
    protected User $staffB;
    protected Business $business;
    protected Affiliate $branchA;
    protected Affiliate $branchB;
    protected BusinessMember $ownerMember;
    protected BusinessMember $staffAMember;
    protected BusinessMember $staffBMember;
    protected PaymentMethod $cashMethod;
    protected AssetCategory $category;
    protected AssetModel $model;
    protected Asset $asset1;
    protected Asset $asset2;
    protected Customer $customer;
    protected CashDrawerShift $shiftA;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        Storage::fake('local');

        $this->cashMethod = PaymentMethod::create([
            'code' => 'CASH',
            'name' => 'Tunai',
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'name' => 'Owner Audit 2',
            'email' => 'owner.audit2@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->business = Business::create([
            'name' => 'Rental Audit Part 2',
            'slug' => 'rental-audit-part-2',
            'owner_id' => $this->owner->id,
            'timezone' => 'Asia/Jakarta',
            'shift_enforcement_enabled' => true,
            'booking_grace_period_minutes' => 60,
            'auto_expire_unpaid_booking' => true,
            'auto_expire_paid_booking' => false,
            'return_grace_period_minutes' => 15,
            'default_hourly_late_fee' => 25000,
            'is_active' => true,
        ]);

        $this->branchA = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'A01',
            'name' => 'Cabang Pusat',
            'slug' => 'cabang-pusat-a2',
            'is_central' => true,
            'is_active' => true,
            'booking_auto_noshow' => true,
            'booking_grace_period_minutes' => 60,
        ]);

        $this->branchB = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'B02',
            'name' => 'Cabang Kedua',
            'slug' => 'cabang-kedua-a2',
            'is_central' => false,
            'is_active' => true,
            'booking_auto_noshow' => true,
            'booking_grace_period_minutes' => 60,
        ]);

        $this->ownerMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'manager_override_pin' => Hash::make('111111'),
            'is_active' => true,
        ]);

        $this->staffA = User::create([
            'name' => 'Staff A',
            'email' => 'staff.a.audit2@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'staff',
            'affiliate_id' => $this->branchA->id,
            'is_active' => true,
        ]);
        $this->staffAMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->staffA->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $this->staffAMember->id,
            'affiliate_id' => $this->branchA->id,
        ]);

        $this->staffB = User::create([
            'name' => 'Staff B',
            'email' => 'staff.b.audit2@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'staff',
            'affiliate_id' => $this->branchB->id,
            'is_active' => true,
        ]);
        $this->staffBMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->staffB->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $this->staffBMember->id,
            'affiliate_id' => $this->branchB->id,
        ]);

        $this->shiftA = CashDrawerShift::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_number' => 'SHF-A2-01',
            'opened_by' => $this->staffA->id,
            'opened_at' => Carbon::now()->subHour(),
            'opening_cash_float' => 500000,
            'status' => 'open',
        ]);

        $this->category = AssetCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Kamera',
            'slug' => 'kamera-audit2',
            'is_active' => true,
        ]);

        $this->model = AssetModel::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'brand' => 'Sony',
            'name' => 'Sony A7 IV',
            'slug' => 'sony-a7-iv-audit2',
            'is_active' => true,
        ]);

        PricingTier::create([
            'model_id' => $this->model->id,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'price' => 100000,
            'extension_hourly_rate' => 10000,
            'is_active' => true,
        ]);
        PricingTier::create([
            'model_id' => $this->model->id,
            'duration_unit' => 'hour',
            'duration_value' => 48,
            'duration_hours' => 48,
            'price' => 180000,
            'extension_hourly_rate' => 10000,
            'is_active' => true,
        ]);

        $this->asset1 = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->model->id,
            'asset_code' => 'A7IV-01',
            'status' => 'ready',
        ]);

        $this->asset2 = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->model->id,
            'asset_code' => 'A7IV-02',
            'status' => 'ready',
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Budi Audit',
            'phone' => '081200001234',
        ]);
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

    public function test_combined_5_minute_crons_preserve_paid_booking_and_never_overwrite_rented(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06 10:10:00', 'UTC'));

        $paidBooking = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => $this->asset1->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'booking_code' => 'RC-CRON-PAID',
            'start_at' => Carbon::parse('2026-12-06 09:00:00', 'UTC'),
            'end_at' => Carbon::parse('2026-12-07 09:00:00', 'UTC'),
            'grace_expires_at' => Carbon::parse('2026-12-06 10:00:00', 'UTC'),
            'duration_hours' => 24,
            'status' => 'booked',
            'subtotal_amount' => 100000,
            'total_bill' => 100000,
            'remaining_balance' => 50000,
            'payment_status' => 'partial',
        ]);
        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $this->shiftA->id,
            'transaction_code' => 'TX-CRON-DP',
            'receipt_number' => 'REC-CRON-DP',
            'booking_id' => $paidBooking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'dp',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 50000,
            'cash_received' => 50000,
            'cash_change' => 0,
            'transacted_at' => Carbon::now(),
        ]);

        // Running both scheduled commands in order must NOT forfeit the paid booking
        $this->artisan('bookings:process-no-show')->assertExitCode(0);
        $this->artisan('bookings:process-late-pickups')->assertExitCode(0);

        $paidBooking->refresh();
        $this->assertSame('late_pickup', $paidBooking->status);
        $this->assertTrue((bool) $paidBooking->is_late_pickup);
        $this->assertNull($paidBooking->no_show_at);
        $this->assertEquals(0.0, (float) ($paidBooking->forfeited_dp_amount ?? 0));

        Carbon::setTestNow();
    }

    public function test_return_applies_deposit_offset_without_double_charging_and_records_deposit_refund_after_prior_refund(): void
    {
        $booking = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => $this->asset1->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'booking_code' => 'RC-RET-DEP-01',
            'start_at' => Carbon::now()->subHours(26),
            'end_at' => Carbon::now()->subHours(2), // 2h late = 50k penalty
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'primary_subtotal' => 100000,
            'subtotal_amount' => 100000,
            'deposit_fee' => 200000,
            'total_bill' => 300000,
            'remaining_balance' => 0,
            'status' => 'rented',
            'payment_status' => 'paid',
        ]);
        BookingItem::create([
            'booking_id' => $booking->id,
            'asset_id' => $this->asset1->id,
            'asset_model_id' => $this->model->id,
            'item_type' => 'primary',
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'unit_price' => 100000,
            'status' => 'active',
        ]);
        // Customer paid 100k settlement + 200k deposit (and previously got a 20k duration refund from a 120k original rental)
        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $this->shiftA->id,
            'transaction_code' => 'TX-SET-RET',
            'receipt_number' => 'REC-SET-RET',
            'booking_id' => $booking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'settlement',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 120000,
            'cash_received' => 120000,
            'cash_change' => 0,
            'transacted_at' => Carbon::now()->subHours(26),
        ]);
        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $this->shiftA->id,
            'transaction_code' => 'TX-DEP-RET',
            'receipt_number' => 'REC-DEP-RET',
            'booking_id' => $booking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'deposit',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 200000,
            'cash_received' => 200000,
            'cash_change' => 0,
            'transacted_at' => Carbon::now()->subHours(26),
        ]);
        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $this->shiftA->id,
            'transaction_code' => 'TX-REF-PRIOR',
            'receipt_number' => 'REC-REF-PRIOR',
            'booking_id' => $booking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'refund',
            'status' => 'completed',
            'direction' => 'outflow',
            'amount' => 20000,
            'cash_received' => 0,
            'cash_change' => 0,
            'transacted_at' => Carbon::now()->subHours(10),
        ]);

        $resp = $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->postJson("/api/v1/bookings/{$booking->id}/return", [
                'condition_grade' => 'A',
                'checklist_results' => ['screen_ok' => true],
                'penalty_payment_method_id' => $this->cashMethod->id,
            ])
            ->assertOk();

        // 200k deposit absorbs 50k penalty -> 150k deposit_refunded, ZERO extra penalty inflow charged
        $this->assertEquals(50000.0, (float) $resp->json('data.total_penalty'));
        $this->assertEquals(150000.0, (float) $resp->json('data.deposit_refunded'));
        $this->assertSame('paid', $booking->fresh()->payment_status);

        $this->assertSame(0, PaymentTransaction::where('booking_id', $booking->id)->where('type', 'penalty')->count());
        $this->assertDatabaseHas('payment_transactions', [
            'booking_id' => $booking->id,
            'type' => 'deposit_refund',
            'direction' => 'outflow',
            'amount' => 150000.00,
        ]);
    }

    public function test_extension_idempotency_floating_collision_and_null_shift_safety(): void
    {
        // Only 1 physical unit of this model in branchA for floating collision test
        $this->asset2->delete();

        $booking = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => $this->asset1->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'booking_code' => 'RC-EXT-FLT-01',
            'start_at' => Carbon::now()->subHours(2),
            'end_at' => Carbon::now()->addHours(22),
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'primary_subtotal' => 100000,
            'subtotal_amount' => 100000,
            'total_bill' => 100000,
            'remaining_balance' => 0,
            'status' => 'rented',
            'payment_status' => 'paid',
        ]);
        BookingItem::create([
            'booking_id' => $booking->id,
            'asset_id' => $this->asset1->id,
            'asset_model_id' => $this->model->id,
            'item_type' => 'primary',
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'unit_price' => 100000,
            'status' => 'active',
        ]);

        // Create a floating reservation immediately following $booking's end_at
        $floating = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => null,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'booking_code' => 'RC-FLOATING-NEXT',
            'start_at' => Carbon::parse($booking->end_at)->addMinutes(30),
            'end_at' => Carbon::parse($booking->end_at)->addHours(12),
            'grace_expires_at' => Carbon::parse($booking->end_at)->addMinutes(90),
            'duration_hours' => 12,
            'status' => 'booked',
            'total_bill' => 100000,
            'payment_status' => 'unpaid',
        ]);

        // #10a: Extending into the floating booking window must fail with 422
        $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->postJson("/api/v1/bookings/{$booking->id}/extend", [
                'additional_hours' => 4,
            ])
            ->assertStatus(422);

        $floating->update(['status' => 'cancelled']);

        // #10b: Zero-payment 100% voucher extension is idempotent via IdempotencyService
        Voucher::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'created_by' => $this->owner->id,
            'code' => 'FREE100',
            'name' => 'Free 100%',
            'type' => 'percentage',
            'discount_percentage' => 100,
            'min_transaction_amount' => 0,
            'start_at' => Carbon::now()->subDay(),
            'end_at' => Carbon::now()->addDays(7),
            'is_active' => true,
        ]);

        $idemKey = (string) Str::uuid();
        $firstExt = $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id) + ['X-Idempotency-Key' => $idemKey])
            ->postJson("/api/v1/bookings/{$booking->id}/extend", [
                'additional_hours' => 2,
                'voucher_code' => 'FREE100',
            ])
            ->assertOk();

        $endAfterFirst = $booking->fresh()->end_at->toIso8601String();

        $replayExt = $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id) + ['X-Idempotency-Key' => $idemKey])
            ->postJson("/api/v1/bookings/{$booking->id}/extend", [
                'additional_hours' => 2,
                'voucher_code' => 'FREE100',
            ])
            ->assertOk()
            ->assertHeader('X-Idempotent-Replay', 'true');

        $this->assertSame($endAfterFirst, $booking->fresh()->end_at->toIso8601String());
        $this->assertSame(1, RentalExtension::where('booking_id', $booking->id)->count());

        // #10c: With shift_enforcement_enabled = false and NO open shift, paid extend succeeds (no 500 null $activeShift->id)
        $this->shiftA->update(['status' => 'closed', 'closed_at' => Carbon::now()]);
        $this->business->update(['shift_enforcement_enabled' => false]);
        $this->flushHeaders();

        $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->postJson("/api/v1/bookings/{$booking->id}/extend", [
                'additional_hours' => 2,
                'payment_method_id' => $this->cashMethod->id,
                'cash_received' => 20000,
            ])
            ->assertOk();
    }

    public function test_process_payment_rejects_cancelled_zero_amount_and_accounts_for_refunds(): void
    {
        $cancelledBooking = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'booking_code' => 'RC-PAY-CAN',
            'start_at' => Carbon::now(),
            'end_at' => Carbon::now()->addDay(),
            'duration_hours' => 24,
            'total_bill' => 100000,
            'remaining_balance' => 100000,
            'status' => 'cancelled',
            'payment_status' => 'unpaid',
        ]);

        $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->postJson('/api/v1/cashier/pay', [
                'booking_id' => $cancelledBooking->id,
                'payment_method_id' => $this->cashMethod->id,
                'amount' => 100000,
                'cash_received' => 100000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['booking']);

        // Active booking: paid 100k then refunded 40k -> remaining is 40k, NOT 0
        $activeBooking = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'booking_code' => 'RC-PAY-REF',
            'start_at' => Carbon::now(),
            'end_at' => Carbon::now()->addDay(),
            'duration_hours' => 24,
            'total_bill' => 100000,
            'remaining_balance' => 40000,
            'status' => 'rented',
            'payment_status' => 'partial',
        ]);
        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $this->shiftA->id,
            'transaction_code' => 'TX-IN-100',
            'receipt_number' => 'REC-IN-100',
            'booking_id' => $activeBooking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'settlement',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 100000,
            'cash_received' => 100000,
            'cash_change' => 0,
            'transacted_at' => Carbon::now(),
        ]);
        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $this->shiftA->id,
            'transaction_code' => 'TX-OUT-40',
            'receipt_number' => 'REC-OUT-40',
            'booking_id' => $activeBooking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'refund',
            'status' => 'completed',
            'direction' => 'outflow',
            'amount' => 40000,
            'cash_received' => 0,
            'cash_change' => 0,
            'transacted_at' => Carbon::now(),
        ]);

        // Zero amount rejected with 422
        $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->postJson('/api/v1/cashier/pay', [
                'booking_id' => $activeBooking->id,
                'payment_method_id' => $this->cashMethod->id,
                'amount' => 0,
                'cash_received' => 0,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        // Paying remaining 40k collects 40k and marks paid
        $payResp = $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->postJson('/api/v1/cashier/pay', [
                'booking_id' => $activeBooking->id,
                'payment_method_id' => $this->cashMethod->id,
                'amount' => 40000,
                'cash_received' => 50000,
            ])
            ->assertStatus(201);

        $this->assertEquals(40000.0, (float) $payResp->json('data.amount_due'));
        $this->assertEquals(10000.0, (float) $payResp->json('data.cash_change'));
        $this->assertSame('paid', $activeBooking->fresh()->payment_status);
    }

    public function test_branch_qris_removal_preserves_shared_business_qris_and_login_and_business_store_return_branches(): void
    {
        $validQrisBytes = file_get_contents(base_path('tests/Fixtures/sample_qris.png'));
        $bizQrisPath = 'qris/biz_shared_qris.png';
        $branchBQrisPath = 'qris/branch_b_qris.png';
        Storage::disk('local')->put($bizQrisPath, $validQrisBytes);
        Storage::disk('local')->put($branchBQrisPath, $validQrisBytes);

        $this->business->update([
            'payment_methods_config' => [
                'cash_enabled' => true,
                'qris_statis_enabled' => true,
                'qris_image_path' => $bizQrisPath,
            ],
        ]);
        $this->branchB->update([
            'payment_methods_config_override' => [
                'cash_enabled' => true,
                'qris_statis_enabled' => true,
                'qris_image_path' => $branchBQrisPath,
            ],
        ]);

        // #12a: Branch A (which has no override yet, inheriting biz shared QRIS) removing QRIS must NOT delete biz_shared_qris.png
        $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->putJson('/api/v1/payment-settings', [
                'branch_id' => $this->branchA->id,
                'remove_qris_image' => true,
            ])
            ->assertOk();

        Storage::disk('local')->assertExists($bizQrisPath);

        // #12b: Non-tenant POST /auth/login returns branch B's QRIS URL (not hidden by TenantScope)
        auth()->forgetGuards();
        $loginResp = $this->postJson('/api/v1/auth/login', [
            'email' => $this->owner->email,
            'password' => 'password123',
        ])->assertOk();

        $branches = collect($loginResp->json('data.businesses.0.branches'));
        $branchBData = $branches->firstWhere('id', $this->branchB->id);
        $this->assertNotNull($branchBData);
        $this->assertStringContainsString("branch_id={$this->branchB->id}", (string) $branchBData['qris_image_url']);

        // #12c: Non-tenant POST /businesses returns the newly created central branch immediately (not [])
        $newOwner = User::create([
            'name' => 'Brand New Owner',
            'email' => 'new.owner.a2@sewakasir.test',
            'password' => Hash::make('password123'),
            'role' => 'owner',
            'is_active' => true,
        ]);
        auth()->forgetGuards();
        $newToken = $newOwner->createToken('onboard')->plainTextToken;
        $createBizResp = $this->withHeader('Authorization', "Bearer {$newToken}")
            ->postJson('/api/v1/businesses', [
                'name' => 'Toko Baru A2',
            ])
            ->assertStatus(201);

        $this->assertCount(1, $createBizResp->json('data.branches'));
        $this->assertSame('Toko Baru A2 Pusat', $createBizResp->json('data.branches.0.name'));
    }

    public function test_overdue_hours_dashboard_local_time_and_evening_shift_schedule_timezone(): void
    {
        // 2026-12-06 16:05 UTC == 2026-12-06 23:05 WIB
        Carbon::setTestNow(Carbon::parse('2026-12-06 16:05:00', 'UTC'));

        // #13a: Overdue by 5 hours reports overdue_hours = 5 (never 1)
        $overdueBooking = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => $this->asset1->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'booking_code' => 'RC-OVR-5H',
            'start_at' => Carbon::now()->subHours(29),
            'end_at' => Carbon::now()->subHours(5), // 11:05 UTC = 18:05 WIB
            'duration_hours' => 24,
            'status' => 'rented',
            'total_bill' => 100000,
            'payment_status' => 'paid',
        ]);
        BookingItem::create([
            'booking_id' => $overdueBooking->id,
            'asset_id' => $this->asset1->id,
            'asset_model_id' => $this->model->id,
            'item_type' => 'primary',
            'unit_price' => 100000,
            'status' => 'active',
        ]);

        $this->artisan('rentcore:check-overdue-rentals --grace-minutes=60')->assertExitCode(0);

        $notif = TenantNotification::where('type', 'rental.overdue')->first();
        $this->assertNotNull($notif);
        $this->assertSame(5, (int) $notif->action_payload['overdue_hours']);
        $this->assertStringContainsString('(5 Jam)', $notif->title);

        // #13b: Dashboard formats end_at & expected_return_at in WIB (UTC+7)
        $imminentBooking = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => $this->asset2->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'booking_code' => 'RC-IMM-01',
            'start_at' => Carbon::now()->subHours(22),
            'end_at' => Carbon::parse('2026-12-06 18:00:00', 'UTC'), // 01:00 WIB next day
            'duration_hours' => 24,
            'status' => 'rented',
            'total_bill' => 100000,
            'payment_status' => 'paid',
        ]);
        BookingItem::create([
            'booking_id' => $imminentBooking->id,
            'asset_id' => $this->asset2->id,
            'asset_model_id' => $this->model->id,
            'item_type' => 'primary',
            'unit_price' => 100000,
            'status' => 'active',
        ]);

        $kpiResp = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->getJson("/api/v1/dashboard/kpi?branch_id={$this->branchA->id}")
            ->assertOk();

        $this->assertSame('06 Dec 2026, 18:05', $kpiResp->json('data.overdue_alerts.0.end_at'));
        $this->assertSame('01:00 WIB', $kpiResp->json('data.imminent_returns.0.expected_return_at'));

        // #13c: Shift schedule evening boundary (16:00-23:00 WIB, closed at 22:00 WIB = 15:00 UTC)
        $this->business->update([
            'shift_opening_time' => '16:00',
            'shift_closing_time' => '23:00',
        ]);
        $this->shiftA->update([
            'status' => 'closed',
            'opened_at' => Carbon::parse('2026-12-06 09:05:00', 'UTC'), // 16:05 WIB
            'closed_at' => Carbon::parse('2026-12-06 15:00:00', 'UTC'), // 22:00 WIB
        ]);

        $schedResp = $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->getJson("/api/v1/cashier/shift/schedule?branch_id={$this->branchA->id}")
            ->assertOk();

        $this->assertSame('closed', $schedResp->json('data.operational_state'));

        Carbon::setTestNow();
    }

    public function test_exchange_syncs_booking_asset_unit_id_and_resignation_blocks_in_transit_recipient(): void
    {
        // #14a: Exchange Unit 1 -> Unit 2 updates bookings.asset_unit_id and frees repaired Unit 1 in availability
        $this->asset1->update(['status' => 'rented']);
        $booking = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => $this->asset1->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'booking_code' => 'RC-EXC-SYNC',
            'start_at' => Carbon::now()->subHour(),
            'end_at' => Carbon::now()->addHours(23),
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'primary_subtotal' => 100000,
            'subtotal_amount' => 100000,
            'total_bill' => 100000,
            'remaining_balance' => 0,
            'status' => 'rented',
            'payment_status' => 'paid',
        ]);
        BookingItem::create([
            'booking_id' => $booking->id,
            'asset_id' => $this->asset1->id,
            'asset_model_id' => $this->model->id,
            'item_type' => 'primary',
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'unit_price' => 100000,
            'status' => 'active',
        ]);

        $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->postJson("/api/v1/bookings/{$booking->id}/exchange", [
                'old_asset_id' => $this->asset1->id,
                'new_asset_id' => $this->asset2->id,
                'reported_issue_category' => 'battery',
                'customer_complaint' => 'Baterai drop',
                'icloud_signout_verified' => true,
            ])
            ->assertOk();

        $booking->refresh();
        $this->assertSame($this->asset2->id, (int) $booking->asset_unit_id);

        // Repair asset1 back to ready -> availability must show 1 available slot (not 0 from double-counting!)
        $this->asset1->update(['status' => 'ready']);
        $this->withHeaders($this->headersFor($this->staffA, $this->branchA->id))
            ->getJson('/api/v1/bookings/availability?' . http_build_query([
                'branch_id' => $this->branchA->id,
                'start_at' => Carbon::now()->addHour()->toIso8601String(),
                'end_at' => Carbon::now()->addHours(5)->toIso8601String(),
            ]))
            ->assertOk()
            ->assertJsonPath('data.0.total_units', 2)
            ->assertJsonPath('data.0.booked_units', 1)
            ->assertJsonPath('data.0.available_slots', 1);

        // #14b: Resignation approval rejects staff who is recipient_id of an in_transit transfer
        InventoryTransfer::create([
            'business_id' => $this->business->id,
            'transfer_code' => 'TRF-INTRANSIT-01',
            'asset_id' => $this->asset1->id,
            'from_affiliate_id' => $this->branchA->id,
            'to_affiliate_id' => $this->branchB->id,
            'sent_by' => $this->staffA->id,
            'recipient_id' => $this->staffB->id,
            'received_by' => null,
            'status' => 'in_transit',
            'sent_at' => Carbon::now(),
        ]);

        $resignReq = StaffResignationRequest::create([
            'business_id' => $this->business->id,
            'business_member_id' => $this->staffBMember->id,
            'user_id' => $this->staffB->id,
            'status' => 'pending',
            'reason' => 'Pindah kerja',
        ]);

        $this->withHeaders($this->headersFor($this->owner, $this->branchA->id))
            ->postJson("/api/v1/businesses/{$this->business->id}/resignation-requests/{$resignReq->id}/approve")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['transfer']);
    }
}
