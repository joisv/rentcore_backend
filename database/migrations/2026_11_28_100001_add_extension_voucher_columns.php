<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            if (!Schema::hasColumn('vouchers', 'discount_type')) {
                $table->string('discount_type', 20)->default('percentage')->after('description');
            }
            if (!Schema::hasColumn('vouchers', 'discount_value')) {
                $table->decimal('discount_value', 12, 2)->nullable()->after('discount_type');
            }
            if (!Schema::hasColumn('vouchers', 'discount_amount')) {
                $table->decimal('discount_amount', 12, 2)->nullable()->after('discount_value');
            }
        });

        Schema::table('rental_extensions', function (Blueprint $table) {
            if (!Schema::hasColumn('rental_extensions', 'voucher_id')) {
                $table->foreignId('voucher_id')
                    ->nullable()
                    ->after('additional_fee')
                    ->constrained('vouchers')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('rental_extensions', 'voucher_code')) {
                $table->string('voucher_code', 50)->nullable()->after('voucher_id');
            }
            if (!Schema::hasColumn('rental_extensions', 'extension_subtotal')) {
                $table->decimal('extension_subtotal', 12, 2)->nullable()->after('voucher_code');
            }
            if (!Schema::hasColumn('rental_extensions', 'discount_amount')) {
                $table->decimal('discount_amount', 12, 2)->default(0.00)->after('extension_subtotal');
            }
            if (!Schema::hasColumn('rental_extensions', 'net_extension_amount')) {
                $table->decimal('net_extension_amount', 12, 2)->nullable()->after('discount_amount');
            }
        });

        Schema::table('payment_transactions', function (Blueprint $table) {
            if (!Schema::hasColumn('payment_transactions', 'voucher_id')) {
                $table->foreignId('voucher_id')
                    ->nullable()
                    ->after('amount')
                    ->constrained('vouchers')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('payment_transactions', 'voucher_code')) {
                $table->string('voucher_code', 50)->nullable()->after('voucher_id');
            }
            if (!Schema::hasColumn('payment_transactions', 'extension_subtotal')) {
                $table->decimal('extension_subtotal', 12, 2)->nullable()->after('voucher_code');
            }
            if (!Schema::hasColumn('payment_transactions', 'discount_amount')) {
                $table->decimal('discount_amount', 12, 2)->default(0.00)->after('extension_subtotal');
            }
            if (!Schema::hasColumn('payment_transactions', 'net_extension_amount')) {
                $table->decimal('net_extension_amount', 12, 2)->nullable()->after('discount_amount');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table) {
            if (Schema::hasColumn('payment_transactions', 'voucher_id')) {
                $table->dropForeign(['voucher_id']);
            }
            $cols = array_filter([
                'voucher_id',
                'voucher_code',
                'extension_subtotal',
                'discount_amount',
                'net_extension_amount',
            ], fn ($c) => Schema::hasColumn('payment_transactions', $c));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('rental_extensions', function (Blueprint $table) {
            if (Schema::hasColumn('rental_extensions', 'voucher_id')) {
                $table->dropForeign(['voucher_id']);
            }
            $cols = array_filter([
                'voucher_id',
                'voucher_code',
                'extension_subtotal',
                'discount_amount',
                'net_extension_amount',
            ], fn ($c) => Schema::hasColumn('rental_extensions', $c));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('vouchers', function (Blueprint $table) {
            $cols = array_filter([
                'discount_type',
                'discount_value',
                'discount_amount',
            ], fn ($c) => Schema::hasColumn('vouchers', $c));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
