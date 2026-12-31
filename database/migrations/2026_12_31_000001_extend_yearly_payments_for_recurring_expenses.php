<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('yearly_payments', 'recurring_expenses');
        $this->renameTransactionLink('yearly_payment', 'recurring_expense');

        Schema::table('recurring_expenses', function (Blueprint $table): void {
            $table->string('frequency')->default('yearly');
            $table->date('paused_on')->nullable();
            $table->date('first_due_on')->nullable();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('merchant')->nullable();
        });

        Schema::create('recurring_expense_occurrences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recurring_expense_id')->constrained()->cascadeOnDelete();
            $table->date('scheduled_on');
            $table->date('rescheduled_to')->nullable();
            $table->boolean('skipped')->default(false);
            $table->boolean('manual_only')->default(false);
            $table->foreignId('transaction_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->unique(['recurring_expense_id', 'scheduled_on'], 'recurring_expense_occurrences_expense_date_unique');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_expense_occurrences');
        Schema::table('recurring_expenses', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('category_id');
            $table->dropColumn(['frequency', 'paused_on', 'first_due_on', 'merchant']);
        });

        $this->renameTransactionLink('recurring_expense', 'yearly_payment');
        Schema::rename('recurring_expenses', 'yearly_payments');
    }

    private function renameTransactionLink(string $from, string $to): void
    {
        Schema::table('transactions', fn (Blueprint $table) => $table->renameColumn("{$from}_id", "{$to}_id"));

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE transactions RENAME CONSTRAINT transactions_{$from}_id_foreign TO transactions_{$to}_id_foreign");
            DB::statement("ALTER INDEX transactions_{$from}_id_index RENAME TO transactions_{$to}_id_index");
            DB::statement("ALTER TABLE recurring_expenses RENAME CONSTRAINT {$from}s_pkey TO {$to}s_pkey");
            DB::statement("ALTER TABLE recurring_expenses RENAME CONSTRAINT {$from}s_user_id_foreign TO {$to}s_user_id_foreign");
            DB::statement("ALTER INDEX {$from}s_user_id_id_index RENAME TO {$to}s_user_id_id_index");
            DB::statement("ALTER SEQUENCE {$from}s_id_seq RENAME TO {$to}s_id_seq");
        }
    }
};
