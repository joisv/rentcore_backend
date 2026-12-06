<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\AuditLog;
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
use App\Models\User;
use App\Models\Voucher;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityPrivilegeHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const TINY_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/l1z6WQAAAABJRU5ErkJggg==';

    protected User $ownerA;
    protected User $ownerB;
    protected User $adminA1;
    protected User $staffA1;
    protected Business $businessA;
    protected Business $businessB;
    protected Affiliate $branchA1;
    protected Affiliate $branchA2;
    protected Affiliate $branchB1;
    protected Affiliate $branchB2;
    protected BusinessMember $ownerAMember;
    protected BusinessMember $ownerBMember;
    protected BusinessMember $adminA1Member;
    protected BusinessMember $staffA1Member;
    protected PaymentMethod $cashMethod;
    protected AssetCategory $categoryA;
    protected AssetModel $modelA;
    protected Asset $assetA1;
    protected Customer $customerA;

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

        $this->ownerA = User::create([
            'name' => 'Owner A',
            'email' => 'owner.a@sec.test',
            'password' => Hash::make('password'),
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->ownerB = User::create([
            'name' => 'Owner B',
            'email' => 'owner.b@sec.test',
            'password' => Hash::make('password'),
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->businessA = Business::create([
            'name' => 'Rental A',
            'slug' => 'rental-a-sec',
            'owner_id' => $this->ownerA->id,
            'shift_enforcement_enabled' => true,
            'branch_unit_registration_policy' => 'self_service',
            'is_active' => true,
        ]);

        $this->businessB = Business::create([
            'name' => 'Rental B',
            'slug' => 'rental-b-sec',
            'owner_id' => $this->ownerB->id,
            'shift_enforcement_enabled' => true,
            'branch_unit_registration_policy' => 'self_service',
            'is_active' => true,
        ]);

        $this->branchA1 = Affiliate::create([
            'business_id' => $this->businessA->id,
            'code' => 'A1',
            'name' => 'Cabang A1',
            'slug' => 'cabang-a1-sec',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->branchA2 = Affiliate::create([
            'business_id' => $this->businessA->id,
            'code' => 'A2',
            'name' => 'Cabang A2',
            'slug' => 'cabang-a2-sec',
            'is_central' => false,
            'is_active' => true,
        ]);

        $this->branchB1 = Affiliate::create([
            'business_id' => $this->businessB->id,
            'code' => 'B1',
            'name' => 'Cabang B1',
            'slug' => 'cabang-b1-sec',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->branchB2 = Affiliate::create([
            'business_id' => $this->businessB->id,
            'code' => 'B2',
            'name' => 'Cabang B2',
            'slug' => 'cabang-b2-sec',
            'is_central' => false,
            'is_active' => true,
        ]);

        $this->ownerAMember = BusinessMember::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->ownerA->id,
            'role' => 'owner',
            'manager_override_pin' => Hash::make('111111'),
            'is_active' => true,
        ]);

        $this->ownerBMember = BusinessMember::create([
            'business_id' => $this->businessB->id,
            'user_id' => $this->ownerB->id,
            'role' => 'owner',
            'manager_override_pin' => Hash::make('222222'),
            'is_active' => true,
        ]);

        $this->adminA1 = User::create([
            'name' => 'Admin A1',
            'email' => 'admin.a1@sec.test',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'affiliate_id' => null,
            'is_active' => true,
        ]);

        $this->adminA1Member = BusinessMember::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->adminA1->id,
            'role' => 'admin',
            'manager_override_pin' => Hash::make('333333'),
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $this->adminA1Member->id,
            'affiliate_id' => $this->branchA1->id,
        ]);

        $this->staffA1 = User::create([
            'name' => 'Staff A1',
            'email' => 'staff.a1@sec.test',
            'password' => Hash::make('password'),
            'role' => 'staff',
            'affiliate_id' => $this->branchA1->id,
            'is_active' => true,
        ]);

        $this->staffA1Member = BusinessMember::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->staffA1->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $this->staffA1Member->id,
            'affiliate_id' => $this->branchA1->id,
        ]);

        $this->categoryA = AssetCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Smartphones',
            'slug' => 'smartphones-sec',
            'is_active' => true,
        ]);

        $this->modelA = AssetModel::create([
            'business_id' => $this->businessA->id,
            'category_id' => $this->categoryA->id,
            'brand' => 'Apple',
            'name' => 'iPhone 15 Pro',
            'slug' => 'iphone-15-pro-sec',
            'is_active' => true,
        ]);

        PricingTier::create([
            'model_id' => $this->modelA->id,
            'duration_unit' => 'day',
            'duration_value' => 1,
            'duration_hours' => 24,
            'price' => 250000,
            'extension_hourly_rate' => 25000,
            'is_active' => true,
        ]);

        $this->assetA1 = Asset::create([
            'business_id' => $this->businessA->id,
            'affiliate_id' => $this->branchA1->id,
            'model_id' => $this->modelA->id,
            'asset_code' => 'SEC-IP15-01',
            'status' => 'ready',
        ]);

        $this->customerA = Customer::create([
            'business_id' => $this->businessA->id,
            'name' => 'Pelanggan Sec',
            'phone' => '081200009999',
        ]);
    }

    protected function headersFor(User $user, int $businessId, ?int $branchId = null): array
    {
        auth()->forgetGuards();
        $token = $user->createToken('sec-test')->plainTextToken;
        $headers = [
            'Authorization' => "Bearer {$token}",
            'X-Business-Id' => (string) $businessId,
        ];
        if ($branchId !== null) {
            $headers['X-Branch-Id'] = (string) $branchId;
        }
        return $headers;
    }

    public function test_qris_and_customer_id_uploads_reject_php_html_and_serve_private_images_safely(): void
    {
        $ownerHeaders = $this->headersFor($this->ownerA, $this->businessA->id, $this->branchA1->id);
        $validQrisBytes = file_get_contents(base_path('tests/Fixtures/sample_qris.png'));

        // #1a: PHP extension in base64 QRIS must be rejected with 422 and never written to public disk
        $this->withHeaders($ownerHeaders)
            ->postJson('/api/v1/payment-settings', [
                'branch_id' => $this->branchA1->id,
                'qris_image_base64' => 'data:image/php;base64,' . base64_encode($validQrisBytes),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['qris_image_base64']);

        $this->assertEmpty(Storage::disk('public')->allFiles());

        // #1b: Valid base64 QRIS PNG is stored strictly on private local disk and served with nosniff + inline
        $uploadResp = $this->withHeaders($ownerHeaders)
            ->postJson('/api/v1/payment-settings', [
                'branch_id' => $this->branchA1->id,
                'qris_image_base64' => 'data:image/png;base64,' . base64_encode($validQrisBytes),
            ])
            ->assertOk();

        $storedPath = $uploadResp->json('data.config.qris_image_path');
        $this->assertNotEmpty($storedPath);
        Storage::disk('local')->assertExists($storedPath);
        Storage::disk('public')->assertMissing($storedPath);

        $streamResp = $this->withHeaders($ownerHeaders)
            ->get("/api/v1/payment-settings/qris-image?business_id={$this->businessA->id}&branch_id={$this->branchA1->id}");
        $streamResp->assertOk();
        $this->assertSame('image/png', $streamResp->headers->get('Content-Type'));
        $this->assertSame('nosniff', $streamResp->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('inline', (string) $streamResp->headers->get('Content-Disposition'));

        // #1c: Customer ID rejects HTML file, HTML base64, and disguised non-image bytes
        $staffHeaders = $this->headersFor($this->staffA1, $this->businessA->id, $this->branchA1->id);

        $this->withHeaders($staffHeaders)
            ->postJson("/api/v1/customers/{$this->customerA->id}/identity-document", [
                'photo' => 'data:image/html;base64,' . base64_encode('<script>alert(1)</script>'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        $this->withHeaders($staffHeaders)
            ->postJson("/api/v1/customers/{$this->customerA->id}/identity-document", [
                'photo' => 'data:image/png;base64,' . base64_encode('<html>not a png</html>'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        $evilFile = UploadedFile::fake()->createWithContent('evil.html', '<script>alert(1)</script>');
        $this->withHeaders($staffHeaders)
            ->post("/api/v1/customers/{$this->customerA->id}/identity-document", [
                'photo' => $evilFile,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        // #1d: Valid PNG ID photo uploads to local disk and streams with strict image headers
        $idUpload = $this->withHeaders($staffHeaders)
            ->postJson("/api/v1/customers/{$this->customerA->id}/identity-document", [
                'photo' => 'data:image/png;base64,' . self::TINY_PNG_BASE64,
            ])
            ->assertOk();

        $idPath = $idUpload->json('data.file_path');
        Storage::disk('local')->assertExists($idPath);

        $idStream = $this->withHeaders($staffHeaders)
            ->get("/api/v1/customers/{$this->customerA->id}/identity-document");
        $idStream->assertOk();
        $this->assertSame('image/png', $idStream->headers->get('Content-Type'));
        $this->assertSame('nosniff', $idStream->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('inline', (string) $idStream->headers->get('Content-Disposition'));
    }

    public function test_branch_restricted_admin_cannot_self_promote_or_mutate_team_and_admin_cannot_be_left_branchless(): void
    {
        $adminHeaders = $this->headersFor($this->adminA1, $this->businessA->id, $this->branchA1->id);

        // #2a: Branch-restricted admin cannot remove their own branch assignment
        $this->withHeaders($adminHeaders)
            ->deleteJson("/api/v1/businesses/{$this->businessA->id}/members/{$this->adminA1Member->id}/branches/{$this->branchA1->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        // #2b: Branch-restricted admin cannot reassign, add, change role, or remove members
        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/businesses/{$this->businessA->id}/members/{$this->adminA1Member->id}/reassign-branch", [
                'to_branch_id' => $this->branchA2->id,
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        $this->withHeaders($adminHeaders)
            ->postJson("/api/v1/businesses/{$this->businessA->id}/members", [
                'email' => 'accomplice@sec.test',
                'role' => 'admin',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        $this->withHeaders($adminHeaders)
            ->putJson("/api/v1/businesses/{$this->businessA->id}/members/{$this->staffA1Member->id}", [
                'role' => 'admin',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        $this->withHeaders($adminHeaders)
            ->deleteJson("/api/v1/businesses/{$this->businessA->id}/members/{$this->staffA1Member->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', 'BRANCH_ACCESS_DENIED');

        // #2c: Even Owner cannot strip a branch-assigned admin down to zero branch rows (would escalate them)
        $ownerHeaders = $this->headersFor($this->ownerA, $this->businessA->id, $this->branchA1->id);
        $this->withHeaders($ownerHeaders)
            ->deleteJson("/api/v1/businesses/{$this->businessA->id}/members/{$this->adminA1Member->id}/branches/{$this->branchA1->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'ADMIN_BRANCH_REQUIRED');

        $this->assertDatabaseHas('branch_members', [
            'business_member_id' => $this->adminA1Member->id,
            'affiliate_id' => $this->branchA1->id,
        ]);
    }

    public function test_url_business_id_mismatch_with_header_is_rejected_and_audit_uses_verified_business(): void
    {
        // Owner A is also a branch-restricted Admin in Business B (Branch B1 only)
        $dualMember = BusinessMember::create([
            'business_id' => $this->businessB->id,
            'user_id' => $this->ownerA->id,
            'role' => 'admin',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $dualMember->id,
            'affiliate_id' => $this->branchB1->id,
        ]);

        // Sending URL /businesses/{B}/... with X-Business-Id: {A} must fail with 403
        $mismatchedHeaders = $this->headersFor($this->ownerA, $this->businessA->id, $this->branchA1->id);

        $this->withHeaders($mismatchedHeaders)
            ->putJson("/api/v1/businesses/{$this->businessB->id}/rental-rules", [
                'addons_enabled' => false,
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BUSINESS_CONTEXT_MISMATCH');

        $this->withHeaders($mismatchedHeaders)
            ->putJson("/api/v1/businesses/{$this->businessB->id}/branches/{$this->branchB2->id}", [
                'name' => 'Hijacked Branch',
                'code' => 'HIJ',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BUSINESS_CONTEXT_MISMATCH');

        $this->assertSame('Cabang B2', $this->branchB2->fresh()->name);
        $this->assertSame(0, AuditLog::where('business_id', $this->businessA->id)->where('action', 'business.rental_rules_updated')->count());

        // Matching header + URL succeeds for Owner B and logs audit explicitly under Business B
        $ownerBHeaders = $this->headersFor($this->ownerB, $this->businessB->id, $this->branchB1->id);
        $this->withHeaders($ownerBHeaders)
            ->putJson("/api/v1/businesses/{$this->businessB->id}/rental-rules", [
                'addons_enabled' => false,
            ])
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'business_id' => $this->businessB->id,
            'action' => 'business.rental_rules_updated',
        ]);
    }

    public function test_removed_staff_loses_all_tenant_access_including_legacy_affiliate_fallback(): void
    {
        $ownerHeaders = $this->headersFor($this->ownerA, $this->businessA->id, $this->branchA1->id);

        $this->withHeaders($ownerHeaders)
            ->deleteJson("/api/v1/businesses/{$this->businessA->id}/members/{$this->staffA1Member->id}")
            ->assertOk();

        $freshMember = $this->staffA1Member->fresh();
        $this->assertFalse((bool) $freshMember->is_active);
        $this->assertNotNull($freshMember->left_at);
        $this->assertNull($this->staffA1->fresh()->affiliate_id);

        // Removed staff is blocked immediately
        $staffHeaders = $this->headersFor($this->staffA1, $this->businessA->id, $this->branchA1->id);
        $this->withHeaders($staffHeaders)
            ->getJson('/api/v1/customers')
            ->assertStatus(403)
            ->assertJsonPath('code', 'BUSINESS_ACCESS_DENIED');

        // Even if legacy users.affiliate_id still points to branchA1, inactive BusinessMember blocks fallback
        $this->staffA1->update(['affiliate_id' => $this->branchA1->id]);
        $this->withHeaders($this->headersFor($this->staffA1->fresh(), $this->businessA->id, $this->branchA1->id))
            ->getJson('/api/v1/customers')
            ->assertStatus(403)
            ->assertJsonPath('code', 'BUSINESS_ACCESS_DENIED');
    }

    public function test_bulk_import_blocks_staff_catalog_mutations_and_cross_tenant_image_deletion(): void
    {
        $staffHeaders = $this->headersFor($this->staffA1, $this->businessA->id, $this->branchA1->id);

        // #5a: Staff cannot overwrite existing PricingTier prices via bulkImport
        $this->withHeaders($staffHeaders)
            ->postJson('/api/v1/inventory/bulk-import', [
                'branch_id' => $this->branchA1->id,
                'items' => [
                    [
                        'model_name' => 'iPhone 15 Pro',
                        'quantity' => 1,
                        'tiers' => [
                            ['duration_hours' => 24, 'price' => 1000],
                        ],
                    ],
                ],
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'CATALOG_MANAGEMENT_FORBIDDEN');

        $this->assertSame(
            250000.0,
            (float) PricingTier::where('model_id', $this->modelA->id)->where('duration_hours', 24)->value('price')
        );

        // #5b: Staff cannot create new catalog models/categories via bulkImport
        $this->withHeaders($staffHeaders)
            ->postJson('/api/v1/inventory/bulk-import', [
                'branch_id' => $this->branchA1->id,
                'items' => [
                    [
                        'model_name' => 'Unauthorized New Camera',
                        'daily_rate' => 100000,
                        'quantity' => 1,
                    ],
                ],
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'CATALOG_MANAGEMENT_FORBIDDEN');

        // #5c: Owner cannot inject unowned/cross-tenant image_url paths (e.g., Tenant B's QRIS or model image)
        Storage::disk('public')->put('qris/tenant_b_qris.png', 'qris-bytes');
        Storage::disk('public')->put('models/tenant_b_model.jpg', 'model-bytes');

        $ownerHeaders = $this->headersFor($this->ownerA, $this->businessA->id, $this->branchA1->id);
        $this->withHeaders($ownerHeaders)
            ->postJson('/api/v1/inventory/bulk-import', [
                'branch_id' => $this->branchA1->id,
                'items' => [
                    [
                        'model_name' => 'Cross Tenant Image Attempt',
                        'daily_rate' => 100000,
                        'image_url' => '/storage/qris/tenant_b_qris.png',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.image_url']);

        $this->withHeaders($ownerHeaders)
            ->postJson('/api/v1/inventory/bulk-import', [
                'branch_id' => $this->branchA1->id,
                'items' => [
                    [
                        'model_name' => 'Cross Tenant Model Attempt',
                        'daily_rate' => 100000,
                        'image_url' => '/storage/models/tenant_b_model.jpg',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.image_url']);

        // #5d: ProductController::update(remove_image) never deletes non-models paths
        $this->modelA->update(['image_path' => 'qris/tenant_b_qris.png']);
        $this->withHeaders($ownerHeaders)
            ->putJson("/api/v1/products/{$this->modelA->id}", [
                'remove_image' => true,
            ])
            ->assertOk();

        Storage::disk('public')->assertExists('qris/tenant_b_qris.png');
    }

    public function test_unverified_google_email_cannot_link_invited_account_and_manager_pins_are_business_scoped(): void
    {
        // #6a: Invited staff without password cannot be hijacked by unverified Google token
        $invited = User::create([
            'name' => 'Invited Staff',
            'email' => 'invited.staff@customdomain.test',
            'password' => null,
            'role' => 'staff',
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/auth/google', [
            'id_token' => 'dev_token_unverified',
            'email' => 'invited.staff@customdomain.test',
            'email_verified' => false,
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'GOOGLE_EMAIL_NOT_VERIFIED');

        $this->assertNull($invited->fresh()->google_id);

        // #6b: Business B setting/revoking a PIN for Owner A (who is staff in Business B) never touches Business A's PIN
        $ownerAInB = BusinessMember::create([
            'business_id' => $this->businessB->id,
            'user_id' => $this->ownerA->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $ownerAInB->id,
            'affiliate_id' => $this->branchB1->id,
        ]);

        $ownerBHeaders = $this->headersFor($this->ownerB, $this->businessB->id, $this->branchB1->id);

        $this->withHeaders($ownerBHeaders)
            ->putJson("/api/v1/businesses/{$this->businessB->id}/members/{$ownerAInB->id}/pin", [
                'pin' => '654321',
                'branch_id' => $this->branchB1->id,
            ])
            ->assertOk();

        $this->assertTrue(Hash::check('654321', $ownerAInB->fresh()->manager_override_pin));
        $this->assertTrue(Hash::check('111111', $this->ownerAMember->fresh()->manager_override_pin));

        // Revoking PIN in Business B must not revoke Owner A's PIN in Business A
        $this->withHeaders($ownerBHeaders)
            ->deleteJson("/api/v1/businesses/{$this->businessB->id}/members/{$ownerAInB->id}/pin")
            ->assertOk();

        $this->assertNull($ownerAInB->fresh()->manager_override_pin);
        $this->assertTrue(Hash::check('111111', $this->ownerAMember->fresh()->manager_override_pin));
    }

    public function test_pin_bypasses_are_closed_for_voucher_extension_cancel_refund_and_unblacklist(): void
    {
        CashDrawerShift::create([
            'business_id' => $this->businessA->id,
            'branch_id' => $this->branchA1->id,
            'shift_number' => 'SHF-SEC-A1',
            'opened_by' => $this->staffA1->id,
            'opened_at' => Carbon::now()->subHour(),
            'opening_cash_float' => 500000,
            'status' => 'open',
        ]);

        CashDrawerShift::create([
            'business_id' => $this->businessB->id,
            'branch_id' => $this->branchB1->id,
            'shift_number' => 'SHF-SEC-B1',
            'opened_by' => $this->ownerB->id,
            'opened_at' => Carbon::now()->subHour(),
            'opening_cash_float' => 500000,
            'status' => 'open',
        ]);

        // #7a: Voucher does not bypass Manager PIN on extension_subtotal override in adjustDuration
        $bookingA = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->businessA->id,
            'affiliate_id' => $this->branchA1->id,
            'customer_id' => $this->customerA->id,
            'created_by' => $this->staffA1->id,
            'booking_code' => 'BK-SEC-ADJ-01',
            'asset_model_id' => $this->modelA->id,
            'asset_unit_id' => $this->assetA1->id,
            'start_at' => Carbon::now()->subHours(2),
            'end_at' => Carbon::now()->addHours(22),
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'primary_subtotal' => 250000,
            'subtotal_amount' => 250000,
            'total_bill' => 250000,
            'remaining_balance' => 0,
            'status' => 'rented',
            'payment_status' => 'paid',
        ]);
        BookingItem::create([
            'booking_id' => $bookingA->id,
            'asset_id' => $this->assetA1->id,
            'asset_model_id' => $this->modelA->id,
            'item_type' => 'primary',
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'unit_price' => 250000,
            'status' => 'active',
        ]);

        Voucher::create([
            'business_id' => $this->businessA->id,
            'affiliate_id' => $this->branchA1->id,
            'created_by' => $this->ownerA->id,
            'code' => 'PROMO10',
            'name' => 'Promo 10%',
            'type' => 'percentage',
            'discount_percentage' => 10,
            'min_transaction_amount' => 0,
            'start_at' => Carbon::now()->subDay(),
            'end_at' => Carbon::now()->addDays(7),
            'is_active' => true,
        ]);

        $staffHeaders = $this->headersFor($this->staffA1, $this->businessA->id, $this->branchA1->id);
        $this->withHeaders($staffHeaders)
            ->postJson("/api/v1/bookings/{$bookingA->id}/adjust-duration", [
                'direction' => 'increase',
                'hours_delta' => 24,
                'extension_subtotal' => 0,
                'voucher_code' => 'PROMO10',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['manager_pin']);

        // #7b: Owner of Business A working as staff in Business B cannot bypass cancel-refund PIN via users.role === 'owner'
        $ownerAAsStaffInB = BusinessMember::create([
            'business_id' => $this->businessB->id,
            'user_id' => $this->ownerA->id,
            'role' => 'staff',
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $ownerAAsStaffInB->id,
            'affiliate_id' => $this->branchB1->id,
        ]);

        $customerB = Customer::create([
            'business_id' => $this->businessB->id,
            'name' => 'Customer B',
            'phone' => '081300008888',
        ]);

        $bookingB = Booking::withoutGlobalScopes()->create([
            'business_id' => $this->businessB->id,
            'affiliate_id' => $this->branchB1->id,
            'customer_id' => $customerB->id,
            'created_by' => $this->ownerA->id,
            'booking_code' => 'BK-SEC-CAN-B1',
            'start_at' => Carbon::now()->addHours(4),
            'end_at' => Carbon::now()->addHours(28),
            'duration_unit' => 'hour',
            'duration_value' => 24,
            'duration_hours' => 24,
            'subtotal_amount' => 200000,
            'total_bill' => 200000,
            'remaining_balance' => 100000,
            'status' => 'booked',
            'payment_status' => 'partial',
        ]);
        PaymentTransaction::create([
            'business_id' => $this->businessB->id,
            'branch_id' => $this->branchB1->id,
            'booking_id' => $bookingB->id,
            'payment_method_id' => $this->cashMethod->id,
            'processed_by' => $this->ownerA->id,
            'transaction_code' => 'TX-SEC-DP-B1',
            'receipt_number' => 'REC-SEC-DP-B1',
            'type' => 'dp',
            'direction' => 'inflow',
            'status' => 'completed',
            'amount' => 100000,
            'cash_received' => 100000,
            'cash_change' => 0,
            'transacted_at' => Carbon::now(),
        ]);

        $ownerAInBHeaders = $this->headersFor($this->ownerA, $this->businessB->id, $this->branchB1->id);
        $this->withHeaders($ownerAInBHeaders)
            ->postJson("/api/v1/bookings/{$bookingB->id}/cancel", [
                'refund_dp' => true,
                'reason' => 'Coba bypass pakai role owner bisnis A',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['manager_pin']);

        // #7c: Staff cannot un-blacklist a customer with just a 5-char reason and no Manager PIN
        $this->customerA->update([
            'is_blacklisted' => true,
            'blacklist_reason' => 'Fraud',
        ]);

        $this->withHeaders($this->headersFor($this->staffA1, $this->businessA->id, $this->branchA1->id))
            ->putJson("/api/v1/customers/{$this->customerA->id}/blacklist", [
                'is_blacklisted' => false,
                'blacklist_reason' => 'cleared by staff',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['manager_pin']);

        $this->assertTrue((bool) $this->customerA->fresh()->is_blacklisted);

        // With valid Branch A1 Admin PIN, un-blacklist succeeds
        $this->withHeaders($this->headersFor($this->staffA1, $this->businessA->id, $this->branchA1->id))
            ->putJson("/api/v1/customers/{$this->customerA->id}/blacklist", [
                'is_blacklisted' => false,
                'manager_pin' => '333333',
            ])
            ->assertOk()
            ->assertJsonPath('data.is_blacklisted', false);

        $this->assertFalse((bool) $this->customerA->fresh()->is_blacklisted);
    }
}
