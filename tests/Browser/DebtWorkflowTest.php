<?php

use App\Models\Category;
use App\Models\Debt;
use App\Models\DebtEntry;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function () {
    config(['inertia.ssr.enabled' => false]);
});

test('Breakdown keeps paid interest in local Category and merchant filters', function () {
    $owner = User::factory()->create();
    $category = Category::factory()->for($owner, 'owner')->create(['name' => 'Loan interest']);
    $debt = Debt::factory()->for($owner, 'owner')->create();
    $payment = Transaction::factory()->for($owner, 'owner')->pen()->create([
        'kind' => 'debt', 'direction' => 'debit', 'occurred_on' => '2026-08-05',
        'amount_minor' => 20000, 'description' => 'Bank repayment', 'category_id' => $category->id,
    ]);
    DebtEntry::factory()->for($debt)->for($payment)->create([
        'kind' => 'repayment', 'amount_minor' => 20000, 'principal_minor' => 17000,
        'interest_minor' => 3000, 'occurred_on' => '2026-08-05',
    ]);
    $this->actingAs($owner);

    $page = visit('/breakdown?period=custom&date_from=2026-08-01&date_to=2026-08-31&focus=net_spending&category='.$category->id)->resize(1280, 900);
    $page->assertSeeIn('[data-test="transaction-matching-count"]', '1 matching Transaction')
        ->assertPresent('[data-test="transaction-row-id-'.$payment->id.'"]')
        ->click('[data-test="breakdown-tab-merchants"]')
        ->assertSeeIn('[data-test="breakdown-merchant-Bank repayment"]', 'S/ 30.00')
        ->click('[data-test="breakdown-merchant-Bank repayment"]')
        ->assertSeeIn('[data-test="transaction-matching-count"]', '1 matching Transaction')
        ->assertNoJavaScriptErrors();
});

test('Breakdown includes received interest in the Income focus', function () {
    $owner = User::factory()->create();
    $debt = Debt::factory()->for($owner, 'owner')->create(['direction' => 'receivable']);
    $payment = Transaction::factory()->for($owner, 'owner')->pen()->create([
        'kind' => 'debt', 'direction' => 'credit', 'occurred_on' => '2026-08-05',
        'amount_minor' => 20000, 'description' => 'Loan repayment received',
    ]);
    DebtEntry::factory()->for($debt)->for($payment)->create([
        'kind' => 'repayment', 'amount_minor' => 20000, 'principal_minor' => 17000,
        'interest_minor' => 3000, 'occurred_on' => '2026-08-05',
    ]);
    $this->actingAs($owner);

    visit('/breakdown?period=custom&date_from=2026-08-01&date_to=2026-08-31&focus=income')
        ->assertSeeIn('[data-test="transaction-matching-count"]', '1 matching Transaction')
        ->assertPresent('[data-test="transaction-row-id-'.$payment->id.'"]')
        ->assertNoJavaScriptErrors();
});

test('debt forms record decimal balances, manual funding, and signed adjustments', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $page = visit('/debts')->resize(1280, 900)->screenshot(filename: 'debts-257-initial');
    $page->press('Add debt')->fill('#debt-name', 'Family loan')->fill('#debt-counterparty', 'Mother')->fill('#debt-opening', '100.01')->fill('#debt-opened_on', '2026-08-01')->press('Create debt')
        ->assertSee('Remaining balance')->assertSee('S/ 100.01')->assertSee('Active')->assertMissing('[role="dialog"]')
        ->click('header button:has-text("Record operation")')->assertVisible('#entry-kind')->select('#entry-kind', 'funding')->select('#entry-source', 'manual')->fill('#entry-amount', '20.02')->fill('#entry-date', '2026-08-02')->fill('#entry-detail', 'Additional borrowing')->screenshot(filename: 'debts-257-manual-form')->click('[role="dialog"] button[type="submit"]')
        ->assertSee('S/ 120.03')->assertSee('Funding')->assertMissing('[role="dialog"]')->screenshot(filename: 'debts-257-funded')
        ->click('header button:has-text("Record operation")')->assertVisible('#entry-kind')->screenshot(filename: 'debts-257-adjustment-open')->select('#entry-kind', 'adjustment')->assertSeeIn('[role="dialog"]', 'Reason')->screenshot(filename: 'debts-257-adjustment-selected')->fill('#entry-amount', '-0.03')->fill('#entry-date', '2026-08-03')->fill('#entry-detail', 'Corrected agreed balance')->screenshot(filename: 'debts-257-adjustment-form')->click('[role="dialog"] button[type="submit"]')
        ->assertSee('S/ 120.00')->assertSee('Corrected agreed balance')->assertNoJavaScriptErrors()
        ->screenshot(filename: 'debts-257-history');
});

test('Transactions assigns a full imported payment and Breakdown can edit and explicitly unlink it', function () {
    $owner = User::factory()->create();
    $debt = Debt::factory()->for($owner, 'owner')->create(['name' => 'Family loan', 'counterparty' => 'Mother', 'direction' => 'owed', 'currency' => 'PEN', 'opening_balance_minor' => 10000, 'opened_on' => '2026-08-01']);
    $payment = Transaction::factory()->for($owner, 'owner')->spending()->pen()->create(['occurred_on' => '2026-08-05', 'amount_minor' => 2501, 'description' => 'Imported repayment']);
    $this->actingAs($owner);
    $page = visit('/transactions')->resize(1280, 900);
    $page->click('[data-test="transaction-'.$payment->id.'"]')->click('[data-slot="dropdown-menu-item"]:has-text("Record as debt payment")')->select('#transaction-debt', (string) $debt->id)->press('Save Transaction')->assertSee('Transaction updated.')->assertSee('Debt')->assertNoJavaScriptErrors();
    visit('/debts/'.$debt->id)->assertSee('S/ 74.99')->screenshot(filename: 'debts-257-repayment');
    $page = visit('/breakdown?period=custom&date_from=2026-08-01&date_to=2026-08-31');
    $page->click('[data-test="breakdown-transaction-'.$payment->id.'"]')->click('[data-slot="dropdown-menu-item"]:has-text("Edit")')->assertSelected('#transaction-debt', (string) $debt->id)->fill('#transaction-amount', '30.02')->assertValue('#debt-principal', '30.02')->fill('#transaction-description', 'Corrected repayment description')->press('Save Transaction')->assertSee('Transaction updated.')->assertMissing('[role="dialog"]')
        ->click('[data-test="breakdown-transaction-'.$payment->id.'"]')->click('[data-slot="dropdown-menu-item"]:has-text("Edit")')->select('#transaction-kind', 'spending')->check('#transaction-unlink-debt')->press('Save Transaction')->assertMissing('[role="dialog"]')->assertNoJavaScriptErrors();
    visit('/debts/'.$debt->id)->assertSee('S/ 100.00')->assertSee('No operations recorded');
});

test('debt operations search older Transactions and edit the same payment and adjustment in place', function () {
    $owner = User::factory()->create();
    $debt = Debt::factory()->for($owner, 'owner')->create(['name' => 'Family loan', 'counterparty' => 'Mother', 'direction' => 'owed', 'currency' => 'PEN', 'opening_balance_minor' => 10000, 'opened_on' => '2026-01-01']);
    $old = Transaction::factory()->for($owner, 'owner')->spending()->pen()->create(['occurred_on' => '2026-01-02', 'description' => 'Historical family repayment', 'amount_minor' => 2501]);
    $recent = Transaction::factory()->count(101)->for($owner, 'owner')->spending()->pen()->create(['occurred_on' => '2026-08-01', 'description' => 'Recent unrelated payment']);
    $funding = Transaction::factory()->for($owner, 'owner')->income()->pen()->create(['occurred_on' => '2026-08-02', 'description' => 'Latest borrowing']);
    $this->actingAs($owner);

    $page = visit('/debts/'.$debt->id)->resize(1440, 900);
    $page->assertSeeIn('header [aria-label="breadcrumb"]', 'Debts')->assertSeeIn('header [aria-label="breadcrumb"]', 'Family loan')
        ->click('header button:has-text("Record operation")')->assertVisible('#entry-kind')->click('#entry-transaction')->screenshot(filename: 'debt-search-initial');
    $page->click('[cmdk-item]:has-text("Load more Transactions")')->assertVisible('[data-test="debt-transaction-'.$recent[1]->id.'"]');
    $page->keys('[aria-label="Search Transactions"]', 'Escape')->screenshot(filename: 'debt-search-after-escape')->assertVisible('#entry-kind');
    $page->select('#entry-kind', 'funding');
    $page->click('#entry-transaction')->assertVisible('[data-test="debt-transaction-'.$funding->id.'"]')->assertMissing('[data-test="debt-transaction-'.$recent[1]->id.'"]');
    $page->keys('[aria-label="Search Transactions"]', 'Escape')->select('#entry-kind', 'repayment')->click('#entry-transaction')->fill('[aria-label="Search Transactions"]', 'Historical family')
        ->click('[data-test="debt-transaction-'.$old->id.'"]');
    $page->press('Save operation')->assertMissing('[role="dialog"]')->assertSee('S/ 74.99');
    $page->click('[aria-label="Edit Historical family repayment"]')->assertVisible('#entry-amount')->fill('#entry-amount', '30.02')->fill('#entry-date', '2026-01-03')->fill('#entry-detail', 'Corrected historical payment')->press('Save changes')
        ->assertMissing('[role="dialog"]')->assertSee('S/ 69.98')->assertSee('Corrected historical payment')->assertNoJavaScriptErrors()->screenshot(filename: 'debts-reviewed-detail');
    $this->assertDatabaseCount('transactions', 103);
    $this->assertDatabaseHas('transactions', ['id' => $old->id, 'amount_minor' => 3002, 'description' => 'Corrected historical payment']);

    $page->click('header button:has-text("Record operation")')->assertVisible('#entry-kind')->select('#entry-kind', 'adjustment')->fill('#entry-amount', '-0.03')->fill('#entry-date', '2026-01-04')->fill('#entry-detail', 'Agreed correction')->press('Save operation')->assertMissing('[role="dialog"]')
        ->click('[aria-label="Edit Agreed correction"]')->assertVisible('#entry-amount')->fill('#entry-amount', '-0.02')->fill('#entry-detail', 'Revised correction')->press('Save changes')->assertMissing('[role="dialog"]')->assertSee('S/ 69.96')->assertSee('Revised correction')->assertNoJavaScriptErrors();
});

test('debt summaries keep currencies separate while tables filter and scroll within the desktop workspace', function () {
    $owner = User::factory()->create();
    $debt = Debt::factory()->for($owner, 'owner')->create(['name' => 'Family loan', 'counterparty' => 'Mother', 'direction' => 'owed', 'currency' => 'PEN', 'opening_balance_minor' => 10001, 'monthly_target_minor' => 2500, 'opened_on' => '2026-01-01']);
    $receivable = Debt::factory()->for($owner, 'owner')->create(['name' => 'USD receivable', 'direction' => 'receivable', 'currency' => 'USD', 'opening_balance_minor' => 2502, 'monthly_target_minor' => 1000, 'opened_on' => '2026-01-01']);
    Debt::factory()->for($owner, 'owner')->create(['name' => 'Settled loan', 'direction' => 'owed', 'currency' => 'PEN', 'opening_balance_minor' => 0, 'monthly_target_minor' => 9999]);
    Debt::factory()->count(30)->for($owner, 'owner')->create(['direction' => 'owed', 'currency' => 'PEN', 'opening_balance_minor' => 1]);
    DebtEntry::factory()->count(40)->for($debt)->create(['kind' => 'adjustment', 'transaction_id' => null, 'amount_minor' => 1, 'occurred_on' => '2026-01-02']);
    $today = now(config('app.reporting_timezone'))->toDateString();
    $payment = Transaction::factory()->for($owner, 'owner')->pen()->create(['kind' => 'debt', 'direction' => 'debit', 'occurred_on' => $today, 'amount_minor' => 1000]);
    DebtEntry::factory()->for($debt)->for($payment)->create(['kind' => 'repayment', 'amount_minor' => 1000, 'principal_minor' => 1000, 'occurred_on' => $today]);
    $collection = Transaction::factory()->for($owner, 'owner')->usd()->create(['kind' => 'debt', 'direction' => 'credit', 'occurred_on' => $today, 'amount_minor' => 400]);
    DebtEntry::factory()->for($receivable)->for($collection, 'transaction')->create(['kind' => 'repayment', 'amount_minor' => 400, 'principal_minor' => 400, 'occurred_on' => $today]);
    $this->actingAs($owner);

    $page = visit('/debts')->resize(1440, 900);
    $page->assertSeeIn('[data-test="owed-PEN"]', 'S/ 90.71')->assertSeeIn('[data-test="receivable-USD"]', '$ 21.02')->assertDontSee('Settled loan')
        ->assertSeeIn('[data-test="outgoingTarget-PEN"]', 'S/ 25.00')->assertSeeIn('[data-test="incomingTarget-USD"]', '$ 10.00')
        ->assertSeeIn('[data-test="paid-PEN"]', 'S/ 10.00 paid')->assertSeeIn('[data-test="collected-USD"]', '$ 4.00 collected')
        ->assertScript('() => document.documentElement.scrollHeight <= window.innerHeight + 1')
        ->assertScript('() => { const table = document.querySelector(\'[data-test="debt-list"]\'); return table.scrollHeight > table.clientHeight; }')
        ->fill('[aria-label="Search debts"]', 'family')->assertSee('Family loan')->assertDontSee('USD receivable')->fill('[aria-label="Search debts"]', '')
        ->click('[role="tab"]:has-text("Settled")')->assertSee('Settled loan')->assertDontSee('Family loan')->click('[role="tab"]:has-text("Active")')->screenshot(filename: 'debts-reviewed-index')
        ->click('a:has-text("Family loan")')->assertSee('History')->assertScript('() => document.documentElement.scrollHeight <= window.innerHeight + 1')
        ->assertScript('() => { const table = document.querySelector(\'[data-test="debt-history"]\'); return table.scrollHeight > table.clientHeight; }')->assertNoJavaScriptErrors()->screenshot(filename: 'debts-reviewed-history-scroll');
    $page->resize(390, 844)->assertSee('Family loan')->assertVisible('header button:has-text("Record operation")')->assertNoJavaScriptErrors()->screenshot(filename: 'debts-reviewed-mobile');
});

test('the Transaction editor derives debt operations from the recorded money direction', function (string $direction, string $debtDirection, string $operation, string $label) {
    $owner = User::factory()->create();
    $debt = Debt::factory()->for($owner, 'owner')->create(['direction' => $debtDirection, 'currency' => 'PEN', 'opening_balance_minor' => 10000, 'opened_on' => '2026-08-01']);
    $other = Debt::factory()->for($owner, 'owner')->create(['direction' => $debtDirection === 'owed' ? 'receivable' : 'owed', 'currency' => 'PEN', 'opened_on' => '2026-08-01']);
    $payment = Transaction::factory()->for($owner, 'owner')->pen()->create(['kind' => $direction === 'debit' ? 'spending' : 'income', 'direction' => $direction, 'amount_minor' => 2500, 'occurred_on' => '2026-08-02']);
    $this->actingAs($owner);

    $page = visit('/transactions')->resize(1280, 900);
    $page->click('[data-test="transaction-'.$payment->id.'"]')->click('[data-slot="dropdown-menu-item"]:has-text("Edit")')
        ->select('#transaction-kind', 'debt')->assertMissing('#transaction-direction')->assertMissing('#transaction-debt-operation')
        ->select('#transaction-debt', (string) $other->id)->assertValue('input[name="debt_entry_kind"]', $operation === 'funding' ? 'repayment' : 'funding')
        ->select('#transaction-debt', (string) $debt->id)->assertSeeIn('#transaction-debt-direction', $label)
        ->assertAttribute('#transaction-debt', 'aria-describedby', 'transaction-debt-direction')
        ->assertMissing('#transaction-amount[aria-describedby="transaction-debt-direction"]')
        ->assertValue('input[name="direction"]', $direction)->assertValue('input[name="debt_entry_kind"]', $operation)
        ->press('Save Transaction')->assertSee('Transaction updated.')->assertMissing('[role="dialog"]')->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('transactions', ['id' => $payment->id, 'direction' => $direction, 'kind' => 'debt', 'amount_minor' => 2500]);
    $this->assertDatabaseHas('debt_entries', ['transaction_id' => $payment->id, 'debt_id' => $debt->id, 'kind' => $operation]);
})->with([
    'repayment made' => ['debit', 'owed', 'repayment', 'Money out · Repayment'],
    'collection' => ['credit', 'receivable', 'repayment', 'Money in · Collection'],
    'borrowing' => ['credit', 'owed', 'funding', 'Money in · Additional borrowing'],
    'lending' => ['debit', 'receivable', 'funding', 'Money out · Additional lending'],
]);

test('the debt adjustment form explains the zero floor and accepts exact settlement', function () {
    $owner = User::factory()->create();
    $debt = Debt::factory()->for($owner, 'owner')->create(['direction' => 'receivable', 'currency' => 'PEN', 'opening_balance_minor' => 10000, 'opened_on' => '2026-08-01']);
    $this->actingAs($owner);

    $page = visit('/debts/'.$debt->id)->resize(1280, 900);
    $page->click('header button:has-text("Record operation")')->select('#entry-kind', 'adjustment')
        ->fill('#entry-amount', '-150')->fill('#entry-date', '2026-08-02')->fill('#entry-detail', 'Agreed correction')->press('Save operation')
        ->assertSeeIn('[role="dialog"]', 'This change would leave the debt balance below zero.')
        ->assertSee('S/ 100.00')->fill('#entry-amount', '-100')->press('Save operation')
        ->assertMissing('[role="dialog"]')->assertSee('S/ 0.00')->assertSee('Settled')->assertNoJavaScriptErrors();

    $this->assertDatabaseCount('transactions', 0);
    $this->assertDatabaseCount('debt_entries', 1);
    $this->assertDatabaseHas('debt_entries', ['debt_id' => $debt->id, 'amount_minor' => -10000]);
});

test('the USD Transaction picker fits its trigger and stays usable inside the operation dialog', function (int $width, int $height) {
    $owner = User::factory()->create();
    $debt = Debt::factory()->for($owner, 'owner')->create(['direction' => 'receivable', 'currency' => 'USD', 'opening_balance_minor' => 0, 'opened_on' => '2026-03-01']);
    $payment = Transaction::factory()->for($owner, 'owner')->spending()->usd()->create(['occurred_on' => '2026-09-26', 'description' => 'USD lending with a long description that must fit the available picker width', 'amount_minor' => 2500]);
    Transaction::factory()->count(15)->for($owner, 'owner')->spending()->usd()->create(['occurred_on' => '2026-09-25', 'amount_minor' => 100]);
    $this->actingAs($owner);

    $page = visit('/debts/'.$debt->id)->resize($width, $height);
    $page->click('header button:has-text("Record operation")')
        ->assertSeeIn('#entry-transaction-filters', 'USD · Money in · From 1 Mar 2026')->click('#entry-transaction')->assertSee('No Transactions match these filters.')
        ->keys('[aria-label="Search Transactions"]', 'Escape')->select('#entry-kind', 'funding')
        ->assertSeeIn('#entry-transaction-filters', 'USD · Money out · From 1 Mar 2026')->click('#entry-transaction')
        ->assertVisible('[data-test="debt-transaction-'.$payment->id.'"]')
        ->assertScript('() => { const trigger = document.querySelector("#entry-transaction").getBoundingClientRect(); const popup = document.querySelector("[data-slot=popover-content]").getBoundingClientRect(); return Math.abs(trigger.width - popup.width) <= 1; }')
        ->assertScript('() => { const dialog = document.querySelector("[role=dialog]").getBoundingClientRect(); const popup = document.querySelector("[data-slot=popover-content]").getBoundingClientRect(); return popup.left >= dialog.left && popup.right <= dialog.right && popup.top >= dialog.top && popup.bottom <= dialog.bottom; }')
        ->fill('[aria-label="Search Transactions"]', 'USD lending')->click('[data-test="debt-transaction-'.$payment->id.'"]')
        ->assertMissing('[data-slot="popover-content"]')->press('Save operation')->assertMissing('[role="dialog"]')->assertSee('$ 25.00')->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('debt_entries', ['debt_id' => $debt->id, 'transaction_id' => $payment->id, 'kind' => 'funding', 'amount_minor' => 2500]);
})->with(['desktop' => [1280, 900], 'mobile' => [390, 844]]);
test('owner confirms interest on an existing payment and plans full monthly repayments', function () {
    $owner = User::factory()->create();
    $debt = Debt::factory()->for($owner, 'owner')->create(['name' => 'Bank loan', 'counterparty' => 'Bank', 'direction' => 'owed', 'currency' => 'PEN', 'opening_balance_minor' => 100000, 'opened_on' => '2026-08-01']);
    $payment = Transaction::factory()->for($owner, 'owner')->spending()->pen()->create(['occurred_on' => '2026-08-05', 'amount_minor' => 20000, 'description' => 'Imported bank payment']);
    $this->actingAs($owner);
    $page = visit('/debts/'.$debt->id)->resize(1280, 900);
    $page->press('Edit debt')->fill('#debt-target', '200.00')->click('[role="dialog"] button[type="submit"]')->assertMissing('[role="dialog"]')->assertSee('S/ 200.00 target')
        ->click('header button:has-text("Record operation")')->assertVisible('#entry-kind')->select('#entry-kind', 'interest_charge')->fill('#entry-amount', '30.00')->fill('#entry-date', '2026-08-04')->fill('#entry-detail', 'Confirmed bank interest')->screenshot(filename: 'debts-258-charge-form')->click('[role="dialog"] button[type="submit"]')->assertMissing('[role="dialog"]')->assertSee('S/ 1,030.00')->assertSee('Interest charge');
    $page->click('header button:has-text("Record operation")')->assertVisible('#entry-kind')
        ->assertSeeIn('label[for="debt-interest-charge"]', 'Is this interest already in the recorded debt balance?')
        ->assertSeeIn('#debt-interest-charge-description', 'The charge stays in debt history if you edit or void the payment.')
        ->select('#debt-interest-charge', '1')->select('#entry-kind', 'funding')->select('#entry-kind', 'repayment')->assertSelected('#debt-interest-charge', '1')->screenshot(filename: 'debts-258-retained-interest-selector')->select('#debt-interest-charge', '0')->click('#entry-transaction')->click('[data-test="debt-transaction-'.$payment->id.'"]')->fill('#debt-principal', '169.99')->fill('#debt-interest', '30.00')->click('[role="dialog"] button[type="submit"]')->assertSee('Principal plus interest must equal the full posted amount.')
        ->fill('#debt-principal', '170.00')->screenshot(filename: 'debts-258-payment-form')->click('[role="dialog"] button[type="submit"]')->assertMissing('[role="dialog"]')->assertSee('S/ 830.00')->assertSee('Principal S/ 170.00')->assertSee('Interest S/ 30.00')->assertNoJavaScriptErrors()->screenshot(filename: 'debts-258-history');
    visit('/?period=custom&date_from=2026-08-01&date_to=2026-08-31')->resize(1280, 900)->assertSeeIn('[data-test="home-debt-summary"]', 'S/ 830.00')->assertNoJavaScriptErrors()->screenshot(filename: 'debts-258-home');
    visit('/debts')->resize(1280, 900)->assertSee('Monthly target')->assertSee('S/ 200.00')->assertSee('paid this month')->assertNoJavaScriptErrors()->screenshot(filename: 'debts-258-targets-index');
});

test('Breakdown labels and summarizes each debt movement by its operation', function (string $debtDirection, string $operation, string $label, string $summaryKey) {
    $owner = User::factory()->create();
    $debt = Debt::factory()->for($owner, 'owner')->create(['direction' => $debtDirection, 'currency' => 'PEN', 'opening_balance_minor' => 200000, 'opened_on' => '2026-10-01']);
    $this->actingAs($owner)->post('/debts/'.$debt->id.'/entries', ['kind' => $operation, 'occurred_on' => '2026-10-16', 'amount' => '1500.01', 'description' => 'Posted debt movement'])->assertSessionHasNoErrors();
    $transactionId = $debt->entries()->sole()->transaction_id;

    $page = visit('/breakdown?period=custom&date_from=2026-10-01&date_to=2026-10-31')->resize(1280, 900);
    $page->assertSeeIn('tr:has([data-test="transaction-row-id-'.$transactionId.'"])', $label)
        ->assertSeeIn('[data-test="'.$summaryKey.'-PEN"]', 'S/ 1,500.01')
        ->assertScript('() => document.documentElement.scrollHeight <= window.innerHeight + 1')->assertNoJavaScriptErrors()->screenshot(filename: 'breakdown-debt-'.$label);
})->with([
    'borrowing' => ['owed', 'funding', 'Borrowing', 'borrowed'],
    'lending' => ['receivable', 'funding', 'Lending', 'lent'],
    'repayment' => ['owed', 'repayment', 'Repayment', 'payments-made'],
    'collection' => ['receivable', 'repayment', 'Collection', 'payments-received'],
]);
