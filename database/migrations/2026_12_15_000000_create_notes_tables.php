<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notes (spec §27): handwritten post-it notes between crewmates.
 *
 * - notes: one per note sent. `sketch` (canonical stroke JSON), `body` and
 *   `alt_text` are encrypted at rest (the model's `encrypted` cast), so
 *   they're `text`. Notes are never edited after sending — no updated_at —
 *   and have no date columns beyond created_at on purpose: a note is a
 *   message, not a reminder (spec §1), so there's nothing to be "due".
 * - note_recipients: each recipient's own copy — seen, kept, dismissed,
 *   hidden (sender muted) and a ♥. Deleting a note for everyone deletes
 *   these with it.
 * - note_mutes: "stop showing notes from Sam". Quiet: the sender is never
 *   told.
 * - users.note_alerts: the per-user push off switch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sender_user_id')->constrained('users')->cascadeOnDelete();
            $table->text('sketch')->nullable();
            $table->text('body')->nullable();
            $table->text('alt_text')->nullable();
            $table->string('paper', 16);
            $table->string('via', 8)->default('app');
            $table->timestamp('created_at')->nullable();

            $table->index(['sender_user_id', 'created_at']);
        });

        Schema::create('note_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('note_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recipient_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('seen_at')->nullable();
            $table->timestamp('kept_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamp('hidden_at')->nullable();
            $table->string('reaction', 8)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['note_id', 'recipient_user_id']);
            $table->index(['recipient_user_id', 'dismissed_at', 'hidden_at']);
        });

        Schema::create('note_mutes', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('muted_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->primary(['user_id', 'muted_user_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('note_alerts')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('note_alerts');
        });

        Schema::dropIfExists('note_mutes');
        Schema::dropIfExists('note_recipients');
        Schema::dropIfExists('notes');
    }
};
