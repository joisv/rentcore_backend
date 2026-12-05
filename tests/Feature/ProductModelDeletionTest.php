<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\BranchMember;
use App\Models\Business;
use App\Models\BusinessMember;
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
