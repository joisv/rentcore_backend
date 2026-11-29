<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('rental_unit_exchanges')) {
            return;
        }

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE `rental_unit_exchanges` MODIFY COLUMN `reported_issue_category` VARCHAR(64) NOT NULL");
        } else {
            Schema::table('rental_unit_exchanges', function (Blueprint $table) {
                $table->string('reported_issue_category', 64)->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Keep VARCHAR(64) to preserve universal issue category values.
    }
};
