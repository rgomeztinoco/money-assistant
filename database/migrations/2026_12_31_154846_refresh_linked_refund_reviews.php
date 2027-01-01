<?php

use App\Actions\Ledger\RefreshRefundReviews;
use App\Models\Transaction;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $reviews = app(RefreshRefundReviews::class);
        $spending = Transaction::query()->whereHas('linkedRefunds')->with('owner')->lazyById();

        foreach ($spending as $transaction) {
            $reviews->handle($transaction->owner, $transaction);
        }
    }

    public function down(): void {}
};
