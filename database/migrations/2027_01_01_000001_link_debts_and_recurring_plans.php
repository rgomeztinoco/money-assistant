<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debts', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('repayment_mode')->nullable();
            $table->foreignId('purchase_id')->nullable()->unique()->constrained('transactions')->restrictOnDelete();
        });
        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->foreignId('debt_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('plan_type')->default('obligation');
            $table->string('payment_method')->default('direct');
            $table->string('card_label')->nullable();
            $table->date('ends_on')->nullable();
            $table->integer('occurrence_count')->nullable();
            $table->bigInteger('final_amount_minor')->nullable();
        });
        Schema::table('recurring_expense_occurrences', function (Blueprint $table) {
            $table->bigInteger('amount_minor')->nullable();
        });
        Schema::table('debt_entries', function (Blueprint $table) {
            $table->boolean('split_known')->default(true);
            $table->foreignId('card_payment_id')->nullable()->constrained('transactions')->restrictOnDelete();
            $table->json('installments')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('debt_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('card_payment_id');
            $table->dropColumn(['split_known', 'installments']);
        });
        Schema::table('recurring_expense_occurrences', fn (Blueprint $table) => $table->dropColumn('amount_minor'));
        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('debt_id');
            $table->dropColumn(['plan_type', 'payment_method', 'card_label', 'ends_on', 'occurrence_count', 'final_amount_minor']);
        });
        Schema::table('debts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropConstrainedForeignId('purchase_id');
            $table->dropColumn('repayment_mode');
        });
    }
};
