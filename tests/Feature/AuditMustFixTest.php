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
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\PricingTier;
use App\Models\RentalUnitExchange;
use App\Models\ReturnInspection;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditMustFixTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Affiliate $branchA;
    protected Affiliate $branchB;
    protected User $owner;
    protected User $adminA;
    protected User $staffA;
    protected User $staffB;
    protected BusinessMember $ownerMember;
    protected BusinessMember $adminMember;
    protected BusinessMember $staffAMember;
    protected BusinessMember $staffBMember;
    protected PaymentMethod $cashMethod;
    protected Customer $customer;
    protected AssetModel $modelA;
    protected AssetModel $modelB;
    protected Asset $asset1;
    protected Asset $asset2;
    protected Asset $asset3;
    protected CashDrawerShift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cashMethod = PaymentMethod::create([
            'code' => 'CASH',
            'name' => 'Tunai',
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'name' => 'Owner Audit',
            'email' => 'owner.audit@sewakasir.test',
            'password' => Hash::make('password'),
            'role' => 'owner',
            'is_active' => true,
            'manager_override_pin' => Hash::make('111111'),
        ]);

        $this->business = Business::create([
            'name' => 'Audit Rental',
            'slug' => 'audit-rental',
            'owner_id' => $this->owner->id,
            'timezone' => 'Asia/Jakarta',
            'shift_enforcement_enabled' => true,
            'is_active' => true,
        ]);

        $this->branchA = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'AUD',
            'name' => 'Cabang Audit',
            'slug' => 'cabang-audit',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->branchB = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'AUB',
            'name' => 'Cabang Audit B',
            'slug' => 'cabang-audit-b',
            'is_central' => false,
            'is_active' => true,
        ]);

        $this->owner->update(['affiliate_id' => $this->branchA->id]);
        $this->ownerMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'manager_override_pin' => Hash::make('111111'),
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $this->ownerMember->id,
            'affiliate_id' => $this->branchA->id,
        ]);

        $this->adminA = User::create([
            'name' => 'Admin Audit A',
            'email' => 'admin.a.audit@sewakasir.test',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'affiliate_id' => $this->branchA->id,
            'is_active' => true,
            'manager_override_pin' => Hash::make('222222'),
        ]);
        $this->adminMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->adminA->id,
            'role' => 'admin',
            'manager_override_pin' => Hash::make('222222'),
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $this->adminMember->id,
            'affiliate_id' => $this->branchA->id,
        ]);

        $this->staffA = User::create([
            'name' => 'Staff Audit A',
            'email' => 'staff.a.audit@sewakasir.test',
            'password' => Hash::make('password'),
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
            'name' => 'Staff Audit B',
            'email' => 'staff.b.audit@sewakasir.test',
            'password' => Hash::make('password'),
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

        $category = AssetCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Kamera',
            'slug' => 'kamera-audit',
            'is_addon' => false,
            'is_active' => true,
        ]);

        $this->modelA = AssetModel::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'brand' => 'Sony',
            'name' => 'Sony A7',
            'slug' => 'sony-a7-audit',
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

        $this->modelB = AssetModel::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'brand' => 'Sony',
            'name' => 'Sony A9',
            'slug' => 'sony-a9-audit',
            'is_addon' => false,
            'is_active' => true,
        ]);
        PricingTier::create([
            'model_id' => $this->modelB->id,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'price' => 300000.00,
            'extension_hourly_rate' => 30000.00,
            'is_active' => true,
        ]);

        $this->asset1 = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->modelA->id,
            'asset_code' => 'AUD-01',
            'serial_number' => 'SN-AUD-01',
            'status' => 'ready',
        ]);
        $this->asset2 = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->modelA->id,
            'asset_code' => 'AUD-02',
            'serial_number' => 'SN-AUD-02',
            'status' => 'ready',
        ]);
        $this->asset3 = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->modelB->id,
            'asset_code' => 'AUD-03',
            'serial_number' => 'SN-AUD-03',
            'status' => 'ready',
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Customer Audit',
            'phone' => '081200001111',
        ]);

        $this->shift = CashDrawerShift::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'opened_by' => $this->staffA->id,
            'shift_number' => 'SHF-AUD-001',
            'opening_cash_float' => 1000000.00,
            'status' => 'open',
            'opened_at' => Carbon::now()->subHour(),
        ]);
    }

    private function authHeaders(User $user, ?Affiliate $branch = null): array
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('audit-test')->plainTextToken;

        return [
            'Authorization' => "Bearer {$token}",
            'X-Business-Id' => (string) $this->business->id,
            'X-Branch-Id' => (string) ($branch ?? $this->branchA)->id,
        ];
    }

    private function makeBooking(array $overrides = [], ?Asset $asset = null): Booking
    {
        $asset ??= $this->asset1;
        $startAt = $overrides['start_at'] ?? Carbon::now()->subHour();
        $endAt = $overrides['end_at'] ?? Carbon::now()->addHours(23);

        $booking = Booking::withoutGlobalScopes()->create(array_merge([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'asset_model_id' => $asset->model_id,
            'asset_unit_id' => $asset->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'booking_code' => 'RC-AUD-' . strtoupper(Str::random(8)),
            'start_at' => $startAt,
            'end_at' => $endAt,
            'duration_hours' => 24,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'status' => 'rented',
            'subtotal_amount' => 200000.00,
            'primary_subtotal' => 200000.00,
            'total_bill' => 200000.00,
            'deposit_fee' => 0.00,
            'payment_status' => 'paid',
        ], $overrides));

        BookingItem::create([
            'booking_id' => $booking->id,
            'asset_id' => $asset->id,
            'asset_model_id' => $asset->model_id,
            'item_type' => 'primary',
            'status' => 'active',
            'unit_price' => 200000.00,
            'duration_unit' => 'hour',
            'duration_value' => 24,
        ]);

        $asset->update(['status' => 'rented']);

        return $booking;
    }

    private function addPayment(Booking $booking, string $type, float $amount, array $overrides = []): PaymentTransaction
    {
        return PaymentTransaction::create(array_merge([
            'business_id' => $this->business->id,
            'branch_id' => $booking->affiliate_id,
            'transaction_code' => 'TX-' . strtoupper(Str::random(12)),
            'receipt_number' => 'REC-' . strtoupper(Str::random(12)),
            'booking_id' => $booking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => $type,
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => $amount,
            'cash_received' => $amount,
            'cash_change' => 0.00,
            'transacted_at' => Carbon::now(),
        ], $overrides));
    }

    private function returnPayload(array $overrides = []): array
    {
        return array_merge([
            'condition_grade' => 'A',
            'checklist_results' => ['screen_normal' => true],
            'accessories_returned' => ['cable' => true, 'adapter' => true],
        ], $overrides);
    }

    public function test_zero_payment_scheduled_deposit_is_not_refunded(): void
    {
        $booking = $this->makeBooking([
            'deposit_fee' => 500000.00,
            'total_bill' => 700000.00,
            'payment_status' => 'unpaid',
        ]);

        $response = $this->withHeaders($this->authHeaders($this->staffA))
            ->postJson("/api/v1/bookings/{$booking->id}/return", $this->returnPayload());

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(0.0, (float) $response->json('data.deposit_refunded'));
        $this->assertDatabaseMissing('payment_transactions', [
            'booking_id' => $booking->id,
            'type' => 'deposit_refund',
        ]);
    }

    public function test_deposit_refund_is_capped_to_actually_collected_deposit(): void
    {
        $booking = $this->makeBooking([
            'deposit_fee' => 500000.00,
            'total_bill' => 700000.00,
            'payment_status' => 'partial',
        ]);

        $this->addPayment($booking, 'deposit', 100000.00);
        $this->addPayment($booking, 'deposit', 50000.00, ['status' => 'void']);

        $response = $this->withHeaders($this->authHeaders($this->staffA))
            ->postJson("/api/v1/bookings/{$booking->id}/return", $this->returnPayload());

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(100000.0, (float) $response->json('data.deposit_refunded'));
        $this->assertDatabaseHas('payment_transactions', [
            'booking_id' => $booking->id,
            'type' => 'deposit_refund',
            'direction' => 'outflow',
            'amount' => 100000.00,
        ]);
    }

    public function test_no_show_refund_requires_manager_pin_and_open_shift(): void
    {
        $booking = $this->makeBooking([
            'status' => 'booked',
            'start_at' => Carbon::now()->addHours(2),
            'end_at' => Carbon::now()->addHours(26),
            'total_bill' => 200000.00,
            'payment_status' => 'partial',
        ]);
        $this->addPayment($booking, 'dp', 100000.00);

        $this->withHeaders($this->authHeaders($this->staffA))
            ->postJson("/api/v1/bookings/{$booking->id}/no-show", [
                'dp_disposition' => 'refunded',
                'reason' => 'Pelanggan tidak datang',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['manager_pin']);

        $this->shift->update(['status' => 'closed', 'closed_at' => Carbon::now()]);

        $this->withHeaders($this->authHeaders($this->staffA))
            ->postJson("/api/v1/bookings/{$booking->id}/no-show", [
                'dp_disposition' => 'refunded',
                'reason' => 'Pelanggan tidak datang',
                'manager_pin' => '222222',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SHIFT_NOT_ACTIVE');

        $this->assertDatabaseMissing('payment_transactions', [
            'booking_id' => $booking->id,
            'type' => 'refund',
        ]);
    }

    public function test_extension_fee_override_requires_manager_pin(): void
    {
        $booking = $this->makeBooking();

        $this->withHeaders($this->authHeaders($this->staffA))
            ->postJson("/api/v1/bookings/{$booking->id}/extend", [
                'additional_hours' => 2,
                'additional_fee' => 1,
                'payment_method_id' => $this->cashMethod->id,
                'cash_received' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['manager_pin']);

        $response = $this->withHeaders($this->authHeaders($this->staffA))
            ->postJson("/api/v1/bookings/{$booking->id}/extend", [
                'additional_hours' => 2,
                'additional_fee' => 1,
                'manager_pin' => '222222',
                'payment_method_id' => $this->cashMethod->id,
                'cash_received' => 1,
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.extension_subtotal', 1)
            ->assertJsonPath('data.payment.amount', '1.00');
    }

    public function test_exchange_replays_with_the_same_x_idempotency_key(): void
    {
        $booking = $this->makeBooking([], $this->asset1);
        $key = (string) Str::uuid();

        $payload = [
            'old_asset_id' => $this->asset1->id,
            'new_asset_id' => $this->asset3->id,
            'reported_issue_category' => 'function_performance',
            'customer_complaint' => 'Unit tidak dapat fokus',
            'icloud_signout_verified' => true,
            'payment_method_id' => $this->cashMethod->id,
            'cash_received' => 100000.00,
        ];

        $first = $this->withHeaders($this->authHeaders($this->staffA) + ['X-Idempotency-Key' => $key])
            ->postJson("/api/v1/bookings/{$booking->id}/exchange", $payload);

        $first->assertOk()->assertJsonPath('success', true);

        $second = $this->withHeaders($this->authHeaders($this->staffA) + ['X-Idempotency-Key' => $key])
            ->postJson("/api/v1/bookings/{$booking->id}/exchange", $payload);

        $second->assertOk()->assertHeader('X-Idempotent-Replay', 'true');

        $this->assertEquals(1, RentalUnitExchange::withoutGlobalScopes()->count());
        $this->assertEquals(1, PaymentTransaction::where('booking_id', $booking->id)->where('type', 'exchange')->count());
    }

    public function test_idempotency_key_from_another_endpoint_is_rejected(): void
    {
        $booking = $this->makeBooking();
        $key = (string) Str::uuid();

        $this->withHeaders($this->authHeaders($this->staffA) + ['X-Idempotency-Key' => $key])
            ->postJson('/api/v1/cashier/shift/close', [
                'shift_id' => $this->shift->id,
                'actual_cash_counted' => 1000000.00,
            ])
            ->assertOk();

        $this->withHeaders($this->authHeaders($this->staffA) + ['X-Idempotency-Key' => $key])
            ->postJson("/api/v1/bookings/{$booking->id}/return", $this->returnPayload())
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_PAYLOAD_MISMATCH');
    }

    public function test_idempotency_key_with_modified_payload_is_rejected(): void
    {
        $booking = $this->makeBooking();
        $key = (string) Str::uuid();

        $this->withHeaders($this->authHeaders($this->staffA) + ['X-Idempotency-Key' => $key])
            ->postJson("/api/v1/bookings/{$booking->id}/return", $this->returnPayload())
            ->assertOk();

        $this->withHeaders($this->authHeaders($this->staffA) + ['X-Idempotency-Key' => $key])
            ->postJson("/api/v1/bookings/{$booking->id}/return", $this->returnPayload([
                'condition_grade' => 'B',
            ]))
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_PAYLOAD_MISMATCH');

        $this->assertEquals(1, ReturnInspection::where('booking_id', $booking->id)->count());
    }

    public function test_branch_admin_cannot_change_owner_or_cross_branch_pins(): void
    {
        $headers = $this->authHeaders($this->adminA);

        $this->withHeaders($headers)
            ->putJson("/api/v1/businesses/{$this->business->id}/members/{$this->ownerMember->id}/pin", [
                'pin' => '999999',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'OWNER_PIN_PROTECTED');

        $this->withHeaders($headers)
            ->putJson("/api/v1/businesses/{$this->business->id}/members/{$this->staffBMember->id}/pin", [
                'pin' => '888888',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        $this->withHeaders($headers)
            ->putJson("/api/v1/businesses/{$this->business->id}/members/{$this->staffAMember->id}/pin", [
                'pin' => '123456',
                'branch_id' => $this->branchA->id,
            ])
            ->assertOk();

        $this->withHeaders($headers)
            ->putJson("/api/v1/businesses/{$this->business->id}/members/{$this->staffAMember->id}/pin", [
                'pin' => '654321',
                'branch_id' => $this->branchA->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_pin']);

        $this->withHeaders($headers)
            ->putJson("/api/v1/businesses/{$this->business->id}/members/{$this->staffAMember->id}/pin", [
                'pin' => '654321',
                'current_pin' => '000000',
                'branch_id' => $this->branchA->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_pin']);

        $this->withHeaders($headers)
            ->putJson("/api/v1/businesses/{$this->business->id}/members/{$this->staffAMember->id}/pin", [
                'pin' => '654321',
                'current_pin' => '123456',
                'branch_id' => $this->branchA->id,
            ])
            ->assertOk();

        $this->assertTrue(Hash::check('654321', $this->staffAMember->fresh()->manager_override_pin));
    }

    public function test_duplicate_return_returns_existing_inspection_without_500(): void
    {
        $booking = $this->makeBooking();

        $first = $this->withHeaders($this->authHeaders($this->staffA) + ['X-Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/bookings/{$booking->id}/return", $this->returnPayload());

        $first->assertOk();
        $inspectionId = (int) $first->json('data.id');

        $second = $this->withHeaders($this->authHeaders($this->staffA) + ['X-Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/bookings/{$booking->id}/return", $this->returnPayload());

        $second->assertOk();
        $this->assertEquals($inspectionId, (int) $second->json('data.id'));
        $this->assertEquals(1, ReturnInspection::where('booking_id', $booking->id)->count());
    }
}
