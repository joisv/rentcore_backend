<?php

namespace App\Services;

use App\Models\Affiliate;
use App\Models\Voucher;
use App\Models\VoucherUsage;
use Carbon\Carbon;
use Exception;
use Illuminate\Validation\ValidationException;

class VoucherService
{
    /**
     * Validate a voucher for redemption at checkout or rental extension.
     * Enforces business scope, active state, date range, affiliate scope, quota, and minimum transaction amount.
     */
    public function validateVoucher(
        ?string $code,
        float $subtotal,
        ?int $customerId = null,
        ?int $affiliateId = null,
        ?int $businessId = null,
        ?int $voucherId = null,
        bool $lockForUpdate = false
    ): array {
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $resolvedBusinessId = $businessId ?? $tenantContext->getBusinessId();

        if ($resolvedBusinessId === null) {
            throw ValidationException::withMessages([
                'voucher_code' => ['Kode voucher tidak ditemukan.'],
            ]);
        }

        $query = Voucher::withoutGlobalScopes()
            ->where('business_id', $resolvedBusinessId);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        if ($voucherId !== null) {
            $query->where('id', $voucherId);
            if (!empty($code)) {
                $query->whereRaw('UPPER(code) = ?', [strtoupper(trim($code))]);
            }
        } else {
            $cleanCode = strtoupper(trim((string) $code));
            $query->whereRaw('UPPER(code) = ?', [$cleanCode]);
        }

        $voucher = $query->first();

        if (!$voucher) {
            throw ValidationException::withMessages([
                'voucher_code' => ['Kode voucher tidak ditemukan.'],
            ]);
        }

        if ($resolvedBusinessId !== null && $voucher->business_id !== null && (int) $voucher->business_id !== (int) $resolvedBusinessId) {
            throw ValidationException::withMessages([
                'voucher_code' => ['Kode voucher tidak berlaku untuk bisnis ini.'],
            ]);
        }

        if (!$voucher->is_active) {
            throw ValidationException::withMessages([
                'voucher_code' => ['Voucher sudah tidak aktif.'],
            ]);
        }

        $now = Carbon::now();
        if ($voucher->start_at && $now->lt($voucher->start_at)) {
            throw ValidationException::withMessages([
                'voucher_code' => ['Periode promo voucher belum dimulai (mulai: ' . $voucher->start_at->format('d/m/Y') . ').'],
            ]);
        }

        if ($voucher->end_at && $now->gt($voucher->end_at)) {
            throw ValidationException::withMessages([
                'voucher_code' => ['Voucher telah kedaluwarsa pada ' . $voucher->end_at->format('d/m/Y H:i') . '.'],
            ]);
        }

        // Branch exclusivity check
        if ($voucher->affiliate_id && $affiliateId && (int) $voucher->affiliate_id !== (int) $affiliateId) {
            throw ValidationException::withMessages([
                'voucher_code' => ['Voucher ini hanya berlaku khusus di cabang ' . ($voucher->affiliate->name ?? 'lain') . '.'],
            ]);
        }

        // Minimum Transaction Amount Threshold Guard
        if ($subtotal < (float) $voucher->min_transaction_amount) {
            throw ValidationException::withMessages([
                'voucher_code' => [
                    'Total transaksi sewa (Rp ' . number_format($subtotal, 0, ',', '.') .
                    ') belum mencapai batas minimal belanja voucher (Rp ' .
                    number_format((float) $voucher->min_transaction_amount, 0, ',', '.') . ').'
                ],
            ]);
        }

        // Total usage limit check
        if ($voucher->usage_limit_total && $voucher->usage_count >= $voucher->usage_limit_total) {
            throw ValidationException::withMessages([
                'voucher_code' => ['Kuota penggunaan voucher ini telah habis.'],
            ]);
        }

        // Per-customer usage limit check
        if ($customerId && $voucher->usage_limit_per_customer) {
            $customerUsages = VoucherUsage::where('voucher_id', $voucher->id)
                ->where('customer_id', $customerId)
                ->count();

            if ($customerUsages >= $voucher->usage_limit_per_customer) {
                throw ValidationException::withMessages([
                    'voucher_code' => ['Pelanggan ini sudah mencapai batas maksimal penggunaan voucher ini (' . $voucher->usage_limit_per_customer . 'x).'],
                ]);
            }
        }

        // Calculate discount (supports both percentage and fixed nominal vouchers)
        $isFixed = strtolower((string) ($voucher->discount_type ?? '')) === 'fixed'
            || (((float) ($voucher->discount_amount ?? $voucher->discount_value ?? 0) > 0)
                && (float) ($voucher->discount_percentage ?? 0) <= 0);

        if ($isFixed) {
            $fixedBase = (float) ($voucher->discount_amount ?? $voucher->discount_value ?? 0);
            if ($fixedBase <= 0 && (float) ($voucher->discount_percentage ?? 0) > 0) {
                $fixedBase = (float) $voucher->discount_percentage;
            }
            $nominalDiscount = $fixedBase;
        } else {
            $pct = (float) ($voucher->discount_percentage ?: ($voucher->discount_value ?? 0));
            $nominalDiscount = $subtotal * ($pct / 100.0);

            // Apply discount cap if set
            if ($voucher->max_discount_cap !== null && (float) $voucher->max_discount_cap > 0 && $nominalDiscount > (float) $voucher->max_discount_cap) {
                $nominalDiscount = (float) $voucher->max_discount_cap;
            }
        }

        // Cap discount at subtotal so net payable is never negative
        $nominalDiscount = min($subtotal, max(0.0, round($nominalDiscount, 2)));
        $finalPayable = max(0.0, round($subtotal - $nominalDiscount, 2));

        return [
            'valid' => true,
            'voucher_id' => $voucher->id,
            'code' => $voucher->code,
            'name' => $voucher->name,
            'discount_type' => $isFixed ? 'fixed' : 'percentage',
            'discount_percentage' => (float) $voucher->discount_percentage,
            'min_transaction_amount' => (float) $voucher->min_transaction_amount,
            'calculated_discount' => round($nominalDiscount, 2),
            'discount_amount' => round($nominalDiscount, 2),
            'final_payable' => round($finalPayable, 2),
        ];
    }

    /**
     * Generate thermal ESC/POS payload & structure for printing physical voucher slips with 2D Barcode.
     */
    public function generateThermalSlipPayload(Voucher $voucher, ?Affiliate $affiliate = null): array
    {
        $shopName = 'SEWAKASIR';
        $branchName = $affiliate ? $affiliate->name : ($voucher->affiliate ? $voucher->affiliate->name : 'Semua Cabang SewaKasir');
        $validUntil = $voucher->end_at->format('d M Y');
        $minBelanja = 'Rp ' . number_format((float)$voucher->min_transaction_amount, 0, ',', '.');
        $diskonText = number_format((float)$voucher->discount_percentage, 0) . '% OFF';

        // Human readable preview lines for mobile UI
        $textPreview = [
            'center' => [
                $shopName,
                $branchName,
                '================================',
                'VOUCHER DISKON SPESIAL',
                '*** ' . $diskonText . ' ***',
                '================================',
            ],
            'details' => [
                'Kode Voucher' => $voucher->code,
                'Min. Belanja' => $minBelanja,
                'Berlaku s/d' => $validUntil,
            ],
            'barcode' => [
                'type' => $voucher->barcode_type, // 'qr_code' or 'datamatrix'
                'data' => $voucher->code,
                'size' => 6, // ESC/POS module size
            ],
            'footer' => [
                '* Tunjukkan slip voucher fisik ini atau scan QR Code di kasir saat transaksi sewa.',
                'Terima kasih telah mempercayai SewaKasir!',
            ]
        ];

        // ESC/POS Command stream bytes (hex representation)
        // ESC @ (init), ESC a 1 (center align), GS ( k (QR code), LF, ESC d 3 (feed 3 lines), GS V 0 (cut)
        $escposCommands = [
            'init' => "\x1B\x40",
            'center_align' => "\x1B\x61\x01",
            'bold_on' => "\x1B\x45\x01",
            'bold_off' => "\x1B\x45\x00",
            'cut_paper' => "\x1D\x56\x00",
            'qr_data' => $voucher->code,
        ];

        return [
            'voucher_code' => $voucher->code,
            'barcode_format' => $voucher->barcode_type,
            'qr_payload' => $voucher->code,
            'preview' => $textPreview,
            'escpos_metadata' => [
                'feed_lines' => 3,
                'auto_cut' => true,
                'module_size' => 6,
            ],
        ];
    }
}
