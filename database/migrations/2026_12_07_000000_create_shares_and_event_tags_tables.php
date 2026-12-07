<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tagging and personal calendar shares (spec §6/§7/§22).
     *
     * - event_tags: people tagged on an event — "friends see what they're
     *   tagged in". A tagged person whose account is linked is what a
     *   Tagged only share exposes.
     * - shares: one-way, grantor → grantee, offered and only in force once
     *   accepted (status `accepted`). An offer names an email address; the
     *   account is resolved when it exists, and an offer to an address with
     *   no account waits for one, so the grantor can't tell the difference.
     *   `person_id` is the grantor's own entry for the grantee: accepting
     *   links it (people link by consent only, §6). Ended shares (declined,
     *   revoked, left) are kept as history; a new offer is a new row.
     */
    public function up(): void
    {
        Schema::create('event_tags', function (Blueprint $table) {
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();

            $table->primary(['event_id', 'person_id']);
            $table->index('person_id');
        });

        Schema::create('shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grantor_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('grantee_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('grantee_email');
            $table->string('level', 16);
            $table->foreignId('person_id')->nullable()->constrained('people')->nullOnDelete();
            $table->string('status', 16)->default('offered');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['grantee_user_id', 'status']);
            $table->index(['grantor_user_id', 'status']);
            $table->index(['grantee_email', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shares');
        Schema::dropIfExists('event_tags');
    }
};
