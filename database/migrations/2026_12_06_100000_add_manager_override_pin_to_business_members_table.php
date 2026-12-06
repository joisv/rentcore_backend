<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_members', function (Blueprint $table) {
            if (!Schema::hasColumn('business_members', 'manager_override_pin')) {
                $table->string('manager_override_pin')->nullable()->after('role');
            }
        });

        // Backfill existing user-level PIN hashes into their business memberships
        DB::table('users')
            ->whereNotNull('manager_override_pin')
            ->select('id', 'manager_override_pin')
            ->orderBy('id')
            ->chunk(200, function ($users) {
                foreach ($users as $user) {
                    DB::table('business_members')
                        ->where('user_id', $user->id)
                        ->whereNull('manager_override_pin')
                        ->update(['manager_override_pin' => $user->manager_override_pin]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('business_members', function (Blueprint $table) {
            if (Schema::hasColumn('business_members', 'manager_override_pin')) {
                $table->dropColumn('manager_override_pin');
            }
        });
    }
};
