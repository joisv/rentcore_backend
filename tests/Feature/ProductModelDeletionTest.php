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
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProductModelDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Affiliate $branch;
    protected User $owner;
    protected User $admin;
    protected User $staff;
    protected User $foreignOwner;
    protected Business $foreignBusiness;
    protected AssetCategory $category;
    protected AssetModel $model;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->makeUser('owner@model-delete.test', 'owner');
        $this->business = Business::create([
            'name' => 'Delete Model Rental',
            'slug' => 'delete-model-rental',
            'owner_id' => $this->owner->id,
            'is_active' => true,
        ]);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->branch = Affiliate::create([
            'business_id' => $this->business->id,
            'code' => 'MD',
            'name' => 'Model Delete Branch',
            'slug' => 'model-delete-branch',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->admin = $this->makeMember('admin@model-delete.test', 'admin');
        $this->staff = $this->makeMember('staff@model-delete.test', 'staff');

        $this->foreignOwner = $this->makeUser('foreign@model-delete.test', 'owner');
        $this->foreignBusiness = Business::create([
            'name' => 'Foreign Business',
            'slug' => 'foreign-business',
            'owner_id' => $this->foreignOwner->id,
            'is_active' => true,
        ]);
        BusinessMember::create([
            'business_id' => $this->foreignBusiness->id,
            'user_id' => $this->foreignOwner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);
        Affiliate::create([
            'business_id' => $this->foreignBusiness->id,
            'code' => 'FX',
            'name' => 'Foreign Branch',
            'slug' => 'foreign-branch',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->category = AssetCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Consoles',
            'slug' => 'consoles',
            'is_active' => true,
        ]);

        $this->model = $this->makeModel('playstation-5');
    }

    public function test_owner_can_delete_a_model_without_active_units(): void
    {
        $this->asUser($this->owner, $this->business)
            ->deleteJson("/api/v1/products/{$this->model->id}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('asset_models', ['id' => $this->model->id]);
    }

    public function test_non_owner_cannot_delete_a_model(): void
    {
        foreach ([$this->admin, $this->staff] as $user) {
            $this->asUser($user, $this->business)
                ->deleteJson("/api/v1/products/{$this->model->id}")
                ->assertStatus(403)
                ->assertJsonPath('message', 'Hanya Owner yang dapat menghapus model.');
        }

        $this->assertDatabaseHas('asset_models', ['id' => $this->model->id]);
    }

    public function test_owner_of_another_business_gets_not_found(): void
    {
        $this->asUser($this->foreignOwner, $this->foreignBusiness)
            ->deleteJson("/api/v1/products/{$this->model->id}")
            ->assertStatus(404);

        $this->assertDatabaseHas('asset_models', ['id' => $this->model->id]);
    }

    public function test_model_with_rented_unit_cannot_be_deleted(): void
    {
        Asset::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branch->id,
            'model_id' => $this->model->id,
            'asset_code' => 'PS5-RENTED',
            'serial_number' => 'SN-PS5-RENTED',
            'status' => 'rented',
            'condition_grade' => 'A',
        ]);

        $this->asUser($this->owner, $this->business)
            ->deleteJson("/api/v1/products/{$this->model->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'MODEL_HAS_ACTIVE_UNITS');

        $this->assertDatabaseHas('asset_models', ['id' => $this->model->id]);
    }

    public function test_model_referenced_by_floating_booking_cannot_be_deleted(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Floating Customer',
            'phone' => '081200000001',
        ]);

        $booking = Booking::create([
            'business_id' => $this->business->id,
            'affiliate_id' => $this->branch->id,
            'asset_model_id' => $this->model->id,
            'customer_id' => $customer->id,
            'created_by' => $this->owner->id,
            'booking_code' => 'MD-FLOAT-001',
            'start_at' => now(),
            'end_at' => now()->addDay(),
            'duration_hours' => 24,
            'status' => 'reserved',
            'total_bill' => 100000,
            'payment_status' => 'unpaid',
        ]);

        $this->asUser($this->owner, $this->business)
            ->deleteJson("/api/v1/products/{$this->model->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'MODEL_REFERENCED_BY_BOOKINGS');

        $this->assertDatabaseHas('asset_models', ['id' => $this->model->id]);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'asset_model_id' => $this->model->id,
        ]);
    }

    public function test_model_with_idle_units_cannot_be_deleted(): void
    {
        foreach (['ready', 'retired'] as $status) {
            $asset = Asset::create([
                'business_id' => $this->business->id,
                'affiliate_id' => $this->branch->id,
                'model_id' => $this->model->id,
                'asset_code' => 'MD-' . strtoupper($status),
                'serial_number' => 'SN-MD-' . strtoupper($status),
                'status' => $status,
                'condition_grade' => 'A',
            ]);

            $this->asUser($this->owner, $this->business)
                ->deleteJson("/api/v1/products/{$this->model->id}")
                ->assertStatus(422)
                ->assertJsonPath('code', 'MODEL_HAS_UNITS');

            Asset::withoutGlobalScopes()->whereKey($asset->id)->delete();
        }

        $this->assertDatabaseHas('asset_models', ['id' => $this->model->id]);
    }

    public function test_model_with_reserved_or_in_transit_units_cannot_be_deleted(): void
    {
        foreach (['reserved', 'in_transit'] as $status) {
            $asset = Asset::create([
                'business_id' => $this->business->id,
                'affiliate_id' => $this->branch->id,
                'model_id' => $this->model->id,
                'asset_code' => 'MD-' . strtoupper($status),
                'serial_number' => 'SN-MD-' . strtoupper($status),
                'status' => $status,
                'condition_grade' => 'A',
            ]);

            $this->asUser($this->owner, $this->business)
                ->deleteJson("/api/v1/products/{$this->model->id}")
                ->assertStatus(422)
                ->assertJsonPath('code', 'MODEL_HAS_ACTIVE_UNITS');

            Asset::withoutGlobalScopes()->whereKey($asset->id)->delete();
        }

        $this->assertDatabaseHas('asset_models', ['id' => $this->model->id]);
    }

    public function test_asset_models_alias_deletes_model_and_writes_audit_log(): void
    {
        $this->asUser($this->owner, $this->business)
            ->deleteJson("/api/v1/asset-models/{$this->model->id}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('asset_models', ['id' => $this->model->id]);
        $this->assertDatabaseHas('audit_logs', [
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'action' => 'product.deleted',
            'entity_type' => 'AssetModel',
            'entity_id' => (string) $this->model->id,
        ]);
    }

    protected function makeUser(string $email, string $role): User
    {
        return User::create([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('secret123'),
            'role' => $role,
            'is_active' => true,
        ]);
    }

    protected function makeMember(string $email, string $role): User
    {
        $user = $this->makeUser($email, $role);
        $member = BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $user->id,
            'role' => $role,
            'is_active' => true,
        ]);
        BranchMember::create([
            'business_member_id' => $member->id,
            'affiliate_id' => $this->branch->id,
        ]);

        return $user;
    }

    protected function makeModel(string $slug): AssetModel
    {
        return AssetModel::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'brand' => 'Sony',
            'name' => 'PlayStation 5',
            'slug' => $slug,
            'is_active' => true,
        ]);
    }

    protected function asUser(User $user, Business $business)
    {
        auth()->forgetGuards();
        app()->forgetInstance(\App\Tenancy\TenantContext::class);

        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $user->createToken('t')->plainTextToken,
            'X-Business-Id' => (string) $business->id,
        ]);
    }
}
