<?php

use App\Http\Controllers\BreakdownController;
use App\Http\Controllers\BreakdownTransactionClassificationController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CategoryArchivalController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DataSourceController;
use App\Http\Controllers\DebtController;
use App\Http\Controllers\DebtEntryController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InlineCategoryController;
use App\Http\Controllers\MerchantRuleController;
use App\Http\Controllers\PlanningExchangeRateController;
use App\Http\Controllers\ReceiptBreakdownController;
use App\Http\Controllers\RecurringOccurrenceController;
use App\Http\Controllers\ReviewQueueController;
use App\Http\Controllers\StatementImportController;
use App\Http\Controllers\StatementImportPreviewController;
use App\Http\Controllers\StatementMovementClassificationController;
use App\Http\Controllers\TransactionCategoryController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TransactionVoidController;
use App\Http\Controllers\TransactionYearlyPaymentController;
use App\Http\Controllers\TrendsController;
use App\Http\Controllers\YearlyPaymentController;
use App\Http\Controllers\YearlyPaymentStateController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)
    ->middleware('auth')
    ->name('home');

Route::middleware(['auth'])->group(function () {
    Route::get('budgets', [BudgetController::class, 'index'])->name('budgets.index');
    Route::put('budgets/categories/{category}/group', [BudgetController::class, 'classify'])->whereNumber('category')->name('budgets.classify');
    Route::post('budgets', [BudgetController::class, 'store'])->name('budgets.store');
    Route::put('budgets/{budget}', [BudgetController::class, 'update'])->whereNumber('budget')->name('budgets.update');
    Route::delete('budgets/{budget}', [BudgetController::class, 'destroy'])->whereNumber('budget')->name('budgets.destroy');
    Route::put('debts/{debt}/plan', [DebtController::class, 'adjust'])->name('debts.adjust');
    Route::post('debts/{debt}/settle', [DebtController::class, 'settle'])->name('debts.settle');
    Route::post('debts/{debt}/entries', [DebtEntryController::class, 'store'])->name('debts.entries.store');
    Route::put('debts/{debt}/entries/{entry}', [DebtEntryController::class, 'update'])->name('debts.entries.update');
    Route::get('debts/{debt}/transactions', [DebtController::class, 'transactions'])->name('debts.transactions');
    Route::resource('debts', DebtController::class)->only(['index', 'store', 'show', 'update']);
    Route::get('yearly-payments', [YearlyPaymentController::class, 'legacy']);
    Route::get('recurring-expenses/{yearly_payment}/matches', [YearlyPaymentController::class, 'matches'])->name('yearly_payments.matches');
    Route::put('recurring-expenses/{yearly_payment}/occurrences', RecurringOccurrenceController::class)->name('yearly_payments.occurrences.update');
    Route::put('recurring-expenses/planning-rate', [PlanningExchangeRateController::class, 'update'])->name('yearly_payments.planning_rate.update');
    Route::put('recurring-expenses/{yearly_payment}/state', [YearlyPaymentStateController::class, 'update'])->name('yearly_payments.state.update');
    Route::resource('recurring-expenses', YearlyPaymentController::class)
        ->parameters(['recurring-expenses' => 'yearly_payment'])
        ->only(['index', 'store', 'update'])
        ->names(['index' => 'yearly_payments.index', 'store' => 'yearly_payments.store', 'update' => 'yearly_payments.update']);
    Route::get('breakdown', BreakdownController::class)->name('breakdown.index');
    Route::get('trends', TrendsController::class)->name('trends.index');
    Route::get('data-sources/gmail', DataSourceController::class)->name('data_sources.gmail');
    Route::put(
        'breakdown/transactions/{transaction}/classification',
        [BreakdownTransactionClassificationController::class, 'update'],
    )->name('breakdown.transactions.classification.update');
    Route::get('transactions/{transaction}/yearly-payment', [TransactionYearlyPaymentController::class, 'show'])->name('transactions.yearly_payment.show');
    Route::post('transactions/{transaction}/yearly-payment', [TransactionYearlyPaymentController::class, 'store'])->name('transactions.yearly_payment.store');
    Route::resource('transactions', TransactionController::class)
        ->only(['index', 'store', 'update']);
    Route::resource('statement-imports', StatementImportController::class)
        ->only(['index', 'create', 'store', 'show'])
        ->names([
            'index' => 'statement_imports.index',
            'create' => 'statement_imports.create',
            'store' => 'statement_imports.store',
            'show' => 'statement_imports.show',
        ]);
    Route::post('statement-import-previews', [StatementImportPreviewController::class, 'store'])
        ->name('statement_import_previews.store');
    Route::put(
        'statement-imports/{statement_import}/movements/{movement}/classification',
        [StatementMovementClassificationController::class, 'update'],
    )->scopeBindings()->name('statement_imports.movements.classification.update');
    Route::resource('merchant-rules', MerchantRuleController::class)
        ->only(['index', 'store', 'update', 'destroy'])
        ->names([
            'index' => 'merchant_rules.index',
            'store' => 'merchant_rules.store',
            'update' => 'merchant_rules.update',
            'destroy' => 'merchant_rules.destroy',
        ]);
    Route::get('merchant-rules/matches', [MerchantRuleController::class, 'matches'])
        ->name('merchant_rules.matches');
    Route::get('merchant-rules/{merchant_rule}/matches', [MerchantRuleController::class, 'ruleMatches'])
        ->name('merchant_rules.rule_matches');
    Route::post('merchant-rules/{merchant_rule}/apply-existing', [MerchantRuleController::class, 'applyExisting'])
        ->name('merchant_rules.apply_existing');
    Route::post('transactions/{transaction}/void', [TransactionVoidController::class, 'store'])
        ->name('transactions.void.store');
    Route::delete('transactions/{transaction}/void', [TransactionVoidController::class, 'destroy'])
        ->name('transactions.void.destroy');
    Route::put('transactions/{transaction}/receipt-breakdown', [ReceiptBreakdownController::class, 'update'])
        ->name('transactions.receipt_breakdowns.update');
    Route::delete('transactions/{transaction}/receipt-breakdown', [ReceiptBreakdownController::class, 'destroy'])
        ->name('transactions.receipt_breakdowns.destroy');
    Route::put('transactions/{transaction}/category', [TransactionCategoryController::class, 'update'])
        ->name('transactions.category.update');
    Route::resource('categories', CategoryController::class)
        ->only(['index', 'store', 'update']);
    Route::post('categories/inline', [InlineCategoryController::class, 'store'])
        ->name('categories.inline.store');
    Route::post('categories/{category}/archival', [CategoryArchivalController::class, 'store'])
        ->name('categories.archival.store');
    Route::delete('categories/{category}/archival', [CategoryArchivalController::class, 'destroy'])
        ->name('categories.archival.destroy');
    Route::get('review-queue', ReviewQueueController::class)
        ->name('review_queue.index');
});

require __DIR__.'/settings.php';
