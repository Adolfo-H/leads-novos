<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ec_proposal_events', function (Blueprint $table): void {
            // Latest event of a proposal and latest event of a specific type.
            $table->index(['proposal_id', 'id'], 'ec_prop_event_latest_v3020');
            $table->index(['proposal_id', 'event', 'id'], 'ec_prop_event_type_v3020');
        });
        Schema::table('ec_proposals', function (Blueprint $table): void {
            // PostgreSQL does not automatically index the referencing FK.
            $table->index(['parent_id', 'revision', 'id'], 'ec_prop_revision_v3020');
        });
    }

    public function down(): void
    {
        Schema::table('ec_proposals', function (Blueprint $table): void {
            $table->dropIndex('ec_prop_revision_v3020');
        });
        Schema::table('ec_proposal_events', function (Blueprint $table): void {
            $table->dropIndex('ec_prop_event_type_v3020');
            $table->dropIndex('ec_prop_event_latest_v3020');
        });
    }
};
