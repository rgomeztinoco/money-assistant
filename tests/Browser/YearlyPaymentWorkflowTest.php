<?php

use App\Models\RecurringExpense;
use App\Models\Transaction;
use App\Models\User;
use App\Models\YearlyPaymentSetting;
use Carbon\CarbonImmutable;
use Database\Seeders\YearlyPaymentSeeder;

test('recurring expense forms add edit pause resume and update the planning assumption', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-08 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $this->actingAs($owner);

    $page = visit('/recurring-expenses');
    $page->assertSee('No active commitments')
        ->click('Add recurring expense')->select('#payment-frequency', 'yearly')
        ->fill('#payment-name', 'Insurance')
        ->fill('#payment-amount', '2400.00')
        ->fill('#payment-cushion', '120.00')
        ->select('#payment-due-month', '10')
        ->select('#payment-due-day', '08')
        ->press('Add payment')
        ->assertSee('Recurring expense added.')
        ->assertNotPresent('[role="dialog"]')
        ->assertSee('Insurance')
        ->click('[aria-label="Actions for Insurance"]')
        ->click('[role="menuitem"]:has-text("Edit")')
        ->fill('#payment-name', 'Medical estimate')
        ->fill('#payment-amount', '1200.00')
        ->press('Save payment')
        ->assertSee('Recurring expense updated.')
        ->assertNotPresent('[role="dialog"]')
        ->click('[aria-label="Actions for Medical estimate"]')
        ->click('[aria-label="Pause Medical estimate"]')
        ->assertSee('Recurring expense paused.')
        ->assertSee('No active commitments')
        ->click('[role="tab"]:has-text("Paused")')
        ->click('[aria-label="Actions for Medical estimate"]')
        ->click('[aria-label="Resume Medical estimate"]')
        ->assertSee('Recurring expense resumed.')
        ->click('[role="tab"]:has-text("Active")')
        ->click('[aria-label="Edit planning rate"]')
        ->fill('#planning-rate', '3.7500')
        ->press('Save planning rate')
        ->assertSee('Planning exchange rate updated.')
        ->assertNotPresent('[role="dialog"]')
        ->assertSee('1 USD = S/ 3.7500')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'yearly-payments-desktop');

    $page->click('Home')
        ->assertSee('Upcoming bills')
        ->assertSee('Medical estimate')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'yearly-payments-home')
        ->click('Manage bills')
        ->assertSeeIn('[role="tab"][aria-selected="true"]:has-text("Active")', '1');

    $this->assertDatabaseHas('recurring_expenses', ['user_id' => $owner->id, 'name' => 'Medical estimate', 'amount_minor' => 120000, 'cushion_minor' => 12000, 'is_active' => true]);
    $this->assertDatabaseHas('yearly_payment_settings', ['user_id' => $owner->id, 'pen_per_usd' => '3.7500']);
});

test('the recurring expense planner shows full-year native targets and adds the PEN estimate once a rate is set', function () {
    $owner = User::factory()->create();
    RecurringExpense::factory()->for($owner, 'owner')->create(['amount_minor' => 120000, 'cushion_minor' => 12000]);
    RecurringExpense::factory()->for($owner, 'owner')->create(['amount_minor' => 12000, 'currency' => 'USD']);
    RecurringExpense::factory()->for($owner, 'owner')->paused()->create(['amount_minor' => 90000, 'currency' => 'USD']);
    $this->actingAs($owner);

    $annual = '[data-test="yearly-payments-annual-target"]';
    $monthly = '[data-test="yearly-payments-monthly-plan"]';

    visit('/recurring-expenses')
        ->assertSee('Full-year target')
        ->assertSeeIn($annual, 'S/ 1,320.00')
        ->assertSeeIn($annual, '$ 120.00')
        ->assertSeeIn($monthly, 'S/ 110.00')
        ->assertSeeIn($monthly, '$ 10.00')
        ->click("{$annual} button")
        ->fill('#planning-rate', '3.7500')
        ->press('Save planning rate')
        ->assertSeeIn($annual, 'S/ 1,770.00')
        ->assertSeeIn($monthly, 'S/ 147.50')
        ->assertNoJavaScriptErrors();
});

test('the mobile planner opens the editor and keeps exact values when validation fails', function () {
    $owner = User::factory()->create();
    RecurringExpense::factory()->for($owner, 'owner')->create(['name' => 'Annual insurance', 'amount_minor' => 9007199254740993, 'cushion_minor' => 9007199254740993]);
    YearlyPaymentSetting::factory()->for($owner, 'owner')->create(['pen_per_usd' => '3.7500']);
    $this->actingAs($owner);

    $page = visit('/recurring-expenses')->on()->mobile();
    $page->assertSee('S/ 180,143,985,094,819.86')
        ->assertScript(<<<'JS'
            (() => {
                const target = document.querySelector('[data-test="yearly-payment-target"]');
                return target.scrollWidth <= target.clientWidth + 1
                    && target.getBoundingClientRect().right <= target.nextElementSibling.getBoundingClientRect().left + 1;
            })()
            JS)
        ->screenshot(filename: 'yearly-payments-mobile-layout')
        ->click('[aria-label="Edit Annual insurance"]')
        ->assertValue('#payment-amount', '90071992547409.93')
        ->fill('#payment-amount', '1')
        ->select('#payment-due-month', '10')
        ->select('#payment-due-day', '09')
        ->press('Save payment')
        ->assertSee('Recurring expense updated.')
        ->assertNotPresent('[role="dialog"]')
        ->click('[aria-label="Edit planning rate"]')
        ->fill('#planning-rate', 'bad rate')
        ->press('Save planning rate')
        ->assertSee('Enter a positive decimal planning rate in PEN per USD.')
        ->assertValue('#planning-rate', 'bad rate')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'yearly-payments-mobile');
});

test('Spending creates or links recurring expenses without leaving the filtered workspace', function (string $workspace) {
    $this->travelTo(CarbonImmutable::parse('2026-10-08 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $first = Transaction::factory()->for($owner, 'owner')->spending()->usd()->create(['description' => 'Insurance first', 'amount_minor' => 12345, 'occurred_on' => '2026-10-01']);
    $second = Transaction::factory()->for($owner, 'owner')->spending()->usd()->create(['description' => 'Insurance renewal', 'amount_minor' => 13000, 'occurred_on' => '2026-10-02']);
    $this->actingAs($owner);
    $url = $workspace === 'transactions' ? '/transactions?search=Insurance' : '/breakdown?period=month&anchor=2026-10-08&currency=USD';
    $page = visit($url);
    if ($workspace === 'breakdown') {
        $page->fill('#transaction-search', 'Insurance');
    }

    $page->click('[aria-label="Actions for Insurance first"]')
        ->click('Mark as recurring')
        ->assertValue('#payment-name', 'Insurance first')
        ->assertValue('#payment-amount', '123.45')
        ->assertValue('#payment-currency', 'USD')
        ->assertValue('#payment-first', '2026-11-01')->select('#payment-frequency', 'yearly')->assertValue('#payment-due-month', '10')
        ->assertValue('#payment-due-day', '01')
        ->fill('#payment-name', 'Annual insurance')
        ->fill('#payment-amount', '150.00')
        ->select('#payment-due-month', '11')
        ->select('#payment-due-day', '05')
        ->press('Add payment')
        ->assertSee('Recurring expense linked.')
        ->assertPathIs('/'.$workspace)
        ->assertValue('#transaction-search', 'Insurance')
        ->click('[aria-label="Actions for Insurance renewal"]')
        ->click('Mark as recurring')
        ->assertValue('#yearly-payment-choice', 'new');

    $payment = RecurringExpense::query()->where('user_id', $owner->id)->firstOrFail();
    $page->select('#yearly-payment-choice', (string) $payment->id)
        ->press('Link payment')
        ->assertSee('Recurring expense linked.')
        ->assertValue('#transaction-search', 'Insurance')
        ->click('[aria-label="Actions for Insurance renewal"]')
        ->click('Mark as recurring')
        ->assertSee('Edit recurring expense')
        ->assertValue('#payment-name', 'Annual insurance')
        ->assertValue('#payment-amount', '150.00')
        ->assertNotPresent('#yearly-payment-choice')
        ->fill('#payment-name', 'Updated annual insurance')
        ->press('Save payment')
        ->assertSee('Recurring expense updated.')
        ->assertPathIs('/'.$workspace)
        ->assertValue('#transaction-search', 'Insurance')
        ->assertNoJavaScriptErrors();

    expect($first->fresh()->recurring_expense_id)->toBe($payment->id);
    expect($second->fresh()->recurring_expense_id)->toBe($payment->id);
    $this->assertDatabaseCount('recurring_expenses', 1);
    $this->assertDatabaseHas('recurring_expenses', ['id' => $payment->id, 'amount_minor' => 15000, 'due_month_day' => '11-05']);
})->with(['transactions', 'breakdown']);

test('desktop planner keeps its controls visible while the commitment table scrolls', function () {
    $owner = User::factory()->create(['email' => 'test@example.com']);
    $this->seed(YearlyPaymentSeeder::class);
    RecurringExpense::factory()->count(30)->for($owner, 'owner')->create(['amount_minor' => 250]);
    RecurringExpense::factory()->for($owner, 'owner')->paused()->create(['name' => 'Paused insurance']);
    $this->actingAs($owner);

    visit('/recurring-expenses')->resize(1280, 800)
        ->assertSeeIn('[role="tab"][aria-selected="true"]:has-text("Active")', '40')
        ->assertDontSee('Paused insurance')
        ->screenshot(filename: 'yearly-payments-full-desktop')
        ->assertScript(<<<'JS'
            (() => {
                const scroller = document.querySelector('[data-test="yearly-payments-scroll"]');
                const add = [...document.querySelectorAll('button')].find(button => button.textContent.includes('Add recurring expense'));
                const before = add.getBoundingClientRect().top;
                const tabs = [...document.querySelectorAll('[role="tablist"]')].find(tabs => tabs.textContent.includes('Active'));
                scroller.scrollTop = 1000;
                return scroller.scrollTop > 0 && Math.abs(add.getBoundingClientRect().top - before) < 1
                    && tabs.getBoundingClientRect().bottom <= scroller.getBoundingClientRect().top
                    && document.documentElement.scrollHeight <= window.innerHeight + 2;
            })()
            JS)
        ->click('[aria-label="Annual costs currency"] [role="tab"]:has-text("USD")')
        ->assertSeeIn('[aria-label="Largest annual costs in USD"]', '$ 329.00')
        ->screenshot(filename: 'yearly-payments-costs-usd')
        ->click('[role="tab"]:has-text("Paused")')
        ->assertSee('Paused insurance')
        ->assertNotPresent('[aria-label^="Pause "]')
        ->assertNoJavaScriptErrors();
});

test('recurring due dates offer valid days support leap day and can be cleared', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner);

    $page = visit('/recurring-expenses')->on()->mobile()->click('Add recurring expense')->select('#payment-frequency', 'yearly');
    $page->fill('#payment-name', 'Annual renewal')
        ->fill('#payment-amount', '120.00')
        ->select('#payment-due-month', '01')
        ->select('#payment-due-day', '31')
        ->select('#payment-due-month', '04')
        ->assertValue('#payment-due-day', '')
        ->assertNotPresent('#payment-due-day option[value="31"]')
        ->press('Add payment')
        ->assertPresent('[role="dialog"]')
        ->assertScript('document.querySelector("#payment-due-day").validity.valueMissing');

    $this->assertDatabaseCount('recurring_expenses', 0);

    $page->select('#payment-due-month', '02')
        ->assertNotPresent('#payment-due-day option[value="30"]')
        ->select('#payment-due-day', '29')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'yearly-payments-due-date-mobile')
        ->press('Add payment')
        ->assertSee('Recurring expense added.')
        ->assertNotPresent('[role="dialog"]');

    $this->assertDatabaseHas('recurring_expenses', ['user_id' => $owner->id, 'name' => 'Annual renewal', 'due_month_day' => '02-29']);

    $page->click('[aria-label="Edit Annual renewal"]')
        ->assertValue('#payment-due-month', '02')
        ->assertValue('#payment-due-day', '29')
        ->select('#payment-due-month', '')
        ->assertScript('document.querySelector("#payment-due-day").disabled')
        ->press('Save payment')
        ->assertSee('Recurring expense updated.')
        ->assertNotPresent('[role="dialog"]')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('recurring_expenses', ['user_id' => $owner->id, 'name' => 'Annual renewal', 'due_month_day' => null]);
});

test('monthly bills can be matched, undone and moved from the recurring expenses page', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-09 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $this->actingAs($owner);
    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create(['occurred_on' => '2026-10-08', 'amount_minor' => 9500, 'description' => 'Home internet']);
    visit('/recurring-expenses')->resize(1360, 830)
        ->click('Add recurring expense')->fill('#payment-name', 'Home internet')->fill('#payment-amount', '90')->fill('#payment-first', '2026-10-08')->press('Add payment')
        ->assertSee('Recurring expense added.')->click('[role="tab"]:has-text("Bills")')->assertSee('Match charge')
        ->screenshot(filename: 'recurring-bills')->press('Match charge')->assertSee('S/ 5.00 extra')->press('Confirm match')->assertSee('Undo match')->assertSee('S/ 95.00')
        ->press('Undo match')->assertSee('Match charge')->click('li:has-text("Match charge") button:has-text("Edit date or amount")')
        ->fill('[aria-label="New due date"]', '2026-10-25')->press('Save changes')->assertDontSee('Match charge')
        ->click('li:has-text("25 Oct") button:has-text("Find a transaction")')
        ->click('[role="dialog"] button:has-text("Home internet")')->assertSee('17 days early')
        ->screenshot(filename: 'review-match')->resize(390, 844)->screenshot(fullPage: false, filename: 'review-match-mobile')
        ->press('Confirm match')->assertSee('Undo match')->assertNoJavaScriptErrors();
});

test('a paid bill remains visible with Undo when the new schedule starts next month', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    RecurringExpense::factory()->for($owner, 'owner')->create([
        'frequency' => 'monthly', 'first_due_on' => '2026-01-15', 'name' => 'Internet', 'amount_minor' => 9000,
    ]);
    Transaction::factory()->for($owner, 'owner')->spending()->pen()->create([
        'occurred_on' => '2026-01-15', 'amount_minor' => 9000, 'description' => 'Internet',
    ]);
    $this->actingAs($owner);

    visit('/recurring-expenses')->resize(1360, 830)
        ->click('[aria-label="Actions for Internet"]')
        ->click('[role="menuitem"]:has-text("Edit")')
        ->fill('#payment-first', '2026-02-20')
        ->press('Save payment')
        ->assertSee('Recurring expense updated.')
        ->click('[role="tab"]:has-text("Bills")')
        ->assertSee('Matched charges')
        ->press('Undo match')
        ->assertDontSee('Matched charges')
        ->assertDontSee('Match charge')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseCount('transactions', 1);
});
