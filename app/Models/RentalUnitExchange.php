<?php

namespace App\Models;

use App\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RentalUnitExchange extends Model
{
    use HasFactory;

    protected $fillable = [
        'business_id',
        'branch_id',
        'booking_id',
        'old_asset_id',
        'new_asset_id',
        'reported_issue_category',
        'customer_complaint',
        'staff_diagnosis',
        'old_unit_condition_grade',
        'icloud_signout_verified',
        'old_asset_disposition',
        'old_unit_rate',
        'new_unit_rate',
        'price_differential',
        'fee_waived',
        'waiver_reason',
        'payment_transaction_id',
        'handled_by',
        'manager_approved_by',
        'exchanged_at',
    ];

    protected $casts = [
        'old_unit_rate' => 'decimal:2',
        'new_unit_rate' => 'decimal:2',
        'price_differential' => 'decimal:2',
        'fee_waived' => 'boolean',
        'icloud_signout_verified' => 'boolean',
        'exchanged_at' => 'datetime',
    ];

    protected $appends = [
        'exchange_reference',
        'time_elapsed_hours',
    ];

    /**
     * Map of all accepted issue category inputs (canonical keys, display labels, short keys, and legacy gadget keys)
     * to their normalized database representation.
     *
     * @return array<string, string>
     */
    public static function issueCategoryNormalizationMap(): array
    {
        return [
            // Canonical universal keys
            'function_performance' => 'function_performance',
            'physical_body' => 'physical_body',
            'accessories_completeness' => 'accessories_completeness',
            'power_battery' => 'power_battery',
            'wrong_type_size' => 'wrong_type_size',
            'other' => 'other',

            // Universal Indonesian display labels (case-folded)
            'fungsi / performa' => 'function_performance',
            'fisik / bodi' => 'physical_body',
            'kelengkapan / aksesoris' => 'accessories_completeness',
            'daya / baterai' => 'power_battery',
            'salah tipe / ukuran' => 'wrong_type_size',
            'lainnya' => 'other',

            // Short universal aliases
            'function' => 'function_performance',
            'performance' => 'function_performance',
            'physical' => 'physical_body',
            'body' => 'physical_body',
            'accessories' => 'accessories_completeness',
            'completeness' => 'accessories_completeness',
            'power' => 'power_battery',
            'wrong_type' => 'wrong_type_size',
            'wrong_size' => 'wrong_type_size',

            // Legacy gadget keys & labels for backward compatibility
            'camera' => 'camera',
            'camera_lens' => 'camera_lens',
            'kamera / lensa' => 'camera_lens',
            'screen' => 'screen',
            'screen_touch' => 'screen_touch',
            'layar / sentuh' => 'screen_touch',
            'battery' => 'battery',
            'baterai / power' => 'power_battery',
            'network' => 'network',
            'signal_wifi' => 'signal_wifi',
            'sinyal / wi-fi' => 'signal_wifi',
            'audio' => 'audio',
            'speaker_mic' => 'speaker_mic',
            'speaker / mic' => 'speaker_mic',
            'system' => 'system',
            'system_os' => 'system_os',
            'sistem / os' => 'system_os',
        ];
    }

    public static function isValidIssueCategory(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $key = mb_strtolower(trim($value));
        return array_key_exists($key, self::issueCategoryNormalizationMap());
    }

    public static function normalizeIssueCategory(?string $value): string
    {
        if ($value === null) {
            return 'other';
        }
        $key = mb_strtolower(trim($value));
        $map = self::issueCategoryNormalizationMap();
        return $map[$key] ?? 'other';
    }

    public function getExchangeReferenceAttribute(): string
    {
        return sprintf('EXC-%s-%04d', $this->created_at?->format('ymd') ?? date('ymd'), $this->id);
    }

    public function getTimeElapsedHoursAttribute(): ?float
    {
        if (!$this->booking?->start_at || !$this->exchanged_at) {
            return null;
        }

        $start = \Carbon\Carbon::parse($this->booking->start_at);
        $end = \Carbon\Carbon::parse($this->exchanged_at);

        return round($start->diffInMinutes($end) / 60, 1);
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class, 'branch_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function oldAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'old_asset_id')->withoutGlobalScope(TenantScope::class);
    }

    public function newAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'new_asset_id')->withoutGlobalScope(TenantScope::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class, 'payment_transaction_id');
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_approved_by');
    }
}
