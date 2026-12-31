<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('yearly_payments', function (Blueprint $table) {
            $table->string('frequency')->default('yearly');
            $table->date('paused_on')->nullable();
            $table->date('first_due_on')->nullable();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('merchant')->nullable();
        });
        Schema::create('recurring_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('yearly_payment_id')->constrained()->cascadeOnDelete();
            $table->date('scheduled_on');
            $table->date('rescheduled_to')->nullable();
            $table->boolean('skipped')->default(false);
            $table->boolean('manual_only')->default(false);
            $table->foreignId('transaction_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->unique(['yearly_payment_id', 'scheduled_on']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_occurrences');
        Schema::table('yearly_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropColumn(['frequency', 'paused_on', 'first_due_on', 'merchant']);
        });
    }
};
