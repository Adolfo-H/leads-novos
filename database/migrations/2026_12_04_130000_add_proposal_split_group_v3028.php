<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ec_proposals', function (Blueprint $table): void {
            // These identify a common commercial request, never a revision family.
            $table->unsignedBigInteger('split_group_v3028')->nullable()->index();
            $table->unsignedBigInteger('related_license_v3028')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('ec_proposals', function (Blueprint $table): void {
            $table->dropIndex(['split_group_v3028']);
            $table->dropIndex(['related_license_v3028']);
            $table->dropColumn(['split_group_v3028', 'related_license_v3028']);
        });
    }
};
