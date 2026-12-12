<?php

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
        ->assertSee('No limits for September 2026 in PEN')
        ->click('[aria-label="Previous month"]')
        ->assertSee('No limits for August 2026 in PEN')
        ->click('Add limit')
        ->click('#budget-category-trigger')
        ->click("[data-test=\"budget-category-option-{$food->id}\"]")
        ->fill('#budget-amount', '500')
        ->click('[role="dialog"] button[type="submit"]')
        ->assertNotPresent('[role="dialog"]')
        ->assertSee('Budget limit added.')
        ->assertSeeIn('[data-test="budget-row"] [aria-label="Monthly progress"]', 'S/ 370.95')
        ->assertSeeIn('[data-test="budget-row"] [aria-label="Weekly net spending"]', '1–2 Aug')
        ->assertSeeIn('[data-test="budget-row"] [aria-label="Weekly net spending"]', 'S/ 178.60')
        ->assertSeeIn('[data-test="budget-row"] [aria-label="Weekly net spending"]', '−S/ 21.25')
        ->assertSeeIn('[data-test="budget-row"] [aria-label="Weekly net spending"]', '31 Aug')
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
        ->assertSee('Food > Dining')
        ->assertSee('−S/ 17.20')
        ->click('[aria-label="Edit limit for Food"]')
        ->assertValue('#budget-amount', '500.00')
        ->fill('#budget-amount', '550')
        ->press('Save limit')
        ->assertSee('S/ 179.05')
        ->click('USD')
        ->assertSee('No limits for August 2026 in USD')
        ->click('PEN')
        ->assertSee('S/ 550.00')
        ->refresh()
        ->assertSee('S/ 550.00')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'budgets-desktop')
        ->resize(390, 844)
        ->assertSee('Weekly net spending')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->screenshot(filename: 'budgets-mobile');

    $page->click('[aria-label="Remove limit for Food > Dining"]')
        ->press('Remove limit')
        ->assertSee('Budget limit removed.')
        ->assertDontSee('Food > Dining')
        ->assertSee('S/ 370.95')
        ->click('This month')
        ->assertSee('No limits for September 2026 in PEN')
        ->assertNoJavaScriptErrors();
});
