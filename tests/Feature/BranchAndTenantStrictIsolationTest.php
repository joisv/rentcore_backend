<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\AuditLog;
use App\Models\Booking;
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
use App\Models\User;
use App\Models\Voucher;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BranchAndTenantStrictIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected Business $bizA;
    protected Business $bizB;
    protected Affiliate $pusat;
    protected Affiliate $cabangB;
    protected Affiliate $branchForeign;

    protected User $ownerA;
    protected User $staffB;
    protected User $multiBranchStaff;
    protected User $ownerB;

    protected AssetModel $sharedModel;
    protected AssetModel $foreignNoSerialModel;
    protected Asset $pusatUnit;
    protected Asset $cabangBUnit;
    protected Customer $customerA;
    protected PaymentMethod $cashMethod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cashMethod = PaymentMethod::firstOrCreate(
            ['code' => 'CASH'],
            ['name' => 'Tunai', 'is_active' => true]
        );

        $this->ownerA = User::create([
            'name' => 'Owner A',
            'email' => 'owner.strict.a@test.com',
            'password' => Hash::make('secret123'),
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->bizA = Business::create([
            'name' => 'Strict Rental A',
            'slug' => 'strict-rental-a',
            'owner_id' => $this->ownerA->id,
            'is_active' => true,
        ]);

        $this->pusat = Affiliate::create([
            'business_id' => $this->bizA->id,
            'code' => 'PST',
            'name' => 'Cabang Pusat',
            'slug' => 'strict-pusat',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->cabangB = Affiliate::create([
            'business_id' => $this->bizA->id,
            'code' => 'CBB',
            'name' => 'Cabang B',
            'slug' => 'strict-cabang-b',
            'is_central' => false,
            'is_active' => true,
        ]);

        $this->ownerA->update(['affiliate_id' => $this->pusat->id]);

        BusinessMember::create([
            'business_id' => $this->bizA->id,
            'user_id' => $this->ownerA->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->staffB = User::create([
            'name' => 'Staff Cabang B',
            'email' => 'staff.strict.b@test.com',
            'password' => Hash::make('secret123'),
            'role' => 'staff',
            'affiliate_id' => $this->cabangB->id,
            'is_active' => true,
        ]);
        $staffBMember = BusinessMember::create([
            'business_id' => $this->bizA->id,
            'user_id' => $this->staffB->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $staffBMember->id,
            'affiliate_id' => $this->cabangB->id,
        ]);

        $this->multiBranchStaff = User::create([
            'name' => 'Multi Branch Staff',
            'email' => 'staff.multi@test.com',
            'password' => Hash::make('secret123'),
            'role' => 'staff',
            'is_active' => true,
        ]);
        $multiMember = BusinessMember::create([
            'business_id' => $this->bizA->id,
            'user_id' => $this->multiBranchStaff->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create(['business_member_id' => $multiMember->id, 'affiliate_id' => $this->pusat->id]);
        BranchMember::create(['business_member_id' => $multiMember->id, 'affiliate_id' => $this->cabangB->id]);

        $catA = AssetCategory::create([
            'business_id' => $this->bizA->id,
            'name' => 'Smartphones',
            'slug' => 'strict-smartphones',
            'is_active' => true,
        ]);

        $this->sharedModel = AssetModel::create([
            'business_id' => $this->bizA->id,
            'category_id' => $catA->id,
            'brand' => 'Apple',
            'name' => 'iPhone 15 Pro',
            'slug' => 'strict-iphone-15-pro',
            'has_serial_number' => true,
            'is_active' => true,
        ]);
        PricingTier::create([
            'model_id' => $this->sharedModel->id,
            'duration_unit' => 'day',
            'duration_value' => 1,
            'duration_hours' => 24,
            'price' => 250000,
            'is_active' => true,
        ]);

        $this->pusatUnit = Asset::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->pusat->id,
            'model_id' => $this->sharedModel->id,
            'asset_code' => 'PST-IP15-01',
            'serial_number' => 'SN-PST-1501',
            'status' => 'ready',
        ]);

        $this->cabangBUnit = Asset::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->cabangB->id,
            'model_id' => $this->sharedModel->id,
            'asset_code' => 'CBB-IP15-01',
            'serial_number' => 'SN-CBB-1501',
            'status' => 'ready',
        ]);

        $this->customerA = Customer::create([
            'business_id' => $this->bizA->id,
            'name' => 'Customer Strict',
            'phone' => '081200011122',
        ]);

        // Foreign Business B
        $this->ownerB = User::create([
            'name' => 'Owner B',
            'email' => 'owner.strict.b@test.com',
            'password' => Hash::make('secret123'),
            'role' => 'owner',
            'is_active' => true,
        ]);
        $this->bizB = Business::create([
            'name' => 'Foreign Rental B',
            'slug' => 'foreign-rental-b-strict',
            'owner_id' => $this->ownerB->id,
            'is_active' => true,
        ]);
        $this->branchForeign = Affiliate::create([
            'business_id' => $this->bizB->id,
            'code' => 'FRG',
            'name' => 'Cabang Foreign',
            'slug' => 'strict-foreign',
            'is_central' => true,
            'is_active' => true,
        ]);
        BusinessMember::create([
            'business_id' => $this->bizB->id,
            'user_id' => $this->ownerB->id,
            'role' => 'owner',
            'is_active' => true,
        ]);
        $catB = AssetCategory::create([
            'business_id' => $this->bizB->id,
            'name' => 'Accessories B',
            'slug' => 'strict-accessories-b',
            'is_active' => true,
        ]);
        $this->foreignNoSerialModel = AssetModel::create([
            'business_id' => $this->bizB->id,
            'category_id' => $catB->id,
            'brand' => 'Anker',
            'name' => 'Cable Foreign',
            'slug' => 'strict-cable-foreign',
            'has_serial_number' => false,
            'is_active' => true,
        ]);
    }

    protected function asUser(User $user, int $businessId, ?int $branchId = null)
    {
        $this->flushHeaders();
        auth()->forgetGuards();
        app()->forgetInstance(TenantContext::class);

        $headers = [
            'Authorization' => 'Bearer ' . $user->createToken('strict')->plainTextToken,
            'X-Business-Id' => (string) $businessId,
        ];
        if ($branchId !== null) {
            $headers['X-Branch-Id'] = (string) $branchId;
        }

        return $this->withHeaders($headers);
    }

    public function test_owner_multi_branch_reads_fail_closed_without_branch_and_never_fallback_to_pusat(): void
    {
        // Omitting X-Branch-Id and all_branches=1 on a multi-branch business MUST fail closed with 422
        $this->asUser($this->ownerA, $this->bizA->id)
            ->getJson('/api/v1/assets')
            ->assertStatus(422)
            ->assertJsonPath('code', 'BRANCH_REQUIRED');

        $this->asUser($this->ownerA, $this->bizA->id)
            ->getJson('/api/v1/assets?search=IP15')
            ->assertStatus(422)
            ->assertJsonPath('code', 'BRANCH_REQUIRED');

        $this->asUser($this->ownerA, $this->bizA->id)
            ->getJson('/api/v1/bookings')
            ->assertStatus(422)
            ->assertJsonPath('code', 'BRANCH_REQUIRED');

        $this->asUser($this->ownerA, $this->bizA->id)
            ->getJson('/api/v1/cashier/shift/current')
            ->assertStatus(422)
            ->assertJsonPath('code', 'BRANCH_REQUIRED');

        // Explicit all_branches=1 returns consolidated Pusat + Cabang B
        $allAssets = $this->asUser($this->ownerA, $this->bizA->id)
            ->getJson('/api/v1/assets?all_branches=1&all=1')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            [$this->pusatUnit->id, $this->cabangBUnit->id],
            collect($allAssets->json('data'))->pluck('id')->all()
        );
    }

    public function test_owner_viewing_branch_b_never_sees_or_mutates_pusat_records(): void
    {
        $pusatBooking = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->pusat->id,
            'booking_code' => 'BK-PST-STRICT-1',
            'asset_model_id' => $this->sharedModel->id,
            'asset_unit_id' => $this->pusatUnit->id,
            'customer_id' => $this->customerA->id,
            'created_by' => $this->ownerA->id,
            'start_at' => Carbon::now(),
            'end_at' => Carbon::now()->addDay(),
            'duration_hours' => 24,
            'status' => 'rented',
            'subtotal_amount' => 250000,
            'total_bill' => 250000,
            'remaining_balance' => 0,
            'payment_status' => 'paid',
        ]);

        Voucher::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->pusat->id,
            'code' => 'ONLY-PUSAT',
            'name' => 'Pusat Only Promo',
            'discount_percentage' => 15,
            'min_transaction_amount' => 50000,
            'start_at' => Carbon::now()->subDay(),
            'end_at' => Carbon::now()->addMonth(),
            'created_by' => $this->ownerA->id,
            'is_active' => true,
        ]);
        Voucher::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->cabangB->id,
            'code' => 'ONLY-CBB',
            'name' => 'Cabang B Promo',
            'discount_percentage' => 10,
            'min_transaction_amount' => 50000,
            'start_at' => Carbon::now()->subDay(),
            'end_at' => Carbon::now()->addMonth(),
            'created_by' => $this->ownerA->id,
            'is_active' => true,
        ]);

        AuditLog::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->pusat->id,
            'user_id' => $this->ownerA->id,
            'action' => 'asset.created',
            'entity_type' => 'Asset',
            'entity_id' => (string) $this->pusatUnit->id,
        ]);
        AuditLog::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->cabangB->id,
            'user_id' => $this->ownerA->id,
            'action' => 'asset.created',
            'entity_type' => 'Asset',
            'entity_id' => (string) $this->cabangBUnit->id,
        ]);

        // List / search / model_id / all=1 on Cabang B must contain ONLY Cabang B unit
        foreach ([
            '/api/v1/assets',
            '/api/v1/assets?search=IP15',
            '/api/v1/assets?model_id=' . $this->sharedModel->id,
            '/api/v1/assets?all=1',
        ] as $url) {
            $res = $this->asUser($this->ownerA, $this->bizA->id, $this->cabangB->id)->getJson($url)->assertOk();
            $rows = str_contains($url, 'all=1') ? $res->json('data') : $res->json('data.data');
            $this->assertSame([$this->cabangBUnit->id], collect($rows)->pluck('id')->all(), "Failed for {$url}");
        }

        // Single-record IDs from Pusat MUST 404 when X-Branch-Id is Cabang B
        $this->asUser($this->ownerA, $this->bizA->id, $this->cabangB->id)
            ->getJson("/api/v1/assets/{$this->pusatUnit->id}")
            ->assertStatus(404);
        $this->asUser($this->ownerA, $this->bizA->id, $this->cabangB->id)
            ->putJson("/api/v1/assets/{$this->pusatUnit->id}", ['notes' => 'Should fail'])
            ->assertStatus(404);
        $this->asUser($this->ownerA, $this->bizA->id, $this->cabangB->id)
            ->deleteJson("/api/v1/assets/{$this->pusatUnit->id}")
            ->assertStatus(404);
        $this->asUser($this->ownerA, $this->bizA->id, $this->cabangB->id)
            ->getJson("/api/v1/bookings/{$pusatBooking->id}")
            ->assertStatus(404);

        // Vouchers and audit logs honor X-Branch-Id: Cabang B (no Pusat-exclusive entries)
        $vouchersRes = $this->asUser($this->ownerA, $this->bizA->id, $this->cabangB->id)
            ->getJson('/api/v1/vouchers')
            ->assertOk();
        $voucherCodes = collect($vouchersRes->json('data'))->pluck('code')->all();
        $this->assertContains('ONLY-CBB', $voucherCodes);
        $this->assertNotContains('ONLY-PUSAT', $voucherCodes);

        $auditRes = $this->asUser($this->ownerA, $this->bizA->id, $this->cabangB->id)
            ->getJson('/api/v1/audit-logs')
            ->assertOk();
        $auditBranches = collect($auditRes->json('data.data'))->pluck('affiliate_id')->unique()->all();
        $this->assertSame([$this->cabangB->id], $auditBranches);
    }

    public function test_products_and_multi_branch_staff_respect_explicit_branch_id_over_stale_pusat_header(): void
    {
        // Add a second unit to Pusat so Pusat=2 vs Cabang B=1
        Asset::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->pusat->id,
            'model_id' => $this->sharedModel->id,
            'asset_code' => 'PST-IP15-02',
            'serial_number' => 'SN-PST-1502',
            'status' => 'ready',
        ]);

        // Owner has X-Branch-Id: Pusat, requests ?branch_id=Cabang B -> MUST return Cabang B count (1) and unit
        $prodList = $this->asUser($this->ownerA, $this->bizA->id, $this->pusat->id)
            ->getJson('/api/v1/products?all=1&branch_id=' . $this->cabangB->id)
            ->assertOk();
        $entry = collect($prodList->json('data'))->firstWhere('id', $this->sharedModel->id);
        $this->assertSame(1, (int) $entry['assets_count']);
        $this->assertSame(1, (int) $entry['ready_units_count']);

        $prodShow = $this->asUser($this->ownerA, $this->bizA->id, $this->pusat->id)
            ->getJson("/api/v1/products/{$this->sharedModel->id}?branch_id={$this->cabangB->id}")
            ->assertOk();
        $this->assertSame([$this->cabangBUnit->id], collect($prodShow->json('data.assets'))->pluck('id')->all());

        // Foreign branch_id on /products MUST fail with 422 INVALID_BRANCH (never silently widen)
        $this->asUser($this->ownerA, $this->bizA->id)
            ->getJson('/api/v1/products?branch_id=' . $this->branchForeign->id)
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_BRANCH');

        // Multi-branch staff with X-Branch-Id: Pusat requesting ?branch_id=Cabang B gets Cabang B unit cleanly
        $multiRes = $this->asUser($this->multiBranchStaff, $this->bizA->id, $this->pusat->id)
            ->getJson('/api/v1/assets?all=1&branch_id=' . $this->cabangB->id)
            ->assertOk();
        $this->assertSame([$this->cabangBUnit->id], collect($multiRes->json('data'))->pluck('id')->all());
    }

    public function test_branch_staff_cannot_bypass_via_affiliate_id_or_read_other_branch_members(): void
    {
        Voucher::create([
            'business_id' => $this->bizA->id,
            'affiliate_id' => $this->pusat->id,
            'code' => 'PUSAT-VIP',
            'name' => 'Pusat VIP',
            'discount_percentage' => 25,
            'min_transaction_amount' => 50000,
            'start_at' => Carbon::now()->subDay(),
            'end_at' => Carbon::now()->addMonth(),
            'created_by' => $this->ownerA->id,
            'is_active' => true,
        ]);

        // Staff B spoofing affiliate_id=Pusat on vouchers/validate -> 403
        $this->asUser($this->staffB, $this->bizA->id, $this->cabangB->id)
            ->postJson('/api/v1/vouchers/validate', [
                'code' => 'PUSAT-VIP',
                'subtotal' => 200000,
                'affiliate_id' => $this->pusat->id,
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        // Staff B spoofing GET ?affiliate_id=Pusat -> 403
        $this->asUser($this->staffB, $this->bizA->id, $this->cabangB->id)
            ->getJson('/api/v1/assets?affiliate_id=' . $this->pusat->id)
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        // Staff B cannot read business-wide staff PII or Pusat branch via /businesses/{id}/*
        $this->asUser($this->staffB, $this->bizA->id, $this->cabangB->id)
            ->getJson("/api/v1/businesses/{$this->bizA->id}/members")
            ->assertStatus(403);

        $branchesRes = $this->asUser($this->staffB, $this->bizA->id, $this->cabangB->id)
            ->getJson("/api/v1/businesses/{$this->bizA->id}/branches")
            ->assertOk();
        $this->assertSame([$this->cabangB->id], collect($branchesRes->json('data'))->pluck('id')->all());

        $showBizRes = $this->asUser($this->staffB, $this->bizA->id, $this->cabangB->id)
            ->getJson("/api/v1/businesses/{$this->bizA->id}")
            ->assertOk();
        $this->assertSame([$this->cabangB->id], collect($showBizRes->json('data.branches'))->pluck('id')->all());
        $this->assertSame([$this->staffB->id], collect($showBizRes->json('data.members'))->pluck('user_id')->all());
    }

    public function test_cross_tenant_voucher_null_business_id_oracle_resignation_and_unbound_scope_fail_closed(): void
    {
        // 1. Voucher with business_id = NULL cannot be validated by any tenant
        Voucher::withoutGlobalScopes()->create([
            'business_id' => null,
            'code' => 'ORPHAN-50',
            'name' => 'Orphan Voucher',
            'discount_percentage' => 50,
            'min_transaction_amount' => 10000,
            'start_at' => Carbon::now()->subDay(),
            'end_at' => Carbon::now()->addMonth(),
            'created_by' => $this->ownerB->id,
            'is_active' => true,
        ]);

        $this->asUser($this->ownerA, $this->bizA->id, $this->cabangB->id)
            ->postJson('/api/v1/vouchers/validate', [
                'code' => 'ORPHAN-50',
                'subtotal' => 200000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['voucher_code']);

        // 2. AssetController::store does not leak foreign AssetModel.has_serial_number=false
        $storeRes = $this->asUser($this->ownerA, $this->bizA->id, $this->cabangB->id)
            ->postJson('/api/v1/assets', [
                'model_id' => $this->foreignNoSerialModel->id,
                'asset_code' => 'PROBE-01',
            ])
            ->assertStatus(422);
        $storeRes->assertJsonValidationErrors(['model_id', 'serial_number']);

        // 3. Resignation approveById returns 404 (not 403 oracle) for another business's request
        $foreignStaff = User::create([
            'name' => 'Foreign Staff',
            'email' => 'foreign.staff.strict@test.com',
            'password' => Hash::make('secret123'),
            'role' => 'staff',
            'is_active' => true,
        ]);
        $foreignMember = BusinessMember::create([
            'business_id' => $this->bizB->id,
            'user_id' => $foreignStaff->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        $foreignResign = StaffResignationRequest::create([
            'business_id' => $this->bizB->id,
            'business_member_id' => $foreignMember->id,
            'user_id' => $foreignStaff->id,
            'status' => 'pending',
            'reason' => 'Leaving',
        ]);

        $this->asUser($this->ownerA, $this->bizA->id, $this->cabangB->id)
            ->postJson("/api/v1/resignation-requests/{$foreignResign->id}/approve")
            ->assertStatus(404);

        // 4. Unbound TenantScope fails closed for deactivated member with stale users.affiliate_id
        //    AND isolates branch_id models (BranchExpense, PaymentTransaction) for active legacy users
        $shiftPusat = CashDrawerShift::withoutGlobalScopes()->create([
            'business_id' => $this->bizA->id,
            'branch_id' => $this->pusat->id,
            'opened_by' => $this->ownerA->id,
            'shift_number' => 'SHF-PST-UNB',
            'status' => 'open',
            'opened_at' => Carbon::now(),
            'opening_cash_float' => 100000,
        ]);
        BranchExpense::withoutGlobalScopes()->create([
            'business_id' => $this->bizA->id,
            'branch_id' => $this->pusat->id,
            'shift_id' => $shiftPusat->id,
            'expense_number' => 'EXP-PST-UNB',
            'category' => 'supplies',
            'title' => 'Pusat Expense',
            'amount' => 25000,
            'payment_source' => 'cash_drawer',
            'status' => 'disbursed',
            'requested_by' => $this->ownerA->id,
            'approved_by' => $this->ownerA->id,
            'disbursed_at' => Carbon::now(),
        ]);
        PaymentTransaction::withoutGlobalScopes()->create([
            'business_id' => $this->bizA->id,
            'branch_id' => $this->pusat->id,
            'shift_id' => $shiftPusat->id,
            'transaction_code' => 'TX-PST-UNB',
            'receipt_number' => 'REC-PST-UNB',
            'booking_id' => Booking::withoutGlobalScopes()->create([
                'business_id' => $this->bizA->id,
                'affiliate_id' => $this->pusat->id,
                'booking_code' => 'BK-PST-UNB',
                'customer_id' => $this->customerA->id,
                'created_by' => $this->ownerA->id,
                'start_at' => Carbon::now(),
                'end_at' => Carbon::now()->addDay(),
                'duration_hours' => 24,
                'status' => 'rented',
                'subtotal_amount' => 100000,
                'total_bill' => 100000,
                'payment_status' => 'paid',
            ])->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->ownerA->id,
            'type' => 'settlement',
            'status' => 'completed',
            'direction' => 'inflow',
            'amount' => 100000,
            'transacted_at' => Carbon::now(),
        ]);

        // Active staffB without TenantContext bound must see 0 Pusat expenses/transactions
        app()->forgetInstance(TenantContext::class);
        Auth::setUser($this->staffB);
        $this->assertSame(0, BranchExpense::count());
        $this->assertSame(0, PaymentTransaction::count());

        // Deactivated staffB with stale affiliate_id must see 0 rows on every TenantScope model
        BusinessMember::where('user_id', $this->staffB->id)->update(['is_active' => false]);
        app()->forgetInstance(TenantContext::class);
        Auth::setUser($this->staffB);
        $this->assertSame(0, Asset::count());
        $this->assertSame(0, Booking::count());
        $this->assertSame(0, BranchExpense::count());
        $this->assertSame(0, PaymentTransaction::count());
    }
}
