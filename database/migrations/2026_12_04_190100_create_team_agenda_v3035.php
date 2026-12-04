<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ec_agenda_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->string('account_key', 64);
            $table->string('label', 255);
            $table->text('secret');
            $table->timestamps();
            $table->unique(['user_id', 'provider', 'account_key']);
        });
        Schema::create('ec_agenda_calendars', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('ec_agenda_accounts')->cascadeOnDelete();
            $table->string('remote_key', 64);
            $table->text('remote_id');
            $table->string('name', 255);
            $table->string('timezone', 100)->default('America/Sao_Paulo');
            // off: not imported; personal: owner only; busy: team sees times; details: team sees non-private titles.
            $table->string('sharing', 12)->default('off');
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('window_start')->nullable();
            $table->timestamp('window_end')->nullable();
            $table->boolean('sync_failed')->default(false);
            $table->timestamps();
            $table->unique(['account_id', 'remote_key']);
        });
        Schema::create('ec_agenda_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('calendar_id')->constrained('ec_agenda_calendars')->cascadeOnDelete();
            $table->string('remote_key', 64);
            $table->string('title', 255);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->boolean('all_day');
            $table->boolean('private');
            $table->boolean('busy');
            $table->unique(['calendar_id', 'remote_key']);
            $table->index(['starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ec_agenda_events');
        Schema::dropIfExists('ec_agenda_calendars');
        Schema::dropIfExists('ec_agenda_accounts');
    }
};
