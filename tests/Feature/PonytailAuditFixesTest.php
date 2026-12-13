<?php

namespace Tests\Feature;

use App\Http\Resources\BusinessMembershipResource;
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
use App\Models\ReturnInspection;
use App\Models\StaffResignationRequest;
use App\Models\TenantNotification;
use App\Models\User;
use App\Services\BookingAvailabilityService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PonytailAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Affiliate $branchA;
    protected Affiliate $branchB;
    protected User $owner;
    protected User $staffA;
    protected User $staffB;
    protected BusinessMember $ownerMember;
    protected BusinessMember $staffAMember;
    protected BusinessMember $staffBMember;
    protected AssetCategory $phoneCategory;
    protected AssetCategory $addonCategory;
    protected AssetModel $iphoneModel;
    protected AssetModel $addonModel;
    protected Customer $customer;
    protected PaymentMethod $cashMethod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cashMethod = PaymentMethod::firstOrCreate(
            ['code' => 'CASH'],
            ['name' => 'Tunai', 'is_active' => true]
        );

        $this->owner = User::create([
            'name' => 'Owner Utama',
            'email' => 'owner.audit@test.com',
            'password' => Hash::make('password123'),
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->business = Business::create([
            'name' => 'Audit Rental',
            'slug' => 'audit-rental',
            'owner_id' => $this->owner->id,
            'timezone' => 'Asia/Jakarta',
            'is_active' => true,
            'shift_enforcement_enabled' => true,
            'shift_opening_time' => '22:00',
            'shift_closing_time' => '06:00',
            'shift_grace_period_minutes' => 60,
        ]);

        $this->branchA = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'CBGA',
            'name' => 'Cabang A',
            'slug' => 'cabang-a',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->branchB = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'CBGB',
            'name' => 'Cabang B',
            'slug' => 'cabang-b',
            'is_central' => false,
            'is_active' => true,
        ]);

        $this->ownerMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'manager_override_pin' => Hash::make('123456'),
            'is_active' => true,
        ]);

        $this->staffA = User::create([
            'name' => 'Staff A',
            'email' => 'staffa.audit@test.com',
            'password' => Hash::make('password123'),
            'role' => 'staff',
            'is_active' => true,
        ]);
        $this->staffAMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->staffA->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create(['business_member_id' => $this->staffAMember->id, 'affiliate_id' => $this->branchA->id]);

        $this->staffB = User::create([
            'name' => 'Staff B',
            'email' => 'staffb.audit@test.com',
            'password' => Hash::make('password123'),
            'role' => 'staff',
            'is_active' => true,
        ]);
        $this->staffBMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->staffB->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create(['business_member_id' => $this->staffBMember->id, 'affiliate_id' => $this->branchB->id]);

        $this->phoneCategory = AssetCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Smartphones',
            'slug' => 'smartphones',
            'is_addon' => false,
            'is_active' => true,
        ]);
        $this->addonCategory = AssetCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Aksesoris',
            'slug' => 'aksesoris',
            'is_addon' => true,
            'is_active' => true,
        ]);

        $this->iphoneModel = AssetModel::create([
            'business_id' => $this->business->id,
            'category_id' => $this->phoneCategory->id,
            'name' => 'iPhone 15',
            'slug' => 'iphone-15',
            'brand' => 'Apple',
            'is_addon' => false,
            'is_active' => true,
        ]);
        PricingTier::create([
            'model_id' => $this->iphoneModel->id,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'price' => 150000,
            'extension_hourly_rate' => 10000,
            'is_active' => true,
        ]);
        PricingTier::create([
            'model_id' => $this->iphoneModel->id,
            'duration_unit' => 'hour',
            'duration_value' => 48,
            'duration_hours' => 48,
            'price' => 280000,
            'extension_hourly_rate' => 10000,
            'is_active' => true,
        ]);

        $this->addonModel = AssetModel::create([
            'business_id' => $this->business->id,
            'category_id' => $this->addonCategory->id,
            'name' => 'Powerbank',
            'slug' => 'powerbank',
            'brand' => 'Anker',
            'is_addon' => true,
            'is_active' => true,
        ]);
        PricingTier::create([
            'model_id' => $this->addonModel->id,
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'price' => 20000,
            'extension_hourly_rate' => 2000,
            'is_active' => true,
        ]);
        PricingTier::create([
            'model_id' => $this->addonModel->id,
            'duration_unit' => 'hour',
            'duration_value' => 48,
            'duration_hours' => 48,
            'price' => 35000,
            'extension_hourly_rate' => 2000,
            'is_active' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Pelanggan Uji',
            'phone' => '081234567890',
        ]);
    }

    private function authAs(User $user, ?int $businessId = null, ?int $branchId = null): self
    {
        auth()->forgetGuards();
        $token = $user->createToken('test')->plainTextToken;
        $headers = [
            'Authorization' => "Bearer {$token}",
            'X-Business-Id' => (string) ($businessId ?? $this->business->id),
        ];
        if ($branchId !== null) {
            $headers['X-Branch-Id'] = (string) $branchId;
        }
        return $this->withHeaders($headers);
    }

    private function openShift(Affiliate $branch, User $user, ?Carbon $openedAt = null): CashDrawerShift
    {
        return CashDrawerShift::create([
            'business_id' => $branch->business_id,
            'branch_id' => $branch->id,
            'opened_by' => $user->id,
            'shift_number' => 'SHF-' . uniqid(),
            'opening_cash_float' => 500000,
            'status' => 'open',
            'opened_at' => $openedAt ?? Carbon::now()->subHour(),
        ]);
    }

    /** #1: Penalty checkout subtracts forfeited deposit instead of double-charging */
    public function test_penalty_payment_deducts_forfeited_deposit_offset(): void
    {
        $shift = $this->openShift($this->branchA, $this->staffA);
        $asset = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->iphoneModel->id,
            'asset_code' => 'IPH-PEN-01',
            'status' => 'ready',
        ]);

        $booking = Booking::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-PEN-01',
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'asset_model_id' => $this->iphoneModel->id,
            'asset_unit_id' => $asset->id,
            'start_at' => Carbon::now()->subDays(2),
            'end_at' => Carbon::now()->subDay(),
            'duration_hours' => 24,
            'status' => 'returned',
            'subtotal_amount' => 150000,
            'deposit_fee' => 100000,
            'total_bill' => 250000,
            'remaining_balance' => 0,
            'payment_status' => 'partial',
        ]);

        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $shift->id,
            'transaction_code' => 'TX-SET-1',
            'receipt_number' => 'REC-SET-1',
            'booking_id' => $booking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'settlement',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 150000,
            'transacted_at' => Carbon::now()->subDays(2),
        ]);
        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'shift_id' => $shift->id,
            'transaction_code' => 'TX-DEP-1',
            'receipt_number' => 'REC-DEP-1',
            'booking_id' => $booking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'deposit',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 100000,
            'transacted_at' => Carbon::now()->subDays(2),
        ]);

        ReturnInspection::create([
            'booking_id' => $booking->id,
            'inspected_by' => $this->staffA->id,
            'returned_at' => Carbon::now()->subMinutes(10),
            'condition_grade' => 'A',
            'checklist_results' => [],
            'accessories_returned' => [],
            'late_minutes' => 120,
            'late_fee' => 150000,
            'damage_fee' => 0,
            'total_penalty' => 150000,
            'deposit_refunded' => 0,
        ]);

        // Only 50,000 uncovered penalty should be charged (150k - 100k forfeited deposit)
        $res = $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
            ->postJson('/api/v1/cashier/pay', [
                'booking_id' => $booking->id,
                'payment_method_id' => $this->cashMethod->id,
                'payment_type' => 'penalty',
                'cash_received' => 50000,
            ]);

        $res->assertCreated()
            ->assertJsonPath('data.amount_due', 50000)
            ->assertJsonPath('data.booking.payment_status', 'paid');
    }

    /** #2: Overdue unreturned unit blocks future bookings starting after now */
    public function test_overdue_unreturned_unit_is_unavailable_for_future_booking(): void
    {
        $asset = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->iphoneModel->id,
            'asset_code' => 'IPH-OVD-01',
            'status' => 'rented',
        ]);

        Booking::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-OVD-01',
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'asset_model_id' => $this->iphoneModel->id,
            'asset_unit_id' => $asset->id,
            'start_at' => Carbon::now()->subHours(10),
            'end_at' => Carbon::now()->subHours(2),
            'duration_hours' => 8,
            'status' => 'rented',
            'total_bill' => 150000,
            'payment_status' => 'paid',
        ]);

        $availability = app(BookingAvailabilityService::class);
        $futureStart = Carbon::now()->addHours(2);
        $futureEnd = Carbon::now()->addHours(6);

        $this->assertFalse($availability->isAssetAvailableForWindow($asset, $futureStart, $futureEnd));
        $cap = $availability->getBranchModelCapacity($this->branchA->id, $this->iphoneModel->id, $futureStart, $futureEnd, null, $this->business->id);
        $this->assertSame(0, $cap['available_slots']);
    }

    /** #3 & #4: Day-unit duration edit, multi-primary revenue preservation, and add-on extension blocking overlapping primary */
    public function test_duration_adjustment_handles_days_multi_primary_and_primary_conflict_on_addon_extend(): void
    {
        $this->openShift($this->branchA, $this->staffA);
        $asset1 = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->iphoneModel->id,
            'asset_code' => 'IPH-DUR-01',
            'status' => 'rented',
        ]);
        $asset2 = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->iphoneModel->id,
            'asset_code' => 'IPH-DUR-02',
            'status' => 'rented',
        ]);
        $addonAsset = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->addonModel->id,
            'asset_code' => 'PWB-DUR-01',
            'status' => 'rented',
        ]);

        $startAt = Carbon::now()->subHours(2);
        $endAt = $startAt->copy()->addHours(48);
        $booking = Booking::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-DUR-MULTI',
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'asset_model_id' => $this->iphoneModel->id,
            'asset_unit_id' => $asset1->id,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'duration_unit' => 'day',
            'duration_value' => 2,
            'duration_hours' => 48,
            'status' => 'rented',
            'primary_subtotal' => 560000,
            'addon_subtotal' => 35000,
            'subtotal_amount' => 595000,
            'total_bill' => 595000,
            'remaining_balance' => 595000,
            'payment_status' => 'unpaid',
        ]);

        BookingItem::create([
            'booking_id' => $booking->id,
            'asset_id' => $asset1->id,
            'asset_model_id' => $this->iphoneModel->id,
            'item_type' => 'primary',
            'duration_unit' => 'day',
            'duration_value' => 2,
            'unit_price' => 280000,
            'status' => 'active',
        ]);
        BookingItem::create([
            'booking_id' => $booking->id,
            'asset_id' => $asset2->id,
            'asset_model_id' => $this->iphoneModel->id,
            'item_type' => 'primary',
            'duration_unit' => 'day',
            'duration_value' => 2,
            'unit_price' => 280000,
            'status' => 'active',
        ]);
        $addonItem = BookingItem::create([
            'booking_id' => $booking->id,
            'asset_id' => $addonAsset->id,
            'asset_model_id' => $this->addonModel->id,
            'item_type' => 'addon',
            'duration_unit' => 'day',
            'duration_value' => 2,
            'unit_price' => 35000,
            'status' => 'active',
        ]);

        // #3: Decreasing a 2-day add-on by 24 hours must succeed (48h -> 24h) and set duration_unit = hour
        $decRes = $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
            ->postJson("/api/v1/bookings/{$booking->id}/adjust-duration", [
                'booking_item_id' => $addonItem->id,
                'direction' => 'decrease',
                'hours_delta' => 24,
                'manager_pin' => '123456',
            ]);
        $decRes->assertOk();
        $addonItem->refresh();
        $this->assertSame('hour', $addonItem->duration_unit);
        $this->assertSame(24, (int) $addonItem->duration_value);
        $this->assertEquals(20000.0, (float) $addonItem->unit_price);

        // #4: Reserve primary asset1 right after booking ends; extending add-on past end_at must fail 422
        Booking::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-NEXT-CONF',
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'asset_model_id' => $this->iphoneModel->id,
            'asset_unit_id' => $asset1->id,
            'start_at' => $endAt->copy()->addHour(),
            'end_at' => $endAt->copy()->addHours(10),
            'duration_hours' => 9,
            'status' => 'booked',
            'total_bill' => 150000,
            'payment_status' => 'unpaid',
        ]);

        $conflictRes = $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
            ->postJson("/api/v1/bookings/{$booking->id}/adjust-duration", [
                'booking_item_id' => $addonItem->id,
                'direction' => 'increase',
                'hours_delta' => 30,
            ]);
        $conflictRes->assertStatus(422);

        // #3 multi-primary: Extending primary by 1h (when no conflict) must price BOTH primary units, never drop bill
        Booking::where('booking_code', 'BK-NEXT-CONF')->delete();
        $incRes = $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
            ->postJson("/api/v1/bookings/{$booking->id}/adjust-duration", [
                'direction' => 'increase',
                'hours_delta' => 1,
            ]);
        $incRes->assertOk();
        $booking->refresh();
        $this->assertEquals(580000.0, (float) $booking->primary_subtotal);
        $this->assertSame('hour', $booking->duration_unit);
        $this->assertSame(49, (int) $booking->duration_hours);
    }

    /** #5: Cross-branch staff cannot read Branch A booking via idempotency key fallback */
    public function test_cross_branch_idempotency_key_does_not_leak_other_branch_booking(): void
    {
        $key = 'shared-key-cross-branch-123';
        $assetA = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->iphoneModel->id,
            'asset_code' => 'IPH-IDEM-A',
            'status' => 'ready',
        ]);
        $assetB = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchB->id,
            'model_id' => $this->iphoneModel->id,
            'asset_code' => 'IPH-IDEM-B',
            'status' => 'ready',
        ]);

        Booking::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-SECRET-A',
            'idempotency_key' => $key,
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'asset_model_id' => $this->iphoneModel->id,
            'asset_unit_id' => $assetA->id,
            'start_at' => Carbon::now()->addDay(),
            'end_at' => Carbon::now()->addDays(2),
            'duration_hours' => 24,
            'status' => 'booked',
            'total_bill' => 150000,
            'payment_status' => 'unpaid',
        ]);

        Cache::flush();

        $res = $this->authAs($this->staffB, $this->business->id, $this->branchB->id)
            ->withHeader('X-Idempotency-Key', $key)
            ->postJson('/api/v1/bookings', [
                'is_scheduled' => true,
                'branch_id' => $this->branchB->id,
                'customer_name' => 'Other Customer',
                'customer_phone' => '0899999999',
                'asset_ids' => [$assetB->id],
                'start_at' => Carbon::now()->addDays(3)->toIso8601String(),
                'duration_unit' => 'hour',
                'duration_value' => 24,
            ]);

        $res->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_PAYLOAD_MISMATCH');
        $this->assertStringNotContainsString('BK-SECRET-A', $res->getContent());
    }

    /** #6: Asset update rejects changing rejected/reserved status and manually setting rented */
    public function test_asset_update_blocks_rejected_reserved_and_manual_rented_transitions(): void
    {
        $rejected = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->iphoneModel->id,
            'asset_code' => 'IPH-REJ-01',
            'status' => 'rejected',
        ]);
        $reserved = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->iphoneModel->id,
            'asset_code' => 'IPH-RES-01',
            'status' => 'reserved',
        ]);
        $ready = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->iphoneModel->id,
            'asset_code' => 'IPH-RDY-01',
            'status' => 'ready',
        ]);

        $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
            ->putJson("/api/v1/assets/{$rejected->id}", ['status' => 'ready'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'REJECTED_STATUS_LOCKED');

        $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
            ->putJson("/api/v1/assets/{$reserved->id}", ['status' => 'ready'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'RESERVED_STATUS_LOCKED');

        $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
            ->putJson("/api/v1/assets/{$ready->id}", ['status' => 'rented'])
            ->assertStatus(422);
    }

    /** #7: Product base64 upload rejects non-image bytes */
    public function test_product_base64_upload_rejects_non_image_payload(): void
    {
        Storage::fake('public');

        $res = $this->authAs($this->owner, $this->business->id, $this->branchA->id)
            ->postJson('/api/v1/products', [
                'category_id' => $this->phoneCategory->id,
                'name' => 'Fake Image Phone',
                'brand' => 'Apple',
                'image_base64' => 'data:image/png;base64,' . base64_encode('<html>not an image</html>'),
            ]);

        $res->assertStatus(422)
            ->assertJsonValidationErrors(['image']);
        $this->assertEmpty(Storage::disk('public')->allFiles('models'));
    }

    /** #8: Self-revoke PIN requires current_pin with rate limit; setting PIN does not lock unrestricted admin to a branch */
    public function test_pin_self_revoke_requires_current_pin_and_admin_stays_unrestricted(): void
    {
        $admin = User::create([
            'name' => 'Admin Pusat',
            'email' => 'admin.wide@test.com',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'is_active' => true,
        ]);
        $adminMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $admin->id,
            'role' => 'admin',
            'is_active' => true,
        ]);

        // Setting PIN while sending X-Branch-Id must NOT create a branch_members lockout row for unrestricted admin
        $this->authAs($this->owner, $this->business->id, $this->branchA->id)
            ->putJson("/api/v1/businesses/{$this->business->id}/members/{$adminMember->id}/pin", [
                'pin' => '654321',
            ])
            ->assertOk();

        $this->assertSame(0, BranchMember::where('business_member_id', $adminMember->id)->count());

        // Self-revoking without current_pin must fail 422
        $this->authAs($admin, $this->business->id)
            ->deleteJson("/api/v1/businesses/{$this->business->id}/members/{$adminMember->id}/pin")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_pin']);

        // Brute-forcing current_pin hits 429 PIN_RATE_LIMITED
        for ($i = 0; $i < 5; $i++) {
            $this->authAs($admin, $this->business->id)
                ->deleteJson("/api/v1/businesses/{$this->business->id}/members/{$adminMember->id}/pin", [
                    'current_pin' => '000000',
                ])
                ->assertStatus(422);
        }

        $this->authAs($admin, $this->business->id)
            ->deleteJson("/api/v1/businesses/{$this->business->id}/members/{$adminMember->id}/pin", [
                'current_pin' => '654321',
            ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'PIN_RATE_LIMITED');
    }

    /** #9: Cross-business X-Business-Id header cannot bypass resignation open-shift guardrail */
    public function test_resignation_approve_by_id_enforces_open_shift_across_business_context(): void
    {
        $business2 = Business::create([
            'name' => 'Second Rental',
            'slug' => 'second-rental',
            'owner_id' => $this->owner->id,
            'is_active' => true,
        ]);
        BusinessMember::create([
            'business_id' => $business2->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);
        $branch2 = Affiliate::create([
            'business_id' => $business2->id,
            'code' => 'B2A',
            'name' => 'Branch 2A',
            'slug' => 'branch-2a',
            'is_central' => true,
            'is_active' => true,
        ]);
        $staff2 = User::create([
            'name' => 'Staff Biz 2',
            'email' => 'staff2@test.com',
            'password' => Hash::make('password123'),
            'role' => 'staff',
            'is_active' => true,
        ]);
        $member2 = BusinessMember::create([
            'business_id' => $business2->id,
            'user_id' => $staff2->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create(['business_member_id' => $member2->id, 'affiliate_id' => $branch2->id]);

        $this->openShift($branch2, $staff2);

        $resignation = StaffResignationRequest::create([
            'business_id' => $business2->id,
            'business_member_id' => $member2->id,
            'user_id' => $staff2->id,
            'status' => 'pending',
            'reason' => 'Resign',
        ]);

        // Owner is currently scoped to Business 1 (X-Business-Id: 1) and taps approveById for Business 2
        $res = $this->authAs($this->owner, $this->business->id)
            ->postJson("/api/v1/resignation-requests/{$resignation->id}/approve");

        $res->assertStatus(422)
            ->assertJsonValidationErrors(['shift']);
        $this->assertTrue((bool) $member2->fresh()->is_active);
    }

    /** #10: Account deletion reassigns owner_id to co-owner, clears member PIN, and blocks open shifts */
    public function test_account_deletion_reassigns_owner_clears_member_pin_and_blocks_open_shift(): void
    {
        $coOwner = User::create([
            'name' => 'Co Owner',
            'email' => 'coowner@test.com',
            'password' => Hash::make('secret123'),
            'role' => 'owner',
            'is_active' => true,
        ]);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $coOwner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // Open shift blocks deletion
        $shift = $this->openShift($this->branchA, $this->owner);
        $this->from('/account-deletion')->post('/account-deletion', [
            'email' => $this->owner->email,
            'password' => 'password123',
        ])->assertSessionHasErrors('ownership');
        $this->assertTrue((bool) $this->owner->fresh()->is_active);

        // Close shift -> deletion succeeds, transfers businesses.owner_id to coOwner, and wipes member PIN
        $shift->update(['status' => 'closed', 'closed_at' => Carbon::now()]);

        $this->from('/account-deletion')->post('/account-deletion', [
            'email' => $this->owner->email,
            'password' => 'password123',
        ])->assertSessionHas('deletion_success');

        $this->assertSame($coOwner->id, $this->business->fresh()->owner_id);
        $this->assertNull($this->ownerMember->fresh()->manager_override_pin);
    }

    /** #11 & #16: Pending/failed payments do not count as paid, and late-pickup cron skips future bookings */
    public function test_paid_amount_excludes_pending_payments_and_late_pickup_cron_expires_correctly(): void
    {
        $futureBooking = Booking::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-FUTURE-01',
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'asset_model_id' => $this->iphoneModel->id,
            'start_at' => Carbon::now()->addDays(2),
            'end_at' => Carbon::now()->addDays(3),
            'duration_hours' => 24,
            'status' => 'booked',
            'total_bill' => 150000,
            'payment_status' => 'unpaid',
        ]);

        $unpaidLateBooking = Booking::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-PEND-LATE',
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'asset_model_id' => $this->iphoneModel->id,
            'start_at' => Carbon::now()->subHours(3),
            'end_at' => Carbon::now()->addHours(20),
            'grace_expires_at' => Carbon::now()->subHours(2),
            'duration_hours' => 23,
            'status' => 'booked',
            'total_bill' => 150000,
            'payment_status' => 'unpaid',
        ]);

        PaymentTransaction::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'transaction_code' => 'TX-PEND-1',
            'receipt_number' => 'REC-PEND-1',
            'booking_id' => $unpaidLateBooking->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->staffA->id,
            'type' => 'dp',
            'status' => 'pending',
            'direction' => 'inflow',
            'amount' => 50000,
            'transacted_at' => Carbon::now()->subHours(3),
        ]);

        $this->assertEquals(0.0, $unpaidLateBooking->fresh('payments')->paid_amount);

        $this->artisan('bookings:process-late-pickups')->assertExitCode(0);

        $this->assertSame('booked', $futureBooking->fresh()->status);
        $this->assertSame('no_show', $unpaidLateBooking->fresh()->status);
    }

    /** #12: Bulk import enforces 500-unit aggregate cap and idempotency replay */
    public function test_bulk_import_caps_total_units_and_replays_idempotently(): void
    {
        $tooManyItems = [];
        for ($i = 0; $i < 3; $i++) {
            $tooManyItems[] = ['model_name' => "Model {$i}", 'quantity' => 200];
        }

        $this->authAs($this->owner, $this->business->id, $this->branchA->id)
            ->postJson('/api/v1/inventory/bulk-import', [
                'branch_id' => $this->branchA->id,
                'items' => $tooManyItems,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        $key = 'bulk-idem-key-1';
        $payload = [
            'branch_id' => $this->branchA->id,
            'items' => [['model_name' => 'iPhone 15', 'quantity' => 2, 'daily_rate' => 150000]],
        ];

        $first = $this->authAs($this->owner, $this->business->id, $this->branchA->id)
            ->withHeader('X-Idempotency-Key', $key)
            ->postJson('/api/v1/inventory/bulk-import', $payload);
        $first->assertCreated();

        $replay = $this->authAs($this->owner, $this->business->id, $this->branchA->id)
            ->withHeader('X-Idempotency-Key', $key)
            ->postJson('/api/v1/inventory/bulk-import', $payload);
        $replay->assertOk()->assertHeader('X-Idempotent-Replay', 'true');

        $this->assertSame(2, Asset::withoutGlobalScopes()->where('business_id', $this->business->id)->count());
    }

    /** #13: Transfer rejects booked unit, and check-in marks add-on assets rented */
    public function test_transfer_blocks_booked_unit_and_check_in_marks_addon_rented(): void
    {
        $primaryAsset = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->iphoneModel->id,
            'asset_code' => 'IPH-CHK-01',
            'status' => 'ready',
        ]);
        $addonAsset = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'model_id' => $this->addonModel->id,
            'asset_code' => 'PWB-CHK-01',
            'status' => 'ready',
        ]);

        $booking = Booking::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'booking_code' => 'BK-CHK-01',
            'customer_id' => $this->customer->id,
            'created_by' => $this->staffA->id,
            'asset_model_id' => $this->iphoneModel->id,
            'asset_unit_id' => $primaryAsset->id,
            'start_at' => Carbon::now()->addHours(2),
            'end_at' => Carbon::now()->addHours(26),
            'duration_hours' => 24,
            'status' => 'booked',
            'total_bill' => 170000,
            'payment_status' => 'paid',
        ]);
        BookingItem::create([
            'booking_id' => $booking->id,
            'asset_id' => $primaryAsset->id,
            'asset_model_id' => $this->iphoneModel->id,
            'item_type' => 'primary',
            'unit_price' => 150000,
            'status' => 'active',
        ]);
        BookingItem::create([
            'booking_id' => $booking->id,
            'asset_id' => $addonAsset->id,
            'asset_model_id' => $this->addonModel->id,
            'item_type' => 'addon',
            'unit_price' => 20000,
            'status' => 'active',
        ]);

        // Transfer of booked unit must be rejected 422
        $this->authAs($this->owner, $this->business->id, $this->branchA->id)
            ->postJson('/api/v1/transfers', [
                'asset_id' => $primaryAsset->id,
                'to_affiliate_id' => $this->branchB->id,
                'recipient_id' => $this->staffB->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['asset_id']);

        // Check-in must flip BOTH primary and add-on assets to rented
        $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
            ->postJson("/api/v1/bookings/{$booking->id}/check-in", [
                'asset_unit_id' => $primaryAsset->id,
            ])
            ->assertOk();

        $this->assertSame('rented', $primaryAsset->fresh()->status);
        $this->assertSame('rented', $addonAsset->fresh()->status);
    }

    /** #14: Overnight shift becomes closing_overdue past closing+grace, and expense store is idempotent */
    public function test_overnight_shift_reports_closing_overdue_and_expense_replays_idempotently(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 07:30:00', 'Asia/Jakarta'));
        try {
            $this->openShift(
                $this->branchA,
                $this->staffA,
                Carbon::parse('2026-12-12 22:05:00', 'Asia/Jakarta')->utc()
            );

            $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
                ->getJson('/api/v1/cashier/shift/schedule')
                ->assertOk()
                ->assertJsonPath('data.operational_state', 'closing_overdue');

            $key = 'expense-idem-key-1';
            $payload = [
                'branch_id' => $this->branchA->id,
                'title' => 'Beli Kertas Struk',
                'amount' => 25000,
                'category' => 'supplies',
                'payment_source' => 'cash_drawer',
            ];

            $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
                ->withHeader('X-Idempotency-Key', $key)
                ->postJson('/api/v1/cashier/expenses', $payload)
                ->assertCreated();

            $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
                ->withHeader('X-Idempotency-Key', $key)
                ->postJson('/api/v1/cashier/expenses', $payload)
                ->assertOk()
                ->assertHeader('X-Idempotent-Replay', 'true');

            $this->assertSame(1, BranchExpense::withoutGlobalScopes()->where('business_id', $this->business->id)->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    /** #15: extendGrace stores UTC and overdue dedup uses business timezone */
    public function test_extend_grace_converts_offset_to_utc_and_overdue_dedup_uses_business_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 06:45:00', 'Asia/Jakarta'));
        try {
            $booking = Booking::create([
                'business_id' => $this->business->id,
                'affiliate_id' => $this->branchA->id,
                'booking_code' => 'BK-TZ-01',
                'customer_id' => $this->customer->id,
                'created_by' => $this->staffA->id,
                'asset_model_id' => $this->iphoneModel->id,
                'start_at' => Carbon::parse('2026-12-13 08:00:00', 'Asia/Jakarta')->utc(),
                'end_at' => Carbon::parse('2026-12-14 08:00:00', 'Asia/Jakarta')->utc(),
                'duration_hours' => 24,
                'status' => 'booked',
                'total_bill' => 150000,
                'payment_status' => 'unpaid',
            ]);

            $this->authAs($this->staffA, $this->business->id, $this->branchA->id)
                ->postJson("/api/v1/bookings/{$booking->id}/extend-grace", [
                    'grace_extended_until' => '2026-12-13T18:00:00+07:00',
                ])
                ->assertOk();

            $this->assertSame(
                '2026-12-13 11:00:00',
                $booking->fresh()->grace_extended_until->utc()->format('Y-m-d H:i:s')
            );

            // Overdue dedup at 06:45 WIB (23:45 UTC Dec 12) vs 07:05 WIB (00:05 UTC Dec 13) must share 2026-12-13 key
            $notifService = app(NotificationService::class);
            $notifService->notifyRentalOverdue($booking, 2);

            Carbon::setTestNow(Carbon::parse('2026-12-13 07:05:00', 'Asia/Jakarta'));
            $notifService->notifyRentalOverdue($booking, 2);

            $count = TenantNotification::where('type', 'rental.overdue')
                ->where('user_id', $this->owner->id)
                ->count();
            $this->assertSame(1, $count);
        } finally {
            Carbon::setTestNow();
        }
    }

    /** #17 & #20: Notification returns affiliate for modern user, membership resource avoids per-branch queries, and backfill requires confirmation */
    public function test_notifications_return_affiliate_membership_avoids_branch_requery_and_backfill_aborts(): void
    {
        TenantNotification::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branchA->id,
            'user_id' => $this->staffA->id,
            'category' => 'rental',
            'type' => 'rental.overdue',
            'title' => 'Test Alert',
            'body' => 'Body',
        ]);

        // Modern user (users.affiliate_id is null) must still see non-null affiliate metadata
        $this->assertNull($this->staffA->affiliate_id);
        $this->authAs($this->staffA, $this->business->id)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.data.0.affiliate.id', $this->branchA->id)
            ->assertJsonPath('data.data.0.affiliate.name', 'Cabang A');

        // BusinessMembershipResource::forUser should not re-query affiliates table per branch
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = BusinessMembershipResource::forUser($this->owner);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $affiliateQueries = array_filter($queries, fn ($q) => str_contains($q['query'], 'from "affiliates"'));
        $this->assertCount(1, $affiliateQueries);
        $this->assertCount(2, $result->first()['branches']);

        // #20: BackfillLegacyTenancyCommand refuses when confirmation is declined
        $this->artisan('tenancy:backfill-legacy')
            ->expectsConfirmation('This backfills ALL users into rentcore-network. Continue?', 'no')
            ->assertExitCode(1);
    }
}
