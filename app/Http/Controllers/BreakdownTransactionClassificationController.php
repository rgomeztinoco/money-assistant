<?php

namespace App\Http\Controllers;

use App\Actions\Breakdown\ClassifyBreakdownTransaction;
use App\Http\Requests\UpdateBreakdownTransactionClassificationRequest;
use App\IncomeSource;
use App\Models\Transaction;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class BreakdownTransactionClassificationController extends Controller
{
    public function update(
        UpdateBreakdownTransactionClassificationRequest $request,
        Transaction $transaction,
        ClassifyBreakdownTransaction $classifyBreakdownTransaction,
    ): RedirectResponse {
        $validated = $request->validated();
        $categoryId = isset($validated['category_id']) ? (int) $validated['category_id'] : null;
        $applyToMatching = (bool) ($validated['apply_to_matching'] ?? false);
        $updatedCount = $classifyBreakdownTransaction->handle(
            owner: $request->user(),
            transaction: $transaction,
            categoryId: $categoryId,
            incomeSource: isset($validated['income_source'])
                ? IncomeSource::from($validated['income_source'])
                : null,
            applyToMatching: $applyToMatching,
        );
        $offerMerchantRule = ! $applyToMatching && $categoryId !== null && $transaction->kind->supportsCategory();
        $showSource = $offerMerchantRule && url()->previousPath() === route('breakdown.index', absolute: false);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $applyToMatching
                ? trans_choice('{1} 1 matching Transaction updated; future exact matches will follow this Category.|[2,*] :count matching Transactions updated; future exact matches will follow this Category.', $updatedCount, ['count' => $updatedCount])
                : __('Classification updated.'),
            ...($showSource ? ['description' => "{$transaction->description} (#{$transaction->id})"] : []),
            ...($offerMerchantRule ? [
                'action' => [
                    'type' => 'create_merchant_rule',
                    'draft' => [
                        'source_transaction_id' => $transaction->id,
                        'merchant' => $transaction->description,
                        'category_id' => $categoryId,
                        'transaction_kind' => $transaction->kind->value,
                        'currency' => $transaction->currency->value,
                    ],
                ],
            ] : []),
        ]);

        return $this->redirectToWorkspace('breakdown.index');
    }
}
