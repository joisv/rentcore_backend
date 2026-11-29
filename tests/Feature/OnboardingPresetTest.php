<?php

namespace Tests\Feature;

use App\Models\AssetCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OnboardingPresetTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_eight_universal_industry_presets_seed_exact_starter_categories(): void
    {
        $expectedPresets = [
            'vehicle' => ['Motor', 'Mobil', 'Sepeda Listrik', 'Perlengkapan & Helm'],
            'camera_multimedia' => ['Kamera', 'Lensa', 'Drone & Gimbal', 'Lighting & Audio', 'Aksesoris'],
            'electronics_console' => ['Smartphone & Tablet', 'Konsol Game', 'Laptop', 'Proyektor & TV', 'Aksesoris'],
            'outdoor_camping' => ['Tenda Camping', 'Tas Carrier', 'Sleeping Gear', 'Alat Masak & Lampu'],
            'event_party' => ['Sound System & Mic', 'Tenda & Dekorasi', 'Meja & Kursi', 'Lighting & Genset'],
            'fashion_costume' => ['Kebaya & Gaun', 'Jas & Formal', 'Baju Adat & Kostum', 'Aksesoris'],
            'baby_general' => ['Stroller & Car Seat', 'Box & Kasur Bayi', 'Mainan Edukasi', 'Umum'],
            'blank' => ['Umum'],
        ];

        foreach ($expectedPresets as $presetKey => $expectedCategoryNames) {
            $this->app['auth']->forgetGuards();

            $user = User::create([
                'name' => "Owner {$presetKey}",
                'email' => "owner.{$presetKey}@rentcore.id",
                'password' => bcrypt('password123'),
                'role' => 'staff',
                'is_active' => true,
            ]);

            $token = $user->createToken('test')->plainTextToken;

            $response = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
            ])->postJson('/api/v1/businesses', [
                'name' => "Rental {$presetKey} Nusantara",
                'city' => 'Denpasar',
                'initial_branch_name' => "Cabang {$presetKey}",
                'branch_structure' => 'single_location',
                'niche_preset' => $presetKey,
            ]);

            $response->assertStatus(201)
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.city', 'Denpasar')
                ->assertJsonPath('data.booking_grace_period_minutes', 60)
                ->assertJsonPath('data.return_grace_period_minutes', 15);

            $businessId = $response->json('data.id');

            $categories = AssetCategory::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->orderBy('id')
                ->pluck('name')
                ->all();

            $this->assertEquals(
                $expectedCategoryNames,
                $categories,
                "Failed asserting starter categories for preset '{$presetKey}'."
            );
        }
    }

    public function test_legacy_preset_aliases_resolve_backward_compatibly_without_validation_errors(): void
    {
        $legacyAliases = [
            'iphone_gadget' => ['Smartphone & Tablet', 'Konsol Game', 'Laptop', 'Proyektor & TV', 'Aksesoris'],
            'playstation' => ['Smartphone & Tablet', 'Konsol Game', 'Laptop', 'Proyektor & TV', 'Aksesoris'],
            'playstation_console' => ['Smartphone & Tablet', 'Konsol Game', 'Laptop', 'Proyektor & TV', 'Aksesoris'],
            'camera' => ['Kamera', 'Lensa', 'Drone & Gimbal', 'Lighting & Audio', 'Aksesoris'],
            'camera_lens' => ['Kamera', 'Lensa', 'Drone & Gimbal', 'Lighting & Audio', 'Aksesoris'],
            'custom' => ['Umum'],
        ];

        foreach ($legacyAliases as $aliasKey => $expectedCategories) {
            $this->app['auth']->forgetGuards();

            $user = User::create([
                'name' => "Legacy {$aliasKey}",
                'email' => "legacy.{$aliasKey}@rentcore.id",
                'password' => bcrypt('password123'),
                'role' => 'staff',
                'is_active' => true,
            ]);

            $token = $user->createToken('test')->plainTextToken;

            $resp = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
            ])->postJson('/api/v1/businesses', [
                'name' => "Legacy {$aliasKey} Store",
                'niche_preset' => $aliasKey,
            ]);

            $resp->assertStatus(201);
            $bizId = $resp->json('data.id');

            $seededNames = AssetCategory::withoutGlobalScopes()
                ->where('business_id', $bizId)
                ->orderBy('id')
                ->pluck('name')
                ->all();

            $this->assertEquals($expectedCategories, $seededNames);
        }
    }
}
