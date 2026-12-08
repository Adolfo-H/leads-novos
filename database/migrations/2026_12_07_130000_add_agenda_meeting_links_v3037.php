<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ec_agenda_events', function (Blueprint $table): void {
            $table->text('join_url_encrypted')->nullable();
        });
        Schema::table('ec_agenda_calendars', function (Blueprint $table): void {
            $table->boolean('share_meeting_links')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('ec_agenda_events', function (Blueprint $table): void {
            $table->dropColumn('join_url_encrypted');
        });
        Schema::table('ec_agenda_calendars', function (Blueprint $table): void {
            $table->dropColumn('share_meeting_links');
        });
    }
};
