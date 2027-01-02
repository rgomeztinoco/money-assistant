<?php

use App\Models\Budget;
use App\Models\Category;
use App\Models\RecurringExpense;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;

test('the budgets workspace manages limits and shows progress on desktop and mobile', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-12 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);
    $dining = Category::factory()->for($owner, 'owner')->for($food, 'parent')->create(['name' => 'Dining']);
    Category::factory()->for($owner, 'owner')->create(['name' => 'Transport']);
    $transactions = Transaction::factory()->for($owner, 'owner')->pen();
    foreach ([
        [$food, '2026-08-01', 7500],
        [$dining, '2026-08-03', 13540],
        [$dining, '2026-08-09', 4320],
        [$dining, '2026-08-17', 9455],
        [$food, '2026-08-31', 6000],
    ] as [$category, $date, $amount]) {
        $transactions->for($category)->create(['occurred_on' => $date, 'amount_minor' => $amount]);
    }
    $transactions->refund()->for($food)->create(['occurred_on' => '2026-08-10', 'amount_minor' => 2125]);
    $transactions->refund()->for($dining)->create(['occurred_on' => '2026-08-21', 'amount_minor' => 1595]);
    $this->actingAs($owner);

    $page = visit('/')->resize(1280, 800)
        ->click('[data-test="nav-budgets"]')
        ->assertSee('No budget configured')
        ->assertSeeIn('[data-test="outside-spending"]', 'S/ 370.95')
        ->click('[data-test="outside-spending"]')
        ->assertSeeIn('[aria-label="Spending by category"]', 'S/ 257.20')
        ->screenshot(filename: 'budgets-start')
        ->click('[aria-label="Show outside spending for Food > Dining"]')
        ->assertSeeIn('[data-test="outside-details"]', 'S/ 257.20 spent')
        ->assertSee('Previous 12 months')
        ->click('[aria-label="Show all outside spending"]')
        ->assertSeeIn('[data-test="outside-details"]', 'S/ 370.95 spent')
        ->click('[aria-label="Set limit for Food > Dining"]')
        ->assertSeeIn('#budget-category-trigger', 'Dining')
        ->assertValue('#budget-amount', '')
        ->press('Cancel')
        ->click('[aria-label="Next month"]')
        ->assertSee('No outside spending this period.')
        ->assertSeeIn('[data-test="budget-history"]', 'S/ 370.95')
        ->click('[role="tab"]:has-text("Budgets")')->assertSee('No budget configured for September 2026 in PEN')
        ->assertPresent('header [data-test="period-controls"]')
        ->assertPresent('[data-test="budgets-context-bar"] [data-test="reporting-currency-pen"]')
        ->assertPresent('[data-test="budget-limits-header"] button')
        ->click('[aria-label="Previous month"]')
        ->assertSeeIn('[data-test="outside-details"]', 'S/ 370.95 spent')->click('[role="tab"]:has-text("Budgets")')
        ->click('Add limit')
        ->click('#budget-category-trigger')
        ->click("[data-test=\"budget-category-option-{$food->id}\"]")
        ->fill('#budget-amount', '500')
        ->click('[role="dialog"] button[type="submit"]')
        ->assertNotPresent('[role="dialog"]')
        ->assertSee('Budget limit added.')
        ->assertSeeIn('[aria-label="Budget progress"] dl', 'S/ 370.95')
        ->assertPresent('[data-test="budget-spending-chart"]')
        ->assertSeeIn('[aria-label="Budget progress"]', '74% used')
        ->assertSeeIn('[aria-label="Budget progress"]', 'Period closed')
        ->assertNotPresent('[data-test="outside-spending"]')
        ->click('Add limit')
        ->click('#budget-category-trigger')
        ->assertNotPresent("[data-test=\"budget-category-option-{$food->id}\"]")
        ->click("[data-test=\"budget-category-option-{$dining->id}\"]")
        ->fill('#budget-amount', '240.001')
        ->click('[role="dialog"] button[type="submit"]')
        ->assertSee('The amount must use currency units with at most two decimal places.')
        ->assertValue('#budget-amount', '240.001')
        ->fill('#budget-amount', '240.00')
        ->click('[role="dialog"] button[type="submit"]')
        ->assertSee('Dining')
        ->assertSee('−S/ 17.20')
        ->assertSeeIn('[aria-label="Budget progress"]', 'S/ 129.05 under budget')
        ->click('[data-test="budgets-context-bar"] button')
        ->assertScript('document.querySelectorAll(\'[data-test="budget-row"]\').length === 1')
        ->assertSeeIn('[data-test="budget-row"]', 'Food > Dining')
        ->click('[aria-label="Show budget for Food > Dining"]')
        ->assertSeeIn('[data-test="budget-details"]', 'S/ 17.20 over limit')
        ->assertSeeIn('[aria-label="Budget progress"]', '107% used')
        ->click('[data-test="budgets-context-bar"] button')
        ->click('[aria-label="Actions for Food"]')
        ->click('Edit limit')
        ->assertValue('#budget-amount', '500.00')
        ->fill('#budget-amount', '550')
        ->press('Save limit')
        ->assertSeeIn('[aria-label="Budget progress"]', 'S/ 179.05 under budget')
        ->click('USD')
        ->assertSee('No budget configured for August 2026 in USD')
        ->click('PEN')
        ->assertSeeIn('[aria-label="Budget progress"]', 'S/ 550.00');

    foreach ([
        ['Health', 20000, 8250, 5], ['Housing', 155000, 155000, 1], ['Insurance', 30000, 12850, 7],
        ['Pets', 35000, 15150, 19], ['Shopping', 40000, 37450, 14], ['Subscriptions', 25000, 19750, 24],
        ['Travel', 50000, 9200, 31], ['Utilities', 35000, 24350, 12], ['Work', 60000, 26650, 28],
    ] as [$name, $limit, $amount, $day]) {
        $category = Category::factory()->for($owner, 'owner')->create(['name' => $name]);
        Budget::factory()->for($owner, 'owner')->create([
            'month' => '2026-08', 'category_id' => $category->id, 'limit_minor' => $limit,
        ]);
        $transactions->for($category)->create(['occurred_on' => sprintf('2026-08-%02d', $day), 'amount_minor' => $amount]);
    }

    $page->refresh()
        ->assertSeeIn('[data-test="budget-details"]', 'All budgets')
        ->assertScript('document.documentElement.scrollHeight <= window.innerHeight + 1')
        ->assertScript('document.querySelector(\'[data-test="budget-scroll"]\').getBoundingClientRect().right < document.querySelector(\'[data-test="budget-details"]\').getBoundingClientRect().left')
        ->assertScript('() => { const table = document.querySelector(\'[data-test="budget-scroll"]\'); return table.scrollHeight > table.clientHeight; }')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'budgets-desktop')
        ->click('[aria-label="Show budget for Food > Dining"]')
        ->click('View in Breakdown')
        ->assertPathIs('/breakdown')
        ->assertQueryStringHas('category', (string) $dining->id)
        ->assertQueryStringHas('anchor', '2026-08-01')
        ->click('[data-test="nav-budgets"]')
        ->assertQueryStringHas('period', 'month')
        ->assertQueryStringHas('currency', 'PEN')
        ->resize(390, 844)
        ->click('[aria-label="Show budget for Food > Dining"]')
        ->assertSeeIn('[data-test="budget-details"]', 'S/ 17.20 over limit')
        ->assertSee('Cumulative spending')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->screenshot(filename: 'budgets-mobile');

    $page->click('[aria-label="Actions for Food > Dining"]')
        ->click('[role="menuitem"]:has-text("Remove limit")')
        ->press('Remove limit')
        ->assertSee('Budget limit removed.')
        ->assertNotPresent('[aria-label="Actions for Food > Dining"]')
        ->assertSeeIn('[data-test="budget-details"]', 'All budgets')
        ->click('[aria-label="Show budget for Food"]')
        ->assertSeeIn('[aria-label="Budget progress"] dl', 'S/ 370.95')
        ->click('[aria-label="Previous month"]')
        ->assertSee('No budget configured for July 2026 in PEN')
        ->click('[aria-label="Next month"]')
        ->assertSee('August 2026')
        ->click('[aria-label="Next month"]')
        ->assertSee('September 2026')
        ->assertSeeIn('[aria-label="Budget progress"]', 'S/ 5,050.00 left')
        ->assertNoJavaScriptErrors();
});
test('current budgets forecast cumulative spending, compare history and allocate the plan across category groups', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);
    $dining = Category::factory()->for($owner, 'owner')->for($food, 'parent')->create(['name' => 'Dining']);
    $this->actingAs($owner);
    foreach ([
        [$food, 'needs', 93000, 44200, 5],
        [$dining, 'wants', 31000, 18400, 11],
        ['Health', 'needs', 25000, 7800, 15],
        ['Housing', 'needs', 155000, 155000, 1],
        ['Travel', 'wants', 50000, 12400, 13],
        ['Emergency fund', 'savings', 60000, 18000, 8],
        ['Shopping', 'wants', 35000, 37100, 16],
        ['Transport', 'needs', 40000, 10300, 3],
        ['Utilities', 'needs', 30000, 14500, 7],
    ] as [$category, $group, $limit, $spent, $day]) {
        if (is_string($category)) {
            $category = Category::factory()->for($owner, 'owner')->create(['name' => $category]);
        }
        $this->put("/budgets/categories/{$category->id}/group", ['group' => $group])->assertRedirect();
        Budget::factory()->for($owner, 'owner')->create(['category_id' => $category->id, 'month' => '2026-01', 'limit_minor' => $limit]);
        $transactions = Transaction::factory()->for($owner, 'owner')->for($category)->pen();
        $transactions->create(['occurred_on' => sprintf('2026-12-%02d', $day), 'amount_minor' => $spent]);
        foreach (range(1, 11) as $month) {
            $transactions->create(['occurred_on' => sprintf('2026-%02d-10', $month), 'amount_minor' => intdiv($spent * (10 + ($month * 7) % 12), 10)]);
        }
    }

    visit('/budgets')->resize(1280, 800)
        ->assertSee('December 2026')
        ->assertSee('14 days left')
        ->assertSee('Original / week')
        ->assertSee('Remaining / week')
        ->assertSee('Forecast')
        ->assertPresent('[data-test="budget-spending-chart"] .recharts-reference-line-label, [data-test="budget-spending-chart"] .recharts-label')
        ->assertScript('document.querySelectorAll(\'[data-test="budget-spending-chart"] .recharts-line-curve\').length === 3')
        ->assertScript('() => { const card = document.querySelector(\'[data-test="budget-details"]\'); return card.scrollWidth <= card.clientWidth && card.querySelector("svg.recharts-surface").getBoundingClientRect().width > 300; }')
        ->assertDontSee('History')
        ->screenshot(filename: 'budgets-overview')
        ->click('[aria-label="Show budget for Food"]')
        ->click('History')
        ->assertSee('Previous 12 months')
        ->assertSee('Nov 2026')
        ->screenshot(filename: 'budgets-history')
        ->click('[aria-label="Show all budgets"]')
        ->assertDontSee('History')
        ->assertSee('Cumulative spending')
        ->click('Planning')
        ->assertPresent('[data-test="allocation-treemap"] rect')
        ->assertSeeIn('[data-test="budget-planning"] dl', 'S/ 600.00')
        ->screenshot(filename: 'budgets-planning')
        ->click('[aria-label="Show budget for Food"]')
        ->assertSeeIn('[data-test="budget-planning"] dl', 'S/ 620.00')
        ->assertSeeIn('[data-test="budget-planning"] dl', 'S/ 310.00')
        ->click('[role="tab"]:has-text("Groups")')
        ->select('select[aria-label="Group for Food > Dining"]', '')
        ->click('[role="tab"]:has-text("Allocation")')
        ->assertSeeIn('[data-test="budget-planning"] dl', 'S/ 930.00')
        ->click('Overview')
        ->assertSeeIn('[aria-label="Budget progress"]', 'S/ 304.00 left')
        ->assertSeeIn('[aria-label="Budget progress"]', 'S/ 210.00')
        ->assertSeeIn('[aria-label="Budget progress"]', 'S/ 152.00')
        ->assertSeeIn('[aria-label="Cumulative spending"]', 'S/ 1,141.53')
        ->click('[aria-label="Show all budgets"]')
        ->click('[aria-label="Period unit"]')
        ->click('[role="option"]:has-text("Week")')
        ->assertQueryStringHas('period', 'week')
        ->assertSee('Original / day')
        ->assertSee('Average / day')
        ->assertDontSee('Remaining / day')
        ->click('[data-test="nav-trends"]')
        ->assertQueryStringHas('period', 'week')
        ->click('[data-test="nav-budgets"]')
        ->assertQueryStringHas('period', 'week')
        ->click('[aria-label="Period unit"]')
        ->click('[role="option"]:has-text("Year")')
        ->assertQueryStringHas('period', 'year')
        ->assertSee('Original / month')
        ->click('[aria-label="Actions for Food"]')
        ->click('Edit limit')
        ->assertValue('#budget-month', '2026-12')
        ->assertValue('#budget-amount', '930.00')
        ->fill('#budget-amount', '960')
        ->press('Save limit')
        ->assertSee('Budget limit updated.')
        ->assertQueryStringHas('period', 'year')
        ->assertSee('S/ 11,190.00')
        ->assertNoJavaScriptErrors();
});

test('the shared calendar blocks an overlong range and accepts a shorter selection', function () {
    $this->actingAs(User::factory()->create());

    visit('/budgets?period=year&anchor=2026-01-01')->resize(1280, 800)
        ->click('[aria-label="Choose a custom date range"]')
        ->click('button[data-day="2025-12-31"]')
        ->assertSee('Select a range of one year or less.')
        ->assertPresent('button:disabled:has-text("Apply range")')
        ->click('button[data-day="2026-01-15"]')
        ->assertDontSee('Select a range of one year or less.')
        ->press('Apply range')
        ->assertQueryStringHas('period', 'custom')
        ->assertQueryStringHas('date_from', '2025-12-31')
        ->assertQueryStringHas('date_to', '2026-01-15')
        ->assertNoJavaScriptErrors();
});

test('a recurring payment links to a debt and explains its automatic allocation in the limit editor', function () {
    $this->travelTo(CarbonImmutable::parse('2028-03-13 18:00 UTC'));
    $owner = User::factory()->create();
    $category = Category::factory()->for($owner, 'owner')->create(['name' => 'Supplies']);
    $this->actingAs($owner)->post('/recurring-expenses', ['name' => 'Studio pass', 'amount' => '120', 'currency' => 'PEN', 'frequency' => 'monthly', 'first_due_on' => '2028-03-18', 'category_id' => $category->id])->assertSessionHasNoErrors();
    visit('/recurring-expenses')->resize(1360, 860)
        ->click('[aria-label="Actions for Studio pass"]')->click('Link to debt')
        ->assertSelected('#plan-mode', 'link')->assertValue('#debt-name', 'Studio pass')
        ->fill('#debt-opening', '360.00')->click('[role="dialog"] button[type="submit"]')
        ->assertSee('View plan · Studio pass')->assertNoJavaScriptErrors();
    visit('/budgets?month=2028-03')->resize(1360, 860)
        ->assertSee('From recurring payments')->click('[aria-label="Show budget for Supplies"]')
        ->assertDontSee('Studio pass')->assertSeeIn('[data-test="budget-details"]', 'S/ 120.00 reserved')
        ->click('Planning')->assertSeeIn('[data-test="budget-details"]', 'Studio pass')
        ->assertSeeIn('[data-test="budget-planning"]', 'View debt')
        ->click('[aria-label="Actions for Supplies"]')->click('Set limit')
        ->assertValue('#budget-amount', '120.00')->assertValue('#budget-available', '0.00')
        ->fill('#budget-available', '35')->assertValue('#budget-amount', '155.00')
        ->fill('#budget-amount', '190')->assertValue('#budget-available', '70.00')
        ->press('Save limit')->assertSee('Budget limit added.')->assertNoJavaScriptErrors();
    $this->assertDatabaseHas('budgets', ['category_id' => $category->id, 'limit_minor' => 19000]);
});

test('planning pages and searches long lists and recurring links can return to all bills', function () {
    $this->travelTo(CarbonImmutable::parse('2028-04-03 18:00 UTC'));
    $owner = User::factory()->create();
    $this->actingAs($owner);
    foreach (range(1, 8) as $i) {
        $category = Category::factory()->for($owner, 'owner')->create(['name' => 'Activity '.$i]);
        $plan = RecurringExpense::factory()->for($owner, 'owner')->create([
            'name' => 'Membership '.$i, 'frequency' => 'monthly', 'first_due_on' => '2028-04-1'.$i,
            'currency' => 'PEN', 'category_id' => $category->id, 'amount_minor' => 2600, 'occurrence_count' => 1,
            'is_active' => true,
        ]);
    }

    visit('/budgets?month=2028-04')->resize(1360, 860)
        ->assertSeeIn('[data-test="budget-details"]', 'S/ 208.00 reserved')->assertDontSee('Membership 1')
        ->click('Planning')->assertSee('Membership 1')->assertDontSee('Membership 8')
        ->assertSeeIn('[data-test="budget-planning"]', '1–5 of 8')
        ->screenshot(filename: 'budgets-payments')
        ->click('[aria-label="Next payments"]')->assertSee('Membership 8')->assertDontSee('Membership 1')
        ->fill('[aria-label="Search payments"]', 'membership 2')->assertSee('Membership 2')->assertDontSee('Membership 8')
        ->click('[role="tab"]:has-text("Groups")')
        ->assertScript('document.querySelectorAll(\'[data-test="budget-planning"] select\').length === 5')
        ->click('[aria-label="Next categories"]')->assertVisible('select[aria-label="Group for Activity 8"]')
        ->fill('[aria-label="Search categories"]', 'Activity 1')->assertVisible('select[aria-label="Group for Activity 1"]')
        ->assertMissing('select[aria-label="Group for Activity 8"]')
        ->resize(390, 844)->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->click('[role="tab"]:has-text("Payments")')->fill('[aria-label="Search payments"]', 'Membership 8')
        ->screenshot(filename: 'budgets-payments-mobile')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->click('a:has-text("Membership 8")')
        ->assertPathIs('/recurring-expenses')->assertQueryStringHas('plan', (string) $plan->id)
        ->assertSeeIn('[data-test="bill-filter"]', 'Membership 8')->assertDontSee('Membership 1')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertScript('document.querySelector(`[data-test=bill-filter]`).getBoundingClientRect().bottom <= window.innerHeight')
        ->assertSeeIn('[role="tab"]:has-text("Bills")', '1')
        ->click('Clear filter')->assertQueryStringMissing('plan')->assertQueryStringHas('tab', 'bills')
        ->assertMissing('[data-test="bill-filter"]')->assertSee('Membership 1')->assertSee('Membership 8')
        ->assertSeeIn('[role="tab"]:has-text("Bills")', '8')->assertNoJavaScriptErrors();

    visit('/recurring-expenses?plan=unavailable')
        ->assertSee('This recurring expense is unavailable.')->assertDontSee('Membership 1')
        ->click('Clear filter')->assertSee('Membership 1')->assertNoJavaScriptErrors();
});

test('a completed month shows the planned price, extra spending and expenses outside the budget', function () {
    $this->travelTo(CarbonImmutable::parse('2028-05-03 18:00 UTC'));
    $owner = User::factory()->create();
    $category = Category::factory()->for($owner, 'owner')->create(['name' => 'Home services']);
    $plan = RecurringExpense::factory()->for($owner, 'owner')->create([
        'name' => 'Garden visit', 'frequency' => 'weekly', 'first_due_on' => '2028-04-05',
        'currency' => 'PEN', 'category_id' => $category->id, 'amount_minor' => 5000,
        'occurrence_count' => 4, 'is_active' => true,
    ]);
    $charges = Transaction::factory()->for($owner, 'owner')->pen()->spending();
    foreach (['05', '12', '19', '26'] as $day) {
        $charges->for($category)->create(['amount_minor' => $day === '05' ? 6500 : 5000, 'occurred_on' => '2028-04-'.$day, 'description' => 'Garden visit', 'recurring_expense_id' => $plan->id]);
    }
    $charges->for($category)->create(['amount_minor' => 5000, 'occurred_on' => '2028-04-29', 'description' => 'Extra visit']);
    $travel = Category::factory()->for($owner, 'owner')->create(['name' => 'Travel']);
    Budget::factory()->for($owner, 'owner')->create(['category_id' => $travel->id, 'month' => '2028-04', 'limit_minor' => 30000]);
    $charges->for($travel)->create(['amount_minor' => 18000, 'occurred_on' => '2028-04-08']);
    foreach (['Repairs' => 13000, 'Gifts' => 6000, 'Books' => 5000] as $name => $amount) {
        $other = Category::factory()->for($owner, 'owner')->create(['name' => $name]);
        if ($name === 'Repairs') {
            foreach ([1 => 6500, 2 => 4200, 3 => 9500] as $month => $previous) {
                $charges->for($other)->create(['occurred_on' => '2028-0'.$month.'-16', 'amount_minor' => $previous]);
            }
        }
        $charges->for($other)->create(['occurred_on' => '2028-04-20', 'amount_minor' => $amount, 'description' => $name.' purchase']);
    }
    $charges->create(['occurred_on' => '2028-04-24', 'amount_minor' => 15000, 'category_id' => null]);
    $this->actingAs($owner);
    visit('/budgets?month=2028-04')->resize(1360, 900)
        ->assertSeeIn('[aria-label="Budget progress"]', 'S/ 55.00 under budget')
        ->assertSeeIn('[aria-label="Budget progress"]', 'S/ 835.00')
        ->assertSeeIn('[data-test="outside-spending"]', 'S/ 240.00')
        ->screenshot(filename: 'overall-spending')
        ->click('Planning')->assertSee('Budget coverage · 53%')->click('Overview')
        ->click('[data-test="outside-spending"]')->assertSeeIn('[data-test="outside-details"]', 'S/ 240.00')
        ->click('[aria-label="Show outside spending for Repairs"]')->assertSee('Repairs purchase')
        ->assertSeeIn('[data-test="outside-details"]', 'S/ 130.00 spent')
        ->screenshot(filename: 'outside-details')->click('[role="tab"]:has-text("Budgets")')
        ->click('[aria-label="Show budget for Home services"]')
        ->assertSeeIn('[aria-label="Budget progress"]', 'S/ 65.00 over limit')
        ->click('Planning')->assertSee('Expected S/ 50.00')->assertSeeIn('[data-test="budget-planning"]', 'S/ 65.00')
        ->assertSeeIn('[data-test="budget-planning"] dl', 'S/ 200.00')->assertSeeIn('[data-test="budget-planning"] dl', 'S/ 215.00')
        ->assertSeeIn('[data-test="budget-planning"] dl', 'Other spending')->assertSeeIn('[data-test="budget-planning"] dl', 'S/ 50.00')
        ->screenshot(filename: 'planned-visit')->click('Overview')
        ->click('[aria-label="Show all budgets"]')->resize(390, 844)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertScript('() => {const row = document.querySelector(`[data-test=budget-row]`); return row.querySelector(`[data-slot=badge]`).getBoundingClientRect().right <= row.cells[3].getBoundingClientRect().left;}')
        ->screenshot(filename: 'overall-spending-mobile')
        ->click('[data-test="outside-spending"]')->assertSeeIn('[data-test="outside-details"]', 'S/ 240.00')
        ->screenshot(filename: 'outside-details-mobile')->click('[role="tab"]:has-text("Budgets")')
        ->click('[aria-label="View in Breakdown · Uncategorized"]')->assertPathIs('/breakdown')
        ->assertQueryStringHas('category', 'uncategorized')->assertQueryStringHas('anchor', '2028-04-01')
        ->assertNoJavaScriptErrors();
});

test('setting a limit from Outside previews the uncovered month in a partially budgeted quarter', function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-20 17:00 UTC'));
    $owner = User::factory()->create();
    $category = Category::factory()->for($owner, 'owner')->create(['name' => 'Books']);
    Budget::factory()->for($owner, 'owner')->create(['category_id' => $category->id, 'month' => '2026-02', 'limit_minor' => 20000]);
    Transaction::factory()->for($owner, 'owner')->for($category)->pen()->spending()->create(['occurred_on' => '2026-01-05', 'amount_minor' => 7500]);
    $this->actingAs($owner);
    visit('/budgets?period=quarter&anchor=2026-03-01&view=outside')
        ->click('[aria-label="Set limit for Books"]')
        ->assertValue('#budget-month', '2026-01')
        ->fill('#budget-amount', '100')
        ->assertValue('#budget-available', '25.00')
        ->press('Save limit')
        ->assertSee('Budget limit added.')
        ->assertNoJavaScriptErrors();
});

test('Home opens the selected outside period and budgets explain financed spending', function () {
    $this->travelTo(CarbonImmutable::parse('2028-04-20 17:00 UTC'));
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $category = Category::factory()->for($owner, 'owner')->create(['name' => 'Equipment']);
    $charges = Transaction::factory()->for($owner, 'owner')->for($category)->pen()->spending();
    $purchase = $charges->create(['occurred_on' => '2028-04-12', 'amount_minor' => 120000, 'description' => 'Laptop']);
    $charges->create(['occurred_on' => '2028-04-14', 'amount_minor' => 5000, 'description' => 'Mouse']);
    $this->post('/debts', [
        'name' => 'Laptop installments', 'counterparty' => 'Store', 'currency' => 'PEN', 'direction' => 'owed',
        'opening_balance_minor' => '120000', 'opened_on' => '2028-04-12', 'category_id' => $category->id,
        'purchase_id' => $purchase->id, 'repayment_mode' => 'financed', 'payment_method' => 'card',
        'plan_mode' => 'count', 'installment_count' => 12, 'first_due_on' => '2028-05-12',
    ])->assertSessionHasNoErrors();
    visit('/?currency=PEN&period=month&anchor=2028-04-01')
        ->assertSeeIn('[data-test="home-budget"]', 'No budget configured')
        ->assertSeeIn('[data-test="outside-spending"]', 'S/ 50.00')->click('[data-test="outside-spending"]')
        ->assertPathIs('/budgets')->assertQueryStringHas('currency', 'PEN')->assertQueryStringHas('anchor', '2028-04-01')
        ->assertSeeIn('[data-test="outside-details"]', 'S/ 50.00 spent')->click('[aria-label="Show outside spending for Equipment"]')
        ->assertSee('Mouse')->assertDontSee('Laptop')->click('[role="tab"]:has-text("Budgets")')
        ->click('Total spending')->assertSee('Net spending in Breakdown')->assertSee('S/ 1,250.00')->assertSee('Financed purchases')
        ->assertNoJavaScriptErrors();
});
