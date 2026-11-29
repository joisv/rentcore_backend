<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Voucher extends Model
{
    use HasFactory;

    protected $fillable = [
        'business_id',
        'affiliate_id',
        'code',
        'name',
        'description',
        'discount_type',
        'discount_value',
        'discount_amount',
        'discount_percentage',
        'max_discount_cap',
        'max_discount',
        'min_transaction_amount',
        'min_transaction',
        'barcode_type',
        'start_at',
        'end_at',
        'usage_limit_total',
        'usage_limit_per_customer',
        'usage_count',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'discount_value' => 'float',
        'discount_amount' => 'float',
        'discount_percentage' => 'float',
        'max_discount_cap' => 'float',
        'min_transaction_amount' => 'float',
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'usage_limit_total' => 'integer',
        'usage_limit_per_customer' => 'integer',
        'usage_count' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new \App\Scopes\TenantScope);

        static::creating(function (Voucher $voucher) {
            if ($voucher->discount_percentage === null) {
                $voucher->discount_percentage = ($voucher->discount_type === 'percentage' && $voucher->discount_value !== null)
                    ? (float) $voucher->discount_value
                    : 0.00;
            }
            if (empty($voucher->discount_type)) {
                $voucher->discount_type = ((float) ($voucher->discount_amount ?? 0) > 0 && (float) $voucher->discount_percentage <= 0)
                    ? 'fixed'
                    : 'percentage';
            }
            if ($voucher->start_at === null) {
                $voucher->start_at = now()->subDay();
            }
            if ($voucher->end_at === null) {
                $voucher->end_at = now()->addMonth();
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function usages(): HasMany
    {
        return $this->hasMany(VoucherUsage::class);
    }

    public function setMinTransactionAttribute($value): void
    {
        $this->attributes['min_transaction_amount'] = $value;
    }

    public function getMinTransactionAttribute(): float
    {
        return (float) ($this->attributes['min_transaction_amount'] ?? 0);
    }

    public function setMaxDiscountAttribute($value): void
    {
        $this->attributes['max_discount_cap'] = $value;
    }

    public function getMaxDiscountAttribute(): ?float
    {
        return isset($this->attributes['max_discount_cap']) ? (float) $this->attributes['max_discount_cap'] : null;
    }

    public function scopeActive(Builder $query): Builder
    {
        $now = now();
        return $query->where('is_active', true)
                     ->where('start_at', '<=', $now)
                     ->where('end_at', '>=', $now);
    }
}
