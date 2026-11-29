<?php

namespace App\Services;

use App\Models\AssetCategory;
use Illuminate\Support\Str;

class BusinessPresetService
{
    /**
     * Multi-industry starter categories seeded when no preset is specified.
     */
    public const DEFAULT_STARTER_CATEGORIES = [
        [
            'name' => 'Umum',
            'description' => 'Kategori umum untuk berbagai jenis barang dan unit sewa',
            'is_addon' => false,
        ],
        [
            'name' => 'Elektronik & Gadget',
            'description' => 'Smartphone, tablet, konsol game, laptop, dan perangkat elektronik',
            'is_addon' => false,
        ],
        [
            'name' => 'Kamera & Multimedia',
            'description' => 'Kamera mirrorless, DSLR, lensa, drone, proyektor, dan audio',
            'is_addon' => false,
        ],
        [
            'name' => 'Kendaraan',
            'description' => 'Motor, mobil, sepeda, dan kendaraan operasional sewa',
            'is_addon' => false,
        ],
        [
            'name' => 'Outdoor & Camping',
            'description' => 'Tenda camping, carrier, sleeping bag, dan perlengkapan outdoor',
            'is_addon' => false,
        ],
        [
            'name' => 'Alat Pesta & Event',
            'description' => 'Sound system, tenda acara, kursi, panggung, dan perlengkapan event',
            'is_addon' => false,
        ],
        [
            'name' => 'Pakaian & Kostum',
            'description' => 'Jas, kebaya, busana adat, kostum, dan perlengkapan fashion',
            'is_addon' => false,
        ],
    ];

    /**
     * Backward-compatible legacy preset key aliases mapped to canonical universal presets.
     */
    public const LEGACY_ALIASES = [
        'iphone_gadget' => 'electronics_console',
        'playstation' => 'electronics_console',
        'playstation_console' => 'electronics_console',
        'camera' => 'camera_multimedia',
        'camera_lens' => 'camera_multimedia',
        'custom' => 'blank',
    ];

    /**
     * 8 Universal rental industry preset definitions with starter categories.
     */
    public const PRESETS = [
        'vehicle' => [
            'label' => 'Kendaraan & Transportasi',
            'business_categories' => ['vehicle'],
            'categories' => [
                [
                    'name' => 'Motor',
                    'description' => 'Unit sepeda motor harian, mingguan, dan bulanan',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Mobil',
                    'description' => 'Mobil penumpang, city car, MPV, dan kendaraan operasional',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Sepeda Listrik',
                    'description' => 'Sepeda listrik, skuter, dan kendaraan ramah lingkungan',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Perlengkapan & Helm',
                    'description' => 'Helm tambahan, jas hujan, box bagasi, dan kunci pengaman',
                    'is_addon' => true,
                ],
            ],
        ],
        'camera_multimedia' => [
            'label' => 'Kamera & Multimedia',
            'business_categories' => ['camera_multimedia'],
            'categories' => [
                [
                    'name' => 'Kamera',
                    'description' => 'Body kamera mirrorless, DSLR, cinema, dan action cam',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Lensa',
                    'description' => 'Lensa prime, zoom, tele, dan adaptor mount kamera',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Drone & Gimbal',
                    'description' => 'Drone aerial, stabilizer gimbal, dan tripod profesional',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Lighting & Audio',
                    'description' => 'LED video light, flash, softbox, dan mikrofon wireless',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Aksesoris',
                    'description' => 'Baterai cadangan, memory card, charger, dan tas kamera',
                    'is_addon' => true,
                ],
            ],
        ],
        'electronics_console' => [
            'label' => 'Elektronik & Konsol',
            'business_categories' => ['electronics_console'],
            'categories' => [
                [
                    'name' => 'Smartphone & Tablet',
                    'description' => 'iPhone, Android flagship, iPad, dan tablet kerja',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Konsol Game',
                    'description' => 'PlayStation 5, PS4, Nintendo Switch, dan perangkat VR',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Laptop',
                    'description' => 'MacBook, laptop kerja, workstation, dan komputer event',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Proyektor & TV',
                    'description' => 'Proyektor presentasi, Smart TV, layar, dan monitor',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Aksesoris',
                    'description' => 'Stik controller, powerbank, charger, dan kabel konektor',
                    'is_addon' => true,
                ],
            ],
        ],
        'outdoor_camping' => [
            'label' => 'Outdoor & Camping',
            'business_categories' => ['outdoor_camping'],
            'categories' => [
                [
                    'name' => 'Tenda Camping',
                    'description' => 'Tenda dome berbagai kapasitas, flysheet, dan footprint',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Tas Carrier',
                    'description' => 'Tas gunung carrier, daypack, dan trekking pole',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Sleeping Gear',
                    'description' => 'Sleeping bag, matras, hammock, dan bantal tiup',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Alat Masak & Lampu',
                    'description' => 'Kompor portable, nesting, headlamp, dan lampu tenda',
                    'is_addon' => true,
                ],
            ],
        ],
        'event_party' => [
            'label' => 'Alat Pesta & Event',
            'business_categories' => ['event_party'],
            'categories' => [
                [
                    'name' => 'Sound System & Mic',
                    'description' => 'Speaker aktif, mixer audio, mikrofon wireless, dan HT',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Tenda & Dekorasi',
                    'description' => 'Tenda kerucut/sarnafil, panggung, backdrop, dan karpet',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Meja & Kursi',
                    'description' => 'Kursi futura, kursi tiffany, meja bundar, dan sofa VIP',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Lighting & Genset',
                    'description' => 'Lampu panggung, misty fan, AC standing, dan genset',
                    'is_addon' => false,
                ],
            ],
        ],
        'fashion_costume' => [
            'label' => 'Pakaian & Kostum',
            'business_categories' => ['fashion_costume'],
            'categories' => [
                [
                    'name' => 'Kebaya & Gaun',
                    'description' => 'Kebaya wisuda, gaun pesta, dress pengantin, dan bridesmaid',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Jas & Formal',
                    'description' => 'Setelan jas pria, tuxedo, blazer, dan celana formal',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Baju Adat & Kostum',
                    'description' => 'Busana adat nusantara, kostum tematik, dan cosplay',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Aksesoris',
                    'description' => 'Sepatu, tas pesta, mahkota, dasi, dan perhiasan pendukung',
                    'is_addon' => true,
                ],
            ],
        ],
        'baby_general' => [
            'label' => 'Perlengkapan Bayi & Umum',
            'business_categories' => ['baby_general'],
            'categories' => [
                [
                    'name' => 'Stroller & Car Seat',
                    'description' => 'Stroller lipat cabin-size, baby car seat, dan hipseat',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Box & Kasur Bayi',
                    'description' => 'Baby box, bouncer, ayunan elektrik, dan kursi makan',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Mainan Edukasi',
                    'description' => 'Perosotan, playmat, pagar bermain, dan sepeda anak',
                    'is_addon' => false,
                ],
                [
                    'name' => 'Umum',
                    'description' => 'Pompa ASI, sterilizer, dan perlengkapan sewa umum lainnya',
                    'is_addon' => false,
                ],
            ],
        ],
        'blank' => [
            'label' => 'Mulai Kosongan',
            'business_categories' => ['blank'],
            'categories' => [
                [
                    'name' => 'Umum',
                    'description' => 'Kategori umum awal untuk seluruh jenis barang sewa',
                    'is_addon' => false,
                ],
            ],
        ],
    ];

    /**
     * All accepted preset keys (canonical universal keys + legacy aliases).
     *
     * @return array<int, string>
     */
    public static function allowedPresetKeys(): array
    {
        return array_values(array_unique(array_merge(
            array_keys(self::PRESETS),
            array_keys(self::LEGACY_ALIASES)
        )));
    }

    /**
     * Normalize a raw preset key (resolving legacy aliases to canonical keys).
     */
    public static function normalizePresetKey(?string $preset): ?string
    {
        if ($preset === null) {
            return null;
        }
        $trimmed = strtolower(trim($preset));
        if ($trimmed === '') {
            return null;
        }

        if (isset(self::LEGACY_ALIASES[$trimmed])) {
            return self::LEGACY_ALIASES[$trimmed];
        }

        return isset(self::PRESETS[$trimmed]) ? $trimmed : null;
    }

    /**
     * Resolve business category tags for a preset while respecting explicit categories.
     *
     * @param  array<int, string>|null  $explicitCategories
     * @return array<int, string>|null
     */
    public static function resolveBusinessCategories(?string $preset, ?array $explicitCategories): ?array
    {
        if (!empty($explicitCategories)) {
            return array_values(array_unique(array_filter($explicitCategories)));
        }

        $canonical = self::normalizePresetKey($preset);
        if ($canonical && isset(self::PRESETS[$canonical])) {
            return self::PRESETS[$canonical]['business_categories'];
        }

        return null;
    }

    /**
     * Seed starter categories for a newly onboarded business based on the selected preset.
     *
     * @return array<int, AssetCategory>
     */
    public static function seedStarterCategories(int $businessId, ?string $preset = null): array
    {
        $canonical = self::normalizePresetKey($preset);
        $entries = ($canonical && isset(self::PRESETS[$canonical]))
            ? self::PRESETS[$canonical]['categories']
            : self::DEFAULT_STARTER_CATEGORIES;

        $seeded = [];
        foreach ($entries as $entry) {
            $baseSlug = Str::slug($entry['name']);
            $slug = $baseSlug . '-' . $businessId;

            $seeded[] = AssetCategory::withoutGlobalScopes()->firstOrCreate(
                [
                    'business_id' => $businessId,
                    'slug' => $slug,
                ],
                [
                    'name' => $entry['name'],
                    'description' => $entry['description'],
                    'is_addon' => (bool) $entry['is_addon'],
                    'is_active' => true,
                ]
            );
        }

        return $seeded;
    }
}
