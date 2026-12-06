<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesTenantTestContext;
use Tests\TestCase;

class AssetApiTest extends TestCase
{
    use CreatesTenantTestContext;
    use RefreshDatabase;

    protected Affiliate $affiliate;
    protected User $staff;
    protected \App\Models\Business $business;
    protected AssetCategory $category;
    protected AssetModel $model;

    protected function setUp(): void
    {
        parent::setUp();

        $this->affiliate = Affiliate::create([
            'name' => 'Branch Mataram',
            'slug' => 'branch-mataram',
            'code' => 'MTR',
            'is_active' => true,
        ]);

        $this->staff = User::create([
            'affiliate_id' => $this->affiliate->id,
            'name' => 'Staff Outlet',
            'email' => 'staff.asset@rentcore.id',
            'password' => bcrypt('password123'),
            'role' => 'staff',
            'is_active' => true,
        ]);

        $this->business = $this->provisionTenantFor($this->affiliate, $this->staff);

        $this->category = AssetCategory::create([
            'name' => 'Smartphones',
            'slug' => 'smartphones',
            'is_active' => true,
        ]);

        $this->model = AssetModel::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'iPhone 15 Pro 128GB',
            'slug' => 'iphone-15-pro-128gb',
            'brand' => 'Apple',
            'storage_capacity' => '128GB',
            'color' => 'Natural Titanium',
            'is_active' => true,
        ]);
    }

    public function test_staff_can_register_new_device_asset(): void
    {
        $payload = [
            'model_id' => $this->model->id,
            'asset_code' => 'IP15P-MTR-001',
            'serial_number' => 'SN9988776655',
            'imei_1' => '359876543210987',
            'condition_grade' => 'A',
            'battery_health' => 98,
            'notes' => 'Unit baru restock',
        ];

        $response = $this->actingAs($this->staff, 'sanctum')
            ->postJson('/api/v1/assets', $payload);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'data' => [
                    'asset_code' => 'IP15P-MTR-001',
                    'serial_number' => 'SN9988776655',
                    'status' => 'ready',
                    'condition_grade' => 'A',
                    'battery_health' => 98,
                ],
            ]);

        $this->assertDatabaseHas('assets', [
            'asset_code' => 'IP15P-MTR-001',
            'affiliate_id' => $this->affiliate->id,
            'status' => 'ready',
        ]);

        // Verify audit log creation
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'asset.created',
            'entity_type' => 'Asset',
            'user_id' => $this->staff->id,
        ]);
    }

    public function test_staff_can_update_asset_details(): void
    {
        $asset = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->affiliate->id,
            'model_id' => $this->model->id,
            'asset_code' => 'IP15P-MTR-002',
            'serial_number' => 'SN1122334455',
            'status' => 'ready',
            'condition_grade' => 'A',
            'battery_health' => 95,
        ]);

        $updatePayload = [
            'condition_grade' => 'B',
            'battery_health' => 91,
            'status' => 'maintenance',
            'notes' => 'Layar ada goresan halus',
        ];

        $response = $this->actingAs($this->staff, 'sanctum')
            ->putJson("/api/v1/assets/{$asset->id}", $updatePayload);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'condition_grade' => 'B',
                    'battery_health' => 91,
                    'status' => 'maintenance',
                ],
            ]);

        $this->assertDatabaseHas('assets', [
            'id' => $asset->id,
            'status' => 'maintenance',
            'condition_grade' => 'B',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'asset.updated',
            'entity_id' => (string)$asset->id,
            'user_id' => $this->staff->id,
        ]);
    }

    public function test_index_returns_unique_physical_units_and_filters_by_branch(): void
    {
        $otherBranch = Affiliate::create([
            'name' => 'Branch Cakranegara',
            'slug' => 'branch-cakranegara',
            'code' => 'CKR',
            'is_active' => true,
        ]);

        $unit1 = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->affiliate->id,
            'model_id' => $this->model->id,
            'asset_code' => 'IP15P-MTR-101',
            'serial_number' => 'SN101',
            'status' => 'ready',
            'condition_grade' => 'A',
            'battery_health' => 99,
        ]);

        $unit2 = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->affiliate->id,
            'model_id' => $this->model->id,
            'asset_code' => 'IP15P-MTR-102',
            'serial_number' => 'SN102',
            'status' => 'rented',
            'condition_grade' => 'A',
            'battery_health' => 95,
        ]);

        // Unit at other branch
        Asset::create([
            'affiliate_id' => $otherBranch->id,
            'model_id' => $this->model->id,
            'asset_code' => 'IP15P-CKR-103',
            'serial_number' => 'SN103',
            'status' => 'ready',
            'condition_grade' => 'A',
            'battery_health' => 100,
        ]);

        $response = $this->actingAs($this->staff, 'sanctum')
            ->getJson("/api/v1/assets?branch_id={$this->affiliate->id}");

        $response->assertStatus(200);

        $responseData = $response->json('data.data');
        $this->assertIsArray($responseData);

        $unitIds = array_column($responseData, 'id');
        $this->assertCount(count($unitIds), array_unique($unitIds), 'Physical unit IDs must be strictly unique');
        $this->assertContains($unit1->id, $unitIds);
        $this->assertContains($unit2->id, $unitIds);

        foreach ($responseData as $unit) {
            $this->assertEquals($this->affiliate->id, $unit['affiliate_id'], 'Query must only return units for target branch');
            $this->assertArrayHasKey('asset_model', $unit);
            $this->assertArrayHasKey('branch', $unit);
        }
    }

    public function test_search_matches_asset_code_serial_and_model_name_on_ready_assets_only(): void
    {
        $unitByCode = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->affiliate->id,
            'model_id' => $this->model->id,
            'asset_code' => 'SRCH-UNIT-001',
            'serial_number' => 'SN-SRCH-111',
            'status' => 'ready',
        ]);

        $unitBySerial = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->affiliate->id,
            'model_id' => $this->model->id,
            'asset_code' => 'SRCH-UNIT-002',
            'serial_number' => 'SN-SRCH-222',
            'status' => 'ready',
        ]);

        $rented = Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->affiliate->id,
            'model_id' => $this->model->id,
            'asset_code' => 'SRCH-RENTED-001',
            'serial_number' => 'SN-SRCH-333',
            'status' => 'rented',
        ]);

        $foreignBusiness = \App\Models\Business::create([
            'name' => 'Foreign Business',
            'slug' => 'foreign-business-asset-search',
            'owner_id' => $this->staff->id,
            'is_active' => true,
        ]);
        $foreignBranch = Affiliate::create([
            'business_id' => $foreignBusiness->id,
            'code' => 'FRG',
            'name' => 'Foreign Branch',
            'slug' => 'foreign-branch-asset-search',
            'is_active' => true,
        ]);
        Asset::create([
            'business_id' => $foreignBusiness->id,
            'affiliate_id' => $foreignBranch->id,
            'model_id' => $this->model->id,
            'asset_code' => 'SRCH-FOREIGN-001',
            'serial_number' => 'SN-SRCH-444',
            'status' => 'ready',
        ]);

        $byCode = $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/v1/assets?status=ready&search=SRCH-UNIT-001');
        $byCode->assertOk();
        $this->assertSame([$unitByCode->id], collect($byCode->json('data.data'))->pluck('id')->all());

        $bySerial = $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/v1/assets?status=ready&search=SN-SRCH-222');
        $bySerial->assertOk();
        $this->assertSame([$unitBySerial->id], collect($bySerial->json('data.data'))->pluck('id')->all());

        $byModel = $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/v1/assets?status=ready&search=iPhone');
        $byModel->assertOk();
        $modelIds = collect($byModel->json('data.data'))->pluck('id')->all();
        $this->assertContains($unitByCode->id, $modelIds);
        $this->assertContains($unitBySerial->id, $modelIds);
        $this->assertNotContains($rented->id, $modelIds);
    }
}
