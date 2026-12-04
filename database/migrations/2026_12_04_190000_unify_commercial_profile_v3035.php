<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('commercial_role', 20)->default('manager')->change();
        });
        // Only migrate known legacy commercial accounts. Other roles remain blocked.
        DB::table('users')->where('commercial_role', 'seller')->update(['commercial_role' => 'manager']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('commercial_role', 20)->default('seller')->change();
        });
        // Never guess which accounts should be demoted. Use the protected pre-install inventory.
    }
};
