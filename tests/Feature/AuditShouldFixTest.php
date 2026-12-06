<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\BranchExpense;
use App\Models\Business;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\PricingTier;
use App\Models\User;
use App\Models\Voucher;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesTenantTestContext;
use Tests\TestCase;

class AuditShouldFixTest extends TestCase
{
    use CreatesTenantTestContext;
    use RefreshDatabase;

    private const PNG_BASE64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/l1z6WQAAAABJRU5ErkJggg==';

    protected Business $business;
    protected Affiliate $branch;
    protected User $owner;
    protected User $staff;
    protected PaymentMethod $cashMethod;
    protected Customer $customer;
    protected AssetModel $model;
    protected Asset $asset1;
    protected Asset $asset2;
    protected Asset $asset3;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');

        $this->owner = User::create([
            'name' => 'Owner Should Fix',
            'email' => 'owner.should@sewakasir.test',
            'password' => Hash::make('password'),
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->business = Business::create([
            'name' => 'Should Fix Rental',
            'slug' => 'should-fix-rental',
            'owner_id' => $this->owner->id,
            'is_active' => true,
            'shift_enforcement_enabled' => true,
        ]);

        $this->branch = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'SFX',
            'name' => 'Should Fix Branch',
            'slug' => 'should-fix-branch',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->attachMemberToBusiness($this->business, $this->branch, $this->owner, 'owner');

        $this->staff = User::create([
            'name' => 'Staff Should Fix',
            'email' => 'staff.should@sewakasir.test',
            'password' => Hash::make('password'),
            'role' => 'staff',
            'affiliate_id' => $this->branch->id,
            'is_active' => true,
        ]);
        $this->attachMemberToBusiness($this->business, $this->branch, $this->staff);

        $this->openShiftFor($this->business, $this->branch, $this->staff);

        $this->cashMethod = PaymentMethod::create([
            'code' => 'CASH',
            'name' => 'Tunai',
            'is_active' => true,
        ]);

        $category = AssetCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Kamera',
            'slug' => 'kamera-should-fix',
            'is_active' => true,
        ]);

        $this->model = AssetModel::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'brand' => 'Sony',
            'name' => 'Sony A7',
            'slug' => 'sony-a7-should-fix',
            'is_active' => true,
            'hourly_late_fee' => 20000,
        ]);
        PricingTier::create([
            'model_id' => $this->model->id,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'price' => 200000.00,
            'extension_hourly_rate' => 20000.00,
            'is_active' => true,
        ]);

        $this->asset1 = $this->makeAsset('SFX-01', 'SN-SFX-01');
        $this->asset2 = $this->makeAsset('SFX-02', 'SN-SFX-02');
        $this->asset3 = $this->makeAsset('SFX-03', 'SN-SFX-03');

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Customer Should Fix',
            'phone' => '081200002222',
        ]);
    }

    private function makeAsset(string $code, string $serial): Asset
    {
        return Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branch->id,
            'model_id' => $this->model->id,
            'asset_code' => $code,
            'serial_number' => $serial,
            'status' => 'ready',
        ]);
    }

    private function headers(User $user): array
    {
        $token = $user->createToken('audit-should')->plainTextToken;

        return [
            'Authorization' => "Bearer {$token}",
            'X-Business-Id' => (string) $this->business->id,
            'X-Branch-Id' => (string) $this->branch->id,
        ];
    }

    private function makeBooking(Asset $asset, array $overrides = []): Booking
    {
        $booking = Booking::withoutGlobalScopes()->create(array_merge([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branch->id,
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => $asset->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staff->id,
            'booking_code' => 'RC-SFX-' . strtoupper(Str::random(8)),
            'start_at' => Carbon::now()->subHour(),
            'end_at' => Carbon::now()->addHours(23),
            'duration_hours' => 24,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'status' => 'rented',
            'subtotal_amount' => 200000.00,
            'primary_subtotal' => 200000.00,
            'total_bill' => 200000.00,
            'payment_status' => 'paid',
        ], $overrides));

        BookingItem::create([
            'booking_id' => $booking->id,
            'asset_id' => $asset->id,
            'asset_model_id' => $this->model->id,
            'item_type' => 'primary',
            'status' => 'active',
            'unit_price' => 200000.00,
            'duration_unit' => 'hour',
            'duration_value' => 24,
        ]);

        $asset->update(['status' => 'rented']);

        return $booking;
    }

    public function test_voided_expense_cannot_be_approved_again(): void
    {
        $expense = BranchExpense::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'expense_number' => 'EXP-SFX-001',
            'category' => 'operational',
            'title' => 'Voided expense',
            'amount' => 50000,
            'payment_source' => 'bank_transfer',
            'status' => 'void',
            'requested_by' => $this->staff->id,
        ]);

        $this->withHeaders($this->headers($this->owner))
            ->postJson("/api/v1/cashier/expenses/{$expense->id}/approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'EXPENSE_INVALID_STATUS');
    }

    public function test_expense_receipt_is_private_and_rejects_non_image_payloads(): void
    {
        $headers = $this->headers($this->owner);

        $response = $this->withHeaders($headers)->postJson('/api/v1/cashier/expenses', [
            'title' => 'Receipt upload',
            'amount' => 25000,
            'category' => 'supplies',
            'payment_source' => 'bank_transfer',
            'receipt_image' => self::PNG_BASE64,
        ]);

        $response->assertStatus(201)->assertJsonPath('success', true);
        $expense = BranchExpense::findOrFail($response->json('data.id'));
        $this->assertStringStartsWith('receipt_expenses/', $expense->receipt_image_path);
        $this->assertTrue(Storage::disk('local')->exists($expense->receipt_image_path));
        $this->assertFalse(Storage::disk('public')->exists($expense->receipt_image_path));

        $this->withHeaders($this->headers($this->owner))
            ->getJson("/api/v1/cashier/expenses/{$expense->id}/receipt-file")
            ->assertOk();

        $this->withHeaders($this->headers($this->owner))
            ->postJson('/api/v1/cashier/expenses', [
                'title' => 'Bad payload',
                'amount' => 25000,
                'category' => 'supplies',
                'payment_source' => 'bank_transfer',
                'receipt_image' => 'not-a-data-uri',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['receipt_image']);

        $this->withHeaders($this->headers($this->owner))
            ->post('/api/v1/cashier/expenses', [
                'title' => 'Bad file',
                'amount' => 25000,
                'category' => 'supplies',
                'payment_source' => 'bank_transfer',
                'receipt_image' => UploadedFile::fake()->create('evil.php', 10, 'application/x-php'),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['receipt_image']);
    }

    public function test_voucher_quota_is_enforced_across_redemptions(): void
    {
        $voucher = Voucher::create([
            'business_id' => $this->business->id,
            'code' => 'ONCE' . strtoupper(Str::random(4)),
            'name' => 'One redemption',
            'discount_percentage' => 10,
            'max_discount_cap' => 50000,
            'min_transaction_amount' => 0,
            'usage_limit_total' => 1,
            'start_at' => Carbon::now()->subDay(),
            'end_at' => Carbon::now()->addMonth(),
            'created_by' => $this->owner->id,
            'is_active' => true,
        ]);

        $payload = [
            'branch_id' => $this->branch->id,
            'customer_name' => $this->customer->name,
            'customer_phone' => $this->customer->phone,
            'duration_hours' => 24,
            'payment_method_id' => $this->cashMethod->id,
            'cash_received' => 200000,
            'voucher_code' => $voucher->code,
        ];

        $this->withHeaders($this->headers($this->staff))
            ->postJson('/api/v1/bookings', $payload + ['asset_ids' => [$this->asset1->id]])
            ->assertStatus(201);

        $this->withHeaders($this->headers($this->staff))
            ->postJson('/api/v1/bookings', $payload + ['asset_ids' => [$this->asset2->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['voucher_code']);
    }

    public function test_exchange_rejects_a_unit_pinned_by_an_overlapping_booking(): void
    {
        $booking = $this->makeBooking($this->asset1);

        $future = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branch->id,
            'asset_model_id' => $this->model->id,
            'asset_unit_id' => $this->asset3->id,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staff->id,
            'booking_code' => 'RC-SFX-FUTURE',
            'start_at' => Carbon::now()->addHours(2),
            'end_at' => Carbon::now()->addHours(10),
            'duration_hours' => 8,
            'status' => 'booked',
            'subtotal_amount' => 100000.00,
            'total_bill' => 100000.00,
            'payment_status' => 'unpaid',
        ]);
        BookingItem::create([
            'booking_id' => $future->id,
            'asset_id' => $this->asset3->id,
            'asset_model_id' => $this->model->id,
            'item_type' => 'primary',
            'status' => 'active',
            'unit_price' => 100000.00,
        ]);

        $this->withHeaders($this->headers($this->staff))
            ->postJson("/api/v1/bookings/{$booking->id}/exchange", [
                'old_asset_id' => $this->asset1->id,
                'new_asset_id' => $this->asset3->id,
                'reported_issue_category' => 'function_performance',
                'customer_complaint' => 'Unit bermasalah',
                'icloud_signout_verified' => true,
                'payment_method_id' => $this->cashMethod->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_asset_id']);
    }

    public function test_dashboard_caps_overdue_alerts_and_uses_the_late_fee_engine(): void
    {
        for ($i = 1; $i <= 21; $i++) {
            $this->makeBooking($this->asset1, [
                'booking_code' => 'RC-SFX-OD-' . $i,
                'start_at' => Carbon::now()->subHours(5),
                'end_at' => Carbon::now()->subHours(3),
            ]);
        }

        $response = $this->withHeaders($this->headers($this->owner))
            ->getJson('/api/v1/dashboard/kpi?branch_id=' . $this->branch->id);

        $response->assertOk();
        $this->assertCount(20, $response->json('data.overdue_alerts'));
        $this->assertEquals(21, $response->json('data.kpi.overdue_count'));
        $this->assertGreaterThan(0, (float) $response->json('data.overdue_alerts.0.running_penalty'));
    }
}
