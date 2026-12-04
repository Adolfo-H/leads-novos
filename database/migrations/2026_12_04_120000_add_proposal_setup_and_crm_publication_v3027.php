<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ec_proposals', function (Blueprint $table): void {
            $table->boolean('license_setup_waived')->default(false);
            $table->string('license_setup_reason', 240)->nullable();
            $table->boolean('crm_publish')->default(false);
        });
        Schema::create('ec_proposal_crm_publications_v3027', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('proposal_id')->unique()->constrained('ec_proposals')->restrictOnDelete();
            $table->string('company_external_id', 32);
            $table->string('selected_deal_external_id', 32)->nullable()->unique('ec_pub_v3027_selected_deal_unique');
            $table->string('deal_external_id', 32)->nullable()->unique('ec_pub_v3027_deal_unique');
            $table->string('state', 24)->default('pending');
            $table->text('plan');
            $table->string('error', 700)->nullable();
            $table->timestamps();
        });
        Schema::create('ec_proposal_crm_steps_v3027', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('publication_id')->constrained('ec_proposal_crm_publications_v3027')->restrictOnDelete();
            $table->string('step', 50);
            $table->string('state', 24)->default('pending');
            $table->string('remote_id', 32)->nullable();
            $table->string('error', 700)->nullable();
            $table->timestamps();
            $table->unique(['publication_id', 'step'], 'ec_crm_step_v3027_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ec_proposal_crm_steps_v3027');
        Schema::dropIfExists('ec_proposal_crm_publications_v3027');
        Schema::table('ec_proposals', function (Blueprint $table): void {
            $table->dropColumn(['license_setup_waived', 'license_setup_reason', 'crm_publish']);
        });
    }
};
