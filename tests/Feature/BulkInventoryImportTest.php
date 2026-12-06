<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\BranchMember;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\PricingTier;
use App\Models\TenantNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BulkInventoryImportTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Affiliate $branch;
    protected User $owner;
    protected User $staff;
    protected AssetCategory $category;
    protected AssetModel $existingModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::create([
            'name' => 'Owner Rental',
            'email' => 'owner.bulk@rentcore.id',
            'password' => bcrypt('password123'),
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->staff = User::create([
            'name' => 'Rina Kasir',
            'email' => 'rina.bulk@rentcore.id',
            'password' => bcrypt('password123'),
            'role' => 'staff',
            'is_active' => true,
        ]);

        $this->business = Business::create([
            'name' => 'SewaKasir Bulk Store',
            'slug' => 'sewakasir-bulk-store',
            'email' => 'owner.bulk@rentcore.id',
            'owner_id' => $this->owner->id,
            'is_active' => true,
            'branch_unit_registration_policy' => 'self_service',
        ]);

        $this->branch = Affiliate::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Pusat',
            'slug' => 'cabang-pusat',
            'code' => 'PST',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->owner->update([
            'business_id' => $this->business->id,
            'current_business_id' => $this->business->id,
            'affiliate_id' => $this->branch->id,
        ]);
        $this->staff->update([
            'business_id' => $this->business->id,
            'current_business_id' => $this->business->id,
            'affiliate_id' => $this->branch->id,
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $staffMember = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->staff->id,
            'role' => 'staff',
            'is_active' => true,
        ]);

        BranchMember::create([
            'business_member_id' => $staffMember->id,
            'affiliate_id' => $this->branch->id,
        ]);

        $this->category = AssetCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Smartphone',
            'slug' => 'smartphone',
            'is_active' => true,
        ]);

        $this->existingModel = AssetModel::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'iPhone 13 128GB',
            'slug' => 'iphone-13-128gb',
            'brand' => 'Apple',
            'is_active' => true,
        ]);

        PricingTier::create([
            'model_id' => $this->existingModel->id,
            'duration_unit' => 'day',
            'duration_value' => 1,
            'duration_hours' => 24,
            'price' => 250000,
            'extension_hourly_rate' => 25000,
            'is_active' => true,
        ]);
    }

    public function test_import_template_endpoint_streams_valid_csv_sample(): void
    {
        $ownerToken = $this->owner->createToken('owner')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$ownerToken}",
            'X-Business-Id' => (string) $this->business->id,
        ])->get('/api/v1/inventory/import-template');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));

        $content = $response->getContent();
        $this->assertStringContainsString(
            'Nama Model,Kategori,Tarif Harian,Denda Per Jam,Kode Unit,Serial Number,Add-on (Ya/Tidak),Catatan',
            $content
        );
        $this->assertStringContainsString('Kamera Sony A7 III', $content);
        $this->assertStringContainsString('Motor Vario 160', $content);
        $this->assertStringContainsString('Tenda Camping 4P', $content);
        $this->assertStringContainsString('Baterai Cadangan', $content);
    }

    public function test_bulk_import_deduplicates_models_creates_24h_tier_and_auto_generates_unit_codes(): void
    {
        $ownerToken = $this->owner->createToken('owner')->plainTextToken;

        $payload = [
            'items' => [
                [
                    'model_name' => 'iphone 13  128gb',
                    'category_name' => 'Smartphone',
                    'daily_rate' => 250000,
                    'unit_code' => 'IP13-01',
                    'serial_number' => 'SN-IP13-01',
                ],
                [
                    'model_name' => 'IPHONE 13 128GB',
                    'daily_rate' => 250000,
                    'unit_code' => 'IP13-02',
                ],
                [
                    'model_name' => 'PlayStation 4 Slim',
                    'category_name' => 'Konsol Game',
                    'daily_rate' => 120000,
                    'late_fee_per_hour' => 15000,
                ],
                [
                    'model_name' => 'playstation 4 slim',
                    'category_name' => 'Konsol Game',
                    'daily_rate' => 120000,
                ],
                [
                    'model_name' => 'PlayStation 4  Slim',
                    'daily_rate' => 120000,
                    'unit_code' => 'PS4-CUSTOM',
                ],
                [
                    'model_name' => 'Power Bank Anker 10000mAh',
                    'daily_rate' => 25000,
                    'is_addon' => true,
                    'notes' => 'Termasuk kabel Type-C',
                ],
            ],
        ];

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$ownerToken}",
            'X-Business-Id' => (string) $this->business->id,
            'X-Branch-Id' => (string) $this->branch->id,
        ])->postJson('/api/v1/inventory/bulk-import', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('created_models_count', 2)
            ->assertJsonPath('created_units_count', 6)
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('data.created_models_count', 2)
            ->assertJsonPath('data.created_units_count', 6)
            ->assertJsonPath('data.status', 'ready');

        // Total models in business should be 1 existing + 2 newly created = 3
        $this->assertEquals(
            3,
            AssetModel::withoutGlobalScopes()->where('business_id', $this->business->id)->count()
        );

        $ps4Model = AssetModel::withoutGlobalScopes()
            ->where('business_id', $this->business->id)
            ->where('name', 'PlayStation 4 Slim')
            ->first();
        $this->assertNotNull($ps4Model);
        $this->assertFalse($ps4Model->is_addon);
        $this->assertEquals(15000.0, (float) $ps4Model->hourly_late_fee);

        // Verify 24h pricing tier was created once for PlayStation 4 Slim
        $ps4Tiers = PricingTier::where('model_id', $ps4Model->id)->get();
        $this->assertCount(1, $ps4Tiers);
        $this->assertEquals('day', $ps4Tiers->first()->duration_unit);
        $this->assertEquals(1, $ps4Tiers->first()->duration_value);
        $this->assertEquals(24, $ps4Tiers->first()->duration_hours);
        $this->assertEquals(120000.0, (float) $ps4Tiers->first()->price);

        // Verify 3 units belong to the single PS4 model with distinct unit codes
        $ps4Units = Asset::withoutGlobalScopes()
            ->where('business_id', $this->business->id)
            ->where('model_id', $ps4Model->id)
            ->get();
        $this->assertCount(3, $ps4Units);
        $this->assertEquals(3, $ps4Units->pluck('asset_code')->unique()->count());
        $this->assertTrue($ps4Units->pluck('asset_code')->contains('PS4-CUSTOM'));

        // Verify add-on model flag
        $pbModel = AssetModel::withoutGlobalScopes()
            ->where('business_id', $this->business->id)
            ->where('name', 'Power Bank Anker 10000mAh')
            ->first();
        $this->assertNotNull($pbModel);
        $this->assertTrue($pbModel->is_addon);
    }

    public function test_bulk_import_enforces_owner_only_and_require_owner_approval_policies(): void
    {
        $staffToken = $this->staff->createToken('staff')->plainTextToken;

        // 1. owner_only policy blocks non-owner with 403
        $this->business->update(['branch_unit_registration_policy' => 'owner_only']);

        $forbiddenResp = $this->withHeaders([
            'Authorization' => "Bearer {$staffToken}",
            'X-Business-Id' => (string) $this->business->id,
            'X-Branch-Id' => (string) $this->branch->id,
        ])->postJson('/api/v1/inventory/bulk-import', [
            'items' => [
                ['model_name' => 'Canon EOS R6', 'daily_rate' => 350000],
            ],
        ]);

        $forbiddenResp->assertStatus(403)
            ->assertJsonPath('code', 'OWNER_ONLY_UNIT_REGISTRATION');
        $this->assertEquals(0, Asset::withoutGlobalScopes()->count());

        // 2. require_owner_approval marks staff units of existing catalog models as pending_approval and dispatches one summary notification
        $this->business->update(['branch_unit_registration_policy' => 'require_owner_approval']);

        $pendingResp = $this->withHeaders([
            'Authorization' => "Bearer {$staffToken}",
            'X-Business-Id' => (string) $this->business->id,
            'X-Branch-Id' => (string) $this->branch->id,
        ])->postJson('/api/v1/inventory/bulk-import', [
            'items' => [
                ['model_name' => 'iPhone 13 128GB', 'daily_rate' => 250000, 'unit_code' => 'IP13-P01'],
                ['model_name' => 'iPhone 13 128GB', 'daily_rate' => 250000, 'unit_code' => 'IP13-P02'],
                ['model_name' => 'iPhone 13 128GB', 'daily_rate' => 250000, 'unit_code' => 'IP13-P03'],
            ],
        ]);

        $pendingResp->assertStatus(201)
            ->assertJsonPath('created_models_count', 0)
            ->assertJsonPath('created_units_count', 3)
            ->assertJsonPath('status', 'pending_approval');

        $pendingAssets = Asset::withoutGlobalScopes()
            ->where('business_id', $this->business->id)
            ->get();
        $this->assertCount(3, $pendingAssets);
        $this->assertTrue($pendingAssets->every(fn (Asset $a) => $a->status === 'pending_approval'));

        // Owner receives a single summary notification for the entire batch
        $ownerNotifs = TenantNotification::where('user_id', $this->owner->id)
            ->where('type', 'unit_approval_requested')
            ->get();
        $this->assertCount(1, $ownerNotifs);
        $this->assertEquals(3, $ownerNotifs->first()->action_payload['units_count']);
        $this->assertTrue((bool) $ownerNotifs->first()->action_payload['is_bulk']);
    }

    public function test_bulk_import_rolls_back_atomically_on_invalid_or_duplicate_rows(): void
    {
        $ownerToken = $this->owner->createToken('owner')->plainTextToken;

        $initialModelCount = AssetModel::withoutGlobalScopes()->count();

        // Batch with a duplicate unit_code and negative daily_rate on row index 1
        $invalidResp = $this->withHeaders([
            'Authorization' => "Bearer {$ownerToken}",
            'X-Business-Id' => (string) $this->business->id,
            'X-Branch-Id' => (string) $this->branch->id,
        ])->postJson('/api/v1/inventory/bulk-import', [
            'items' => [
                [
                    'model_name' => 'Sony A7 IV',
                    'daily_rate' => 350000,
                    'unit_code' => 'A74-01',
                ],
                [
                    'model_name' => 'Sony A7 IV',
                    'daily_rate' => -10000,
                    'unit_code' => 'A74-01',
                ],
            ],
        ]);

        $invalidResp->assertStatus(422)
            ->assertJsonValidationErrors(['items.1.daily_rate', 'items.1.unit_code']);

        // Ensure zero models or units were persisted
        $this->assertEquals($initialModelCount, AssetModel::withoutGlobalScopes()->count());
        $this->assertEquals(0, Asset::withoutGlobalScopes()->count());
    }

    public function test_bulk_import_persists_initial_status_rented_and_enforces_pending_approval_for_staff(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $ownerToken = $this->owner->createToken('owner')->plainTextToken;
        $tinyPngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$ownerToken}",
            'X-Business-Id' => (string) $this->business->id,
            'X-Branch-Id' => (string) $this->branch->id,
        ])->postJson('/api/v1/inventory/bulk-import', [
            'items' => [
                [
                    'model_name' => 'iPhone 15 Pro 256GB',
                    'daily_rate' => 300000,
                    'unit_code' => 'IP15P-01',
                    'initial_status' => 'rented',
                    'image_base64' => $tinyPngBase64,
                ],
                [
                    'model_name' => 'iPhone 15 Pro 256GB',
                    'daily_rate' => 300000,
                    'unit_code' => 'IP15P-02',
                    'initial_status' => 'ready',
                ],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('created_models_count', 1)
            ->assertJsonPath('created_units_count', 2);

        $unit1 = Asset::withoutGlobalScopes()->where('asset_code', 'IP15P-01')->first();
        $unit2 = Asset::withoutGlobalScopes()->where('asset_code', 'IP15P-02')->first();
        $this->assertNotNull($unit1);
        $this->assertNotNull($unit2);
        $this->assertEquals('rented', $unit1->status);
        $this->assertEquals('ready', $unit2->status);

        $model = AssetModel::withoutGlobalScopes()->find($unit1->model_id);
        $this->assertNotNull($model->image_path);

        // When branch policy is require_owner_approval, staff submissions must still become pending_approval
        $this->app['auth']->forgetGuards();
        $this->business->update(['branch_unit_registration_policy' => 'require_owner_approval']);
        $staffToken = $this->staff->createToken('staff')->plainTextToken;

        $staffResp = $this->withHeaders([
            'Authorization' => "Bearer {$staffToken}",
            'X-Business-Id' => (string) $this->business->id,
            'X-Branch-Id' => (string) $this->branch->id,
        ])->postJson('/api/v1/inventory/bulk-import', [
            'items' => [
                [
                    'model_name' => 'iPhone 15 Pro 256GB',
                    'daily_rate' => 300000,
                    'unit_code' => 'IP15P-03',
                    'initial_status' => 'rented',
                ],
            ],
        ]);

        $staffResp->assertStatus(201);
        $unit3 = Asset::withoutGlobalScopes()->where('asset_code', 'IP15P-03')->first();
        $this->assertNotNull($unit3);
        $this->assertEquals('pending_approval', $unit3->status);
    }

    public function test_bulk_import_persists_multi_duration_tiers_and_image_url(): void
    {
        $ownerToken = $this->owner->createToken('owner')->plainTextToken;
        // image_url may only reference an existing models/* image already owned by this business
        $this->existingModel->update(['image_path' => 'models/ps4-catalog.jpg']);

        $resp = $this->withHeaders([
            'Authorization' => "Bearer {$ownerToken}",
            'X-Business-Id' => (string) $this->business->id,
            'X-Branch-Id' => (string) $this->branch->id,
        ])->postJson('/api/v1/inventory/bulk-import', [
            'items' => [
                [
                    'model_name' => 'PS4 Slim Multi-Tier',
                    'category_hint' => 'Konsol Game',
                    'description' => 'Fullset 2 Stik Wireless',
                    'image_url' => '/storage/models/ps4-catalog.jpg',
                    'quantity' => 2,
                    'initial_status' => 'ready',
                    'tiers' => [
                        ['label' => '6 Jam', 'duration_hours' => 6, 'price' => 30000],
                        ['label' => '12 Jam', 'duration_hours' => 12, 'price' => 50000],
                        ['label' => '24 Jam', 'duration_hours' => 24, 'price' => 75000],
                    ],
                ],
            ],
        ]);

        $resp->assertStatus(201)
            ->assertJsonPath('created_models_count', 1)
            ->assertJsonPath('created_units_count', 2);

        $model = AssetModel::withoutGlobalScopes()
            ->where('business_id', $this->business->id)
            ->where('name', 'PS4 Slim Multi-Tier')
            ->first();
        $this->assertNotNull($model);
        $this->assertEquals('models/ps4-catalog.jpg', $model->image_path);
        $this->assertEquals('Fullset 2 Stik Wireless', $model->description);

        $tiers = PricingTier::where('model_id', $model->id)
            ->orderBy('duration_hours')
            ->get();
        $this->assertCount(3, $tiers);
        $this->assertEquals(6, $tiers[0]->duration_hours);
        $this->assertEquals(30000.0, (float) $tiers[0]->price);
        $this->assertEquals(12, $tiers[1]->duration_hours);
        $this->assertEquals(50000.0, (float) $tiers[1]->price);
        $this->assertEquals(24, $tiers[2]->duration_hours);
        $this->assertEquals(75000.0, (float) $tiers[2]->price);
    }
}
