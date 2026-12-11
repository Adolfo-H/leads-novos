<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ec_agenda_microsoft_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('remote_id', 128)->unique();
            $table->string('email', 254);
            $table->string('mailbox_email', 254);
            $table->string('configuration_key', 64);
            $table->text('token_cipher')->nullable();
            $table->unsignedBigInteger('expires_at')->default(0);
            $table->timestamps();
        });
        Schema::create('ec_agenda_microsoft_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('remote_id', 128);
            $table->string('kind', 16);
            $table->string('state', 16);
            $table->string('event_hash', 64)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ec_agenda_microsoft_operations');
        Schema::dropIfExists('ec_agenda_microsoft_connections');
    }
};
