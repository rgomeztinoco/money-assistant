<?php

use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;

test('the budgets workspace manages limits and shows monthly and weekly progress on desktop and mobile', function () {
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
        ->assertSee('No limits for August 2026 in PEN')
        ->assertSeeIn('[aria-label="Monthly progress"]', 'S/ 370.95 spent')
        ->assertSeeIn('[aria-label="Spending by category"]', 'S/ 257.20')
        ->screenshot(filename: 'budgets-start')
        ->click('[aria-label="Set limit for Food > Dining"]')
        ->assertSeeIn('#budget-category-trigger', 'Dining')
        ->assertValue('#budget-amount', '')
        ->press('Cancel')
        ->click('This month')
        ->assertSee('No limits for September 2026 in PEN')
        ->assertPresent('header [data-test="period-controls"]')
        ->assertPresent('[data-test="budgets-context-bar"] [data-test="reporting-currency-pen"]')
        ->assertPresent('[data-test="budget-limits-header"] button')
        ->click('[aria-label="Previous month"]')
        ->assertSee('No limits for August 2026 in PEN')
        ->click('Add limit')
        ->click('#budget-category-trigger')
        ->click("[data-test=\"budget-category-option-{$food->id}\"]")
        ->fill('#budget-amount', '500')
        ->click('[role="dialog"] button[type="submit"]')
        ->assertNotPresent('[role="dialog"]')
        ->assertSee('Budget limit added.')
        ->assertSeeIn('[aria-label="Monthly progress"]', 'S/ 370.95')
        ->assertSeeIn('[aria-label="Weekly net spending"]', '1–2 Aug')
        ->assertSeeIn('[aria-label="Weekly net spending"]', 'S/ 178.60')
        ->assertSeeIn('[aria-label="Weekly net spending"]', '−S/ 21.25')
        ->assertSeeIn('[aria-label="Weekly net spending"]', '31 Aug')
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
        ->assertSeeIn('[aria-label="Monthly progress"]', 'S/ 129.05 left')
        ->click('[data-test="budgets-context-bar"] button')
        ->assertScript('document.querySelectorAll(\'[data-test="budget-row"]\').length === 1')
        ->assertSeeIn('[data-test="budget-row"]', 'Food > Dining')
        ->click('[aria-label="Show weekly spending for Food > Dining"]')
        ->assertSeeIn('[data-test="budget-details"]', 'S/ 17.20 over limit')
        ->assertSeeIn('[aria-label="Weekly net spending"]', 'S/ 178.60')
        ->assertDontSeeIn('[aria-label="Weekly net spending"]', '−S/ 21.25')
        ->click('[data-test="budgets-context-bar"] button')
        ->click('[aria-label="Actions for Food"]')
        ->click('Edit limit')
        ->assertValue('#budget-amount', '500.00')
        ->fill('#budget-amount', '550')
        ->press('Save limit')
        ->assertSeeIn('[aria-label="Monthly progress"]', 'S/ 179.05 left')
        ->click('USD')
        ->assertSee('No limits for August 2026 in USD')
        ->click('PEN')
        ->assertSeeIn('[aria-label="Monthly progress"]', 'S/ 550.00');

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
        ->assertSeeIn('[data-test="budget-details"]', 'Monthly budget')
        ->assertScript('document.documentElement.scrollHeight <= window.innerHeight + 1')
        ->assertScript('Math.abs(document.querySelector(\'[data-test="budget-scroll"]\').getBoundingClientRect().right - document.querySelector(\'[data-test="budgets-context-bar"]\').getBoundingClientRect().right) <= 2')
        ->assertScript('() => { const table = document.querySelector(\'[data-test="budget-scroll"]\'); return table.scrollHeight > table.clientHeight; }')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'budgets-desktop')
        ->click('[aria-label="Show weekly spending for Food > Dining"]')
        ->click('View in Breakdown')
        ->assertPathIs('/breakdown')
        ->assertQueryStringHas('category', (string) $dining->id)
        ->assertQueryStringHas('anchor', '2026-08-01')
        ->click('[data-test="nav-budgets"]')
        ->assertQueryStringHas('month', '2026-08')
        ->assertQueryStringHas('currency', 'PEN')
        ->resize(390, 844)
        ->click('[aria-label="Show weekly spending for Food > Dining"]')
        ->assertSeeIn('[data-test="budget-details"]', 'S/ 17.20 over limit')
        ->assertSee('Weekly net spending')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->screenshot(filename: 'budgets-mobile');

    $page->click('[aria-label="Actions for Food > Dining"]')
        ->click('[role="menuitem"]:has-text("Remove limit")')
        ->press('Remove limit')
        ->assertSee('Budget limit removed.')
        ->assertNotPresent('[aria-label="Actions for Food > Dining"]')
        ->assertSeeIn('[data-test="budget-details"]', 'Monthly budget')
        ->click('[aria-label="Show weekly spending for Food"]')
        ->assertSeeIn('[aria-label="Monthly progress"]', 'S/ 370.95')
        ->click('[aria-label="Choose month"]')
        ->click('[aria-label="July 2026"]')
        ->assertSee('No limits for July 2026 in PEN')
        ->click('This month')
        ->assertSee('No limits for September 2026 in PEN')
        ->assertNoJavaScriptErrors();
});
