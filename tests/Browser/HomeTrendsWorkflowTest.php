<?php

use App\Models\Budget;
use App\Models\Category;
use App\Models\RecurringExpense;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;

beforeEach(function () {
    config(['inertia.ssr.enabled' => false]);
    $this->travelTo(CarbonImmutable::parse('2026-08-22 15:00:00', config('app.timezone')));
});

test('Home keeps the Pulse focused and every claim drills into Breakdown', function () {
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);

    foreach (['2026-05-10', '2026-06-10', '2026-07-10'] as $occurredOn) {
        Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
            'occurred_on' => $occurredOn,
            'amount_minor' => 1_000,
            'description' => 'Central Market',
            'category_id' => $food->id,
        ]);
    }

    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-08-08',
        'amount_minor' => 4_000,
        'description' => 'Central Market',
        'category_id' => $food->id,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-08-09',
        'amount_minor' => 500,
        'description' => 'Needs a Category',
        'category_id' => null,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->usd()->create([
        'occurred_on' => '2026-07-10',
        'amount_minor' => 1_000,
        'description' => 'Previous USD purchase',
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->usd()->create([
        'occurred_on' => '2026-08-10',
        'amount_minor' => 2_500,
        'description' => 'Current USD purchase',
    ]);

    Budget::factory()->for($owner, 'owner')->create(['category_id' => $food->id, 'currency' => 'PEN', 'month' => '2026-08', 'limit_minor' => 10000]);
    RecurringExpense::factory()->for($owner, 'owner')->create(['category_id' => $food->id, 'currency' => 'PEN', 'frequency' => 'monthly', 'first_due_on' => '2026-08-25', 'name' => 'Meal delivery', 'amount_minor' => 2500]);
    $this->actingAs($owner);

    $page = visit('/');

    $page
        ->assertTitle('Home - Money Assistant')
        ->assertSee('Home')
        ->assertPresent('header [data-test="period-controls"]')
        ->assertNotPresent('header [data-test="reporting-currency-all"]')
        ->assertPresent(
            'main [data-test="home-context-bar"] [data-test="reporting-currency-all"]',
        )
        ->assertPresent('[data-test="home-overview-card"]')

        ->assertPresent('[data-test="home-budget"]')
        ->assertPresent('[data-test="home-overview-card"] [data-test="home-coverage"]')
        ->assertSeeIn('[data-test="home-budget"] h3', 'S/ 35.00 left')
        ->assertSee('S/ 25.00 reserved')
        ->assertSeeIn('[data-test="home-upcoming"] > div:nth-child(2)', 'Meal delivery')
        ->assertNotPresent(
            '[data-test="home-context-bar"] [data-test="home-coverage"]',
        )
        ->assertNotPresent('main h1')
        ->assertSee('Net Spending')
        ->assertSee('Income')
        ->assertSee('Moved to Savings')
        ->assertDontSee('Behind the change')
        ->assertPresent('[data-test="home-spending-chart"]')
        ->assertPresent('[data-test="home-today-marker"]')
        ->assertAttribute(
            '[data-test="home-today-marker"]',
            'aria-label',
            'Today, 22 Aug. Observed data ends here.',
        )
        ->assertAttribute(
            '[data-test="home-spending-chart"]',
            'aria-label',
            'Cumulative Net Spending in August 2026 compared with 1 Jul – 22 Jul 2026 for PEN and USD. Observed through 22 Aug; future dates have no values.',
        )
        ->assertSee('Food')
        ->assertSee('1 Transaction needs review')
        ->assertSeeIn('[data-test="home-overview-card"]', 'S/ 45.00')
        ->assertSeeIn('[data-test="home-overview-card"]', '$ 25.00')
        ->assertSeeIn('[data-test="home-spending-chart"]', 'PEN · Current')
        ->assertSeeIn('[data-test="home-spending-chart"]', 'PEN · Previous')
        ->assertSeeIn('[data-test="home-spending-chart"]', 'USD · Current')
        ->assertSeeIn('[data-test="home-spending-chart"]', 'USD · Previous')
        ->assertSeeIn('[data-test="home-spending-chart"]', 'Today')

        ->resize(1360, 850)
        ->screenshot(filename: 'home-budget-bills')
        ->assertSeeIn('[data-test="home-budget"]', 'Uncategorized')
        ->click('[role="tab"]:has-text("Budgeted")')
        ->assertSee('Ideal pace')->assertSee('Forecast')->assertNotPresent('[data-test="home-spending-chart"]')
        ->screenshot(filename: 'home-budgeted')
        ->resize(390, 844)->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->screenshot(filename: 'home-budgeted-mobile')->resize(1360, 850)
        ->click('[data-test="home-overview-card"] [role="tab"]:has-text("USD")')
        ->assertSeeIn('[data-test="home-budget"]', 'No budget configured for USD')
        ->click('[data-test="home-budget"] [role="tab"]:has-text("PEN")')
        ->refresh()->assertSee('Ideal pace')
        ->click('[role="tab"]:has-text("All spending")')->assertPresent('[data-test="home-spending-chart"]')
        ->assertScript(<<<'JS'
            (() => {
                const overview = document.querySelector('[data-test="home-overview-card"]').getBoundingClientRect();
                const budget = document.querySelector('[data-test="home-budget"]').getBoundingClientRect();
                return budget.left > overview.right && Math.abs(budget.top-overview.top)<2 && document.documentElement.scrollHeight<=window.innerHeight+2;
            })()
            JS)
        ->assertScript(<<<'JS'
            (() => {
                const chart = document.querySelector('[data-test="home-spending-chart"]');
                const marker = chart?.querySelector('[data-test="home-today-marker"]');
                const paths = chart?.querySelectorAll('path.recharts-line-curve');

                if (chart === null || marker === null || paths === undefined || paths.length !== 4) {
                    return false;
                }

                const markerX = Number(marker.getAttribute('x1'));
                const chartRight = chart.getBoundingClientRect().right;
                const markerRight = marker.getBoundingClientRect().right;
                const pathEnds = Array.from(paths).map((path) => {
                    const line = path;
                    return line.getPointAtLength(line.getTotalLength()).x;
                });

                return Number.isFinite(markerX)
                    && markerRight < chartRight - 20
                    && pathEnds.every((x) => Math.abs(x - markerX) < 2);
            })()
            JS)
        ->assertDontSee('Savings and income stay visible')
        ->assertDontSee('Your Transactions are caught up')
        ->assertDontSee('Recent Transactions')
        ->assertDontSee('Review Queue')
        ->assertDontSeeIn('main', 'Parser Profiles')
        ->assertSeeIn('[data-test="nav-home"]', 'Home')
        ->assertSeeIn('[data-test="nav-breakdown"]', 'Breakdown')
        ->assertSeeIn('[data-test="nav-trends"]', 'Trends')
        ->assertDontSee('Dashboard')
        ->assertDontSee('Reports')
        ->resize(390, 844)
        ->assertScript(
            'document.documentElement.scrollWidth <= document.documentElement.clientWidth',
        )
        ->click('[data-test="home-coverage"]')
        ->assertPathIs('/breakdown')
        ->assertQueryStringHas('currency', 'PEN')
        ->assertQueryStringHas('date_from', '2026-08-01')
        ->assertQueryStringHas('date_to', '2026-08-31');

    $page = visit('/');

    $page
        ->click('[data-test="home-net-spending"]')
        ->assertPathIs('/breakdown')
        ->assertQueryStringHas('currency', 'PEN')
        ->assertQueryStringHas('focus', 'net_spending')
        ->assertQueryStringHas('date_from', '2026-08-01')
        ->assertQueryStringHas('date_to', '2026-08-31');

    $page = visit('/');

    $page
        ->click('[data-test="home-pen-input-request"]')
        ->assertPathIs('/breakdown')
        ->assertQueryStringHas('attention', '1');

    $page = visit('/');

    $page
        ->click('[data-test="home-usd-net-spending"]')
        ->assertPathIs('/breakdown')
        ->assertQueryStringHas('currency', 'USD')
        ->assertNoJavaScriptErrors()
        ->assertNoConsoleLogs();

    $page = visit('/');

    $page

        ->click('[data-test="home-budget"] [role="tab"]:has-text("USD")')
        ->click('View budgets')
        ->assertPathIs('/budgets')
        ->assertQueryStringHas('currency', 'USD')
        ->assertQueryStringHas('anchor', '2026-08-01');
});

test('Home explains the spending direction and retains a direct link to review spending', function () {
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);
    $transport = Category::factory()->for($owner, 'owner')->create(['name' => 'Transport']);
    $housing = Category::factory()->for($owner, 'owner')->create(['name' => 'Housing']);

    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-07-08',
        'amount_minor' => 6_000,
        'description' => 'Previous Neighborhood Market',
        'category_id' => $food->id,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-07-09',
        'amount_minor' => 100,
        'description' => 'Previous uncategorized purchase',
        'category_id' => null,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-08-08',
        'amount_minor' => 1_000,
        'description' => 'Current Neighborhood Market',
        'category_id' => $food->id,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-08-09',
        'amount_minor' => 3_200,
        'description' => 'City Bus',
        'category_id' => $transport->id,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-08-09',
        'amount_minor' => 2_800,
        'description' => 'Monthly rent',
        'category_id' => $housing->id,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-08-10',
        'amount_minor' => 100,
        'description' => 'Needs a category',
        'category_id' => null,
    ]);

    $this->actingAs($owner);

    visit('/')
        ->assertNoJavaScriptErrors()
        ->assertSee('Transport is driving the change this month.')
        ->assertSee('Net spending')
        ->assertSee('Income')
        ->assertSee('Moved to savings')
        ->resize(390, 844)
        ->click('[data-test="home-pen-input-request"]')
        ->assertPathIs('/breakdown')
        ->assertNoConsoleLogs();
});

test('Trends switches between total spending and category or merchant history before opening Breakdown', function () {
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);
    $transport = Category::factory()->for($owner, 'owner')->create(['name' => 'Transport']);

    foreach (['2026-02-10', '2026-03-10', '2026-04-10', '2026-05-10', '2026-06-10', '2026-07-10'] as $occurredOn) {
        Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
            'occurred_on' => $occurredOn,
            'amount_minor' => 1_000,
            'description' => 'Central Market',
            'category_id' => $food->id,
        ]);
        Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
            'occurred_on' => $occurredOn,
            'amount_minor' => 2_000,
            'description' => 'City Bus',
            'category_id' => $transport->id,
        ]);
    }

    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-08-08',
        'amount_minor' => 4_000,
        'description' => 'Central Market',
        'category_id' => $food->id,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-08-09',
        'amount_minor' => 1_000,
        'description' => 'City Bus',
        'category_id' => $transport->id,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-08-10',
        'amount_minor' => 300,
        'description' => 'Café',
        'category_id' => $food->id,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-08-11',
        'amount_minor' => 200,
        'description' => 'Cafè',
        'category_id' => $food->id,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->usd()->create([
        'occurred_on' => '2026-08-10',
        'amount_minor' => 2_500,
    ]);
    $this->actingAs($owner);

    $page = visit('/trends')->resize(390, 844);

    $page
        ->assertTitle('Trends - Money Assistant')
        ->assertPresent('[data-test="period-controls"]')
        ->assertPresent('[data-test="reporting-currency-all"]')
        ->assertNotPresent('main h1')
        ->assertDontSee('The change ledger')
        ->assertDontSee('See where Net Spending changed')
        ->assertSee('Monthly spending')
        ->assertSee('Total net spending')
        ->assertSeeIn('[data-test="trends-summary-pen"]', 'PEN')
        ->assertSeeIn('[data-test="trends-summary-usd"]', 'USD')
        ->assertSee('Compared with')
        ->assertSee('Previous 6 months')
        ->assertSee('Feb – Jul 2026')
        ->assertSee('August 2026')
        ->assertSee('Food')

        ->assertDontSee('Central Market')
        ->assertSee('Partial month through 22 Aug')
        ->assertPresent('[role="tab"][aria-selected="true"]:has-text("Categories")')
        ->assertNotPresent('[role="tab"]:has-text("All")')
        ->click('[data-test="trend-select-pen-category-'.$food->id.'"]')
        ->assertSee('Total spending')
        ->assertNotPresent('[data-test="trends-monthly-context"]')
        ->assertPresent('[data-test="trend-frequency-pen-category-'.$food->id.'"]')
        ->assertPresent('[data-test="trend-sparkline-pen-category-'.$food->id.'"]')
        ->assertPresent('[data-test="trend-breakdown-pen-category-'.$food->id.'"]')
        ->assertAttribute(
            '[data-test="trend-change-pen-category-'.$transport->id.'"]',
            'data-direction',
            'down',
        )
        ->assertNotPresent('[data-test^="trend-toggle-"]')
        ->assertNotPresent('[data-test^="trend-evidence-"]')
        ->assertNotPresent('input[name="date_from"]')
        ->assertScript(
            'document.documentElement.scrollWidth <= document.documentElement.clientWidth',
        );

    $page->click('Total spending')
        ->assertSee('Total net spending')
        ->click('[data-test="trend-select-pen-category-'.$food->id.'"]')
        ->click('[data-test="trend-breakdown-pen-category-'.$food->id.'"]')
        ->assertPathIs('/breakdown')
        ->assertQueryStringHas('category', (string) $food->id)
        ->assertQueryStringHas('currency', 'PEN')
        ->assertQueryStringHas('date_from', '2026-08-01')
        ->assertQueryStringHas('date_to', '2026-08-31')
        ->assertQueryStringMissing('selected');

    $page = visit('/trends');

    $page

        ->click('[role="tab"]:has-text("Merchants")')
        ->click('[data-test="trend-select-pen-merchant-central-market"]')
        ->click('[data-test="trend-breakdown-pen-merchant-central-market"]')
        ->assertPathIs('/breakdown')
        ->assertQueryStringHas('merchant', 'Central Market')
        ->assertQueryStringMissing('selected');

    $page = visit('/trends?period=month&anchor=2026-07-12');

    $page
        ->click('[data-test="reporting-currency-usd"]')
        ->assertPathIs('/trends')
        ->assertQueryStringHas('currency', 'USD')
        ->assertQueryStringHas('period', 'month')
        ->assertQueryStringHas('anchor', '2026-07-01')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors()
        ->assertNoConsoleLogs();

    $page = visit('/trends');

    $page
        ->resize(1280, 720)

        ->assertScript(<<<'JS'
            (() => {
                const list = document.querySelector('[data-test="trends-changes"]').getBoundingClientRect();
                const detail = document.querySelector('[data-test="trends-detail"]').getBoundingClientRect();
                return list.right<detail.left && Math.abs(list.top-detail.top)<2 && document.documentElement.scrollHeight<=window.innerHeight+2;
            })()
            JS)
        ->screenshot(filename: 'trends-total')
        ->click('[data-test="trend-select-pen-category-'.$food->id.'"]')
        ->assertSee('Central Market')
        ->screenshot(filename: 'trends-category')
        ->click('[role="tab"]:has-text("Merchants")')
        ->assertSee('Total net spending')
        ->assertNoJavaScriptErrors()
        ->assertNoConsoleLogs();

    $page = visit('/trends');

    $page
        ->click('[aria-label="Previous month"]')
        ->assertPathIs('/trends')
        ->assertQueryStringMissing('currency')
        ->assertQueryStringHas('period', 'month')
        ->assertQueryStringHas('anchor', '2026-07-01')
        ->assertSee('July 2026');

});

test('Reporting period and currency persist between the main money pages', function () {
    $owner = User::factory()->create();
    Transaction::factory()->for($owner, 'owner')->spending()->usd()->create([
        'occurred_on' => '2026-07-10',
        'amount_minor' => 2_500,
    ]);
    $this->actingAs($owner);

    visit('/breakdown?currency=USD&period=month&anchor=2026-07-12')
        ->assertPresent('[data-test="breakdown-filter-bar"]')
        ->assertPresent('[data-test="reporting-currency-usd"]')
        ->click('[data-test="nav-trends"]')
        ->assertPathIs('/trends')
        ->assertQueryStringHas('currency', 'USD')
        ->assertQueryStringHas('period', 'month')
        ->assertQueryStringHas('anchor', '2026-07-01')
        ->assertSee('July 2026')
        ->click('[data-test="nav-home"]')
        ->assertPathIs('/')
        ->assertQueryStringHas('currency', 'USD')
        ->assertQueryStringHas('period', 'month')
        ->assertQueryStringHas('anchor', '2026-07-01')
        ->assertSee('July 2026')
        ->click('[data-test="reporting-currency-all"]')
        ->assertQueryStringMissing('currency')
        ->click('[data-test="nav-breakdown"]')
        ->assertPathIs('/breakdown')
        ->assertQueryStringMissing('currency')
        ->assertQueryStringHas('period', 'month')
        ->assertQueryStringHas('anchor', '2026-07-01')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors()
        ->assertNoConsoleLogs();
});

test('Reporting labels use the shared period and range grammar', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner);

    visit(route('trends.index', [
        'period' => 'custom',
        'date_from' => '2026-07-01',
        'date_to' => '2026-07-22',
    ]))
        ->assertSee('1 Jul – 22 Jul 2026');

    visit(route('trends.index', [
        'period' => 'custom',
        'date_from' => '2026-07-28',
        'date_to' => '2026-08-03',
    ]))
        ->assertSee('28 Jul – 3 Aug 2026');

    visit(route('trends.index', [
        'period' => 'custom',
        'date_from' => '2025-12-28',
        'date_to' => '2026-01-03',
    ]))
        ->assertSee('28 Dec 2025 – 3 Jan 2026');

    visit(route('trends.index', [
        'period' => 'quarter',
        'anchor' => '2026-08-22',
    ]))
        ->assertSee('Q3 2026');

    visit(route('trends.index', [
        'period' => 'year',
        'anchor' => '2026-08-22',
    ]))
        ->assertSee('2026')
        ->assertNoJavaScriptErrors()
        ->assertNoConsoleLogs();
});

test('Trends distinguishes empty activity, missing context, and no material findings', function () {
    $historicalOwner = User::factory()->create();
    Transaction::factory()->for($historicalOwner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-07-10',
        'amount_minor' => 1_000,
    ]);
    $this->actingAs($historicalOwner);

    visit('/trends')
        ->assertSee('No activity')
        ->assertSee('Partial month through 22 Aug')
        ->assertSee('No USD activity');

    $emptyOwner = User::factory()->create();
    $this->actingAs($emptyOwner);

    visit('/trends')
        ->assertSee('No activity')
        ->assertSee('No recorded activity');

    $steadyOwner = User::factory()->create();
    $food = Category::factory()->for($steadyOwner, 'owner')->create(['name' => 'Food']);

    foreach (['2026-02-10', '2026-03-10', '2026-04-10', '2026-05-10', '2026-06-10', '2026-07-10', '2026-08-10'] as $occurredOn) {
        Transaction::factory()->for($steadyOwner, 'owner')->spending()->pen()->create([
            'occurred_on' => $occurredOn,
            'amount_minor' => 1_000,
            'description' => 'Central Market',
            'category_id' => $food->id,
        ]);
    }
    $this->actingAs($steadyOwner);

    visit('/trends')
        ->assertSee('No material findings')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors()
        ->assertNoConsoleLogs();
});
