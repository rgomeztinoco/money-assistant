<?php

use App\Models\Budget;
use App\Models\Category;
use App\Models\Debt;
use App\Models\LineItem;
use App\Models\ReceiptBreakdown;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

test('the owner can set a monthly category limit in the reporting month', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-01 02:00:00 UTC'));
    $owner = User::factory()->create();
    $category = Category::factory()->for($owner, 'owner')->create(['name' => 'Groceries']);

    $this->actingAs($owner)->post('/budgets', [
        'month' => '2026-09',
        'currency' => 'PEN',
        'category_id' => $category->id,
        'amount' => '90071992547409.93',
    ])->assertRedirect('/budgets?month=2026-09&currency=PEN');

    $this->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->component('budgets/index')
        ->where('month', '2026-09')
        ->where('current_month', '2026-09')
        ->where('currency', 'PEN')
        ->has('budgets', 1)
        ->where('budgets.0.category.path', 'Groceries')
        ->where('budgets.0.limit_minor', '9007199254740993')
        ->where('summary.remaining_minor', '9007199254740993')
        ->where('budgets.0.actual_minor', '0')
        ->where('budgets.0.remaining_minor', '9007199254740993')
        ->where('budgets.0.weekly_actuals_minor', ['0', '0', '0', '0', '0'])
        ->has('category_options', 0));
});

test('a month without limits offers active categories with spending without creating a plan', function () {
    $this->travelTo(CarbonImmutable::parse('2026-08-13 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $categories = Category::factory()->for($owner, 'owner');
    $food = $categories->create(['name' => 'Food']);
    $dining = $categories->for($food, 'parent')->create(['name' => 'Dining']);
    $archived = $categories->create(['name' => 'Travel', 'archived_at' => now()]);
    $categories->create(['name' => 'Unused']);
    $transactions = Transaction::factory()->for($owner, 'owner')->pen();
    $transactions->for($dining)->create(['occurred_on' => '2026-08-01', 'amount_minor' => 5000]);
    $transactions->refund()->for($food)->create(['occurred_on' => '2026-08-13', 'amount_minor' => 500]);
    $transactions->for($archived)->create(['occurred_on' => '2026-08-12']);
    $transactions->for($food)->create(['occurred_on' => '2026-08-14']);
    $transactions->for($food)->create(['occurred_on' => '2026-07-31']);
    $transactions->usd()->for($food)->create(['occurred_on' => '2026-08-03']);
    Transaction::factory()->pen()->for($food)->create(['occurred_on' => '2026-08-03']);

    $this->actingAs($owner)->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->has('budgets', 0)
        ->where('summary.limit_minor', null)
        ->where('summary.remaining_minor', null)
        ->where('summary.actual_minor', '4500')
        ->where('summary.weekly_actuals_minor', ['5000', '0', '-500', '0', '0', '0'])
        ->where('starting_categories', [
            ['id' => $food->id, 'path' => 'Food', 'actual_minor' => '4500'],
            ['id' => $dining->id, 'path' => 'Food > Dining', 'actual_minor' => '5000'],
        ]));
    $this->assertDatabaseCount('budgets', 0);
});

test('budgeted categories show monthly and clipped weekly net spending using report allocations', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-20 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);
    $dining = Category::factory()->for($owner, 'owner')->for($food, 'parent')->create(['name' => 'Dining']);
    $transport = Category::factory()->for($owner, 'owner')->create(['name' => 'Transport']);
    $this->actingAs($owner);

    foreach ([[$food, '5.00'], [$dining, '30.00'], [$transport, '50.00']] as [$category, $amount]) {
        $this->post('/budgets', ['month' => '2026-08', 'currency' => 'PEN', 'category_id' => $category->id, 'amount' => $amount])
            ->assertSessionHasNoErrors();
    }

    $transactions = Transaction::factory()->for($owner, 'owner')->pen();
    $purchase = $transactions->create(['category_id' => $dining->id, 'occurred_on' => '2026-07-31', 'amount_minor' => 20_000]);
    $transactions->create(['category_id' => $food->id, 'occurred_on' => '2026-08-01', 'amount_minor' => 4_000]);
    $transactions->create(['category_id' => $dining->id, 'occurred_on' => '2026-08-02', 'amount_minor' => 2_000]);
    $split = $transactions->create(['category_id' => $transport->id, 'occurred_on' => '2026-08-03', 'amount_minor' => 6_000]);
    $receipt = ReceiptBreakdown::factory()->for($split)->create();
    foreach ([[$dining->id, 5_000], [$dining->id, -100], [null, 1_100]] as [$categoryId, $amount]) {
        LineItem::factory()->for($receipt)->create(['category_id' => $categoryId, 'line_total_minor' => $amount]);
    }
    $transactions->refund()->create([
        'category_id' => $dining->id,
        'original_spending_id' => $purchase->id,
        'occurred_on' => '2026-08-17',
        'amount_minor' => 12_000,
    ]);
    $transactions->create(['category_id' => $food->id, 'occurred_on' => '2026-08-24', 'amount_minor' => 3_000, 'voided_at' => now()]);
    $transactions->transfer()->create(['category_id' => $food->id, 'occurred_on' => '2026-08-25', 'amount_minor' => 4_000]);
    $transactions->income()->create(['category_id' => $food->id, 'occurred_on' => '2026-08-25', 'amount_minor' => 5_000]);
    $transactions->create(['category_id' => $food->id, 'occurred_on' => '2026-08-31', 'amount_minor' => 1_000]);
    $transactions->create(['category_id' => $food->id, 'occurred_on' => '2026-09-01', 'amount_minor' => 8_000]);

    $debt = Debt::factory()->for($owner, 'owner')->create(['opened_on' => '2026-08-01', 'opening_balance_minor' => 30_000]);
    $this->post("/debts/{$debt->id}/entries", [
        'kind' => 'repayment', 'occurred_on' => '2026-08-10', 'amount' => '207.50', 'description' => 'Loan payment',
        'principal' => '200.00', 'interest' => '7.50', 'interest_is_new' => true, 'category_id' => $food->id,
    ])->assertSessionHasNoErrors();

    $this->get('/budgets?month=2026-08&currency=PEN')->assertInertia(fn (Assert $page) => $page
        ->where('weeks', [
            ['date_from' => '2026-08-01', 'date_to' => '2026-08-02'],
            ['date_from' => '2026-08-03', 'date_to' => '2026-08-09'],
            ['date_from' => '2026-08-10', 'date_to' => '2026-08-16'],
            ['date_from' => '2026-08-17', 'date_to' => '2026-08-23'],
            ['date_from' => '2026-08-24', 'date_to' => '2026-08-30'],
            ['date_from' => '2026-08-31', 'date_to' => '2026-08-31'],
        ])
        ->has('budgets', 3)
        ->has('starting_categories', 0)
        ->where('summary.limit_minor', '5500')
        ->where('summary.actual_minor', '650')
        ->where('summary.remaining_minor', '4850')
        ->where('summary.weekly_actuals_minor', ['6000', '4900', '750', '-12000', '0', '1000'])
        ->where('budgets.0.category.path', 'Food')
        ->where('budgets.0.actual_minor', '650')
        ->where('budgets.0.remaining_minor', '-150')
        ->where('budgets.0.weekly_actuals_minor', ['6000', '4900', '750', '-12000', '0', '1000'])
        ->where('budgets.1.category.path', 'Food > Dining')
        ->where('budgets.1.category.id', $dining->id)
        ->where('budgets.1.category.parent_budget_id', fn ($id) => $id !== null)
        ->where('budgets.1.actual_minor', '-5100')
        ->where('budgets.1.remaining_minor', '8100')
        ->where('budgets.1.weekly_actuals_minor', ['2000', '4900', '0', '-12000', '0', '0'])
        ->where('budgets.2.category.path', 'Transport')
        ->where('budgets.2.actual_minor', '0'));

    $foodLimit = Budget::query()->where('category_id', $food->id)->sole();
    $this->delete("/budgets/{$foodLimit->id}")->assertRedirect();
    $this->get('/budgets?month=2026-08&currency=PEN')->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.category.parent_budget_id', null)
        ->where('summary.limit_minor', '8000')
        ->where('summary.actual_minor', '-5100')
        ->where('summary.remaining_minor', '13100'));
});

test('calendar months and currencies have independent limits and include actuals through reporting today', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 02:00:00 UTC'));
    $owner = User::factory()->create();
    $category = Category::factory()->for($owner, 'owner')->create(['name' => 'Groceries']);
    $this->actingAs($owner);

    $base = ['category_id' => $category->id, 'month' => '2026-09', 'currency' => 'PEN'];
    $this->post('/budgets', [...$base, 'amount' => '100.00'])->assertSessionHasNoErrors();
    $this->post('/budgets', [...$base, 'currency' => 'USD', 'amount' => '80.00'])->assertSessionHasNoErrors();
    $this->post('/budgets', [...$base, 'month' => '2026-10', 'amount' => '70.00'])->assertSessionHasNoErrors();

    $transactions = Transaction::factory()->for($owner, 'owner')->for($category);
    $transactions->pen()->create(['occurred_on' => '2026-09-14', 'amount_minor' => 123]);
    $transactions->usd()->create(['occurred_on' => '2026-09-14', 'amount_minor' => 234]);
    $transactions->pen()->create(['occurred_on' => '2026-09-15', 'amount_minor' => 500]);
    $transactions->pen()->create(['occurred_on' => '2026-10-01', 'amount_minor' => 600]);

    $this->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.limit_minor', '10000')
        ->where('budgets.0.actual_minor', '123')
        ->where('budgets.0.weekly_actuals_minor', ['0', '0', '123', '0', '0']));
    $this->get('/budgets?month=2026-09&currency=USD')->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.limit_minor', '8000')
        ->where('budgets.0.actual_minor', '234'));
    $this->get('/budgets?month=2026-10')->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.limit_minor', '7000')
        ->where('budgets.0.actual_minor', '0'));
    $this->get('/budgets?month=2026-10&currency=USD')->assertInertia(fn (Assert $page) => $page
        ->has('budgets', 0)
        ->where('category_options.0.id', $category->id));
});

test('historical budgets follow current category names and rollups and can be updated or removed after archival', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-20 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);
    $leisure = Category::factory()->for($owner, 'owner')->create(['name' => 'Leisure']);
    $dining = Category::factory()->for($owner, 'owner')->for($food, 'parent')->create(['name' => 'Dining']);
    $this->actingAs($owner);
    foreach ([$food, $leisure, $dining] as $category) {
        $this->post('/budgets', ['category_id' => $category->id, 'month' => '2026-08', 'currency' => 'USD', 'amount' => '100.00'])
            ->assertSessionHasNoErrors();
    }
    Transaction::factory()->for($owner, 'owner')->usd()->create([
        'category_id' => $dining->id, 'occurred_on' => '2026-08-08', 'amount_minor' => 2500,
    ]);
    $plan = '/budgets?month=2026-08&currency=USD';
    $this->get($plan)->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.category.path', 'Food')
        ->where('budgets.0.actual_minor', '2500')
        ->where('budgets.2.actual_minor', '0'));
    $this->put("/categories/{$dining->id}", ['name' => 'Restaurants', 'parent_id' => $leisure->id])->assertSessionHasNoErrors();
    $this->post("/categories/{$dining->id}/archival")->assertSessionHasNoErrors();

    $historical = $this->get($plan)->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.actual_minor', '0')
        ->where('budgets.1.category.path', 'Leisure')
        ->where('budgets.1.actual_minor', '2500')
        ->where('budgets.2.category.path', 'Leisure > Restaurants')
        ->where('budgets.2.category.archived', true)
        ->where('budgets.2.actual_minor', '2500'));
    $budget = $historical->inertiaProps('budgets.2.id');
    $this->get('/budgets?month=2026-09&currency=USD')->assertInertia(fn (Assert $page) => $page
        ->has('budgets', 0)
        ->where('category_options.0.id', $food->id)
        ->where('category_options.1.id', $leisure->id)
        ->has('category_options', 2));
    $this->postJson('/budgets', ['category_id' => $dining->id, 'month' => '2026-09', 'currency' => 'USD', 'amount' => '50.00'])
        ->assertUnprocessable()->assertJsonValidationErrors('category_id');

    $this->put("/budgets/{$budget}", ['amount' => '49.01'])->assertRedirect($plan);
    $this->get($plan)->assertInertia(fn (Assert $page) => $page
        ->where('budgets.2.limit_minor', '4901')
        ->where('budgets.2.remaining_minor', '2401'));
    $this->delete("/budgets/{$budget}")->assertRedirect($plan);
    $this->get($plan)->assertInertia(fn (Assert $page) => $page
        ->has('budgets', 2)
        ->where('budgets.1.actual_minor', '2500'));
});

test('budget limits require a valid unique category, month, currency and positive exact amount', function () {
    $owner = User::factory()->create();
    $category = Category::factory()->for($owner, 'owner')->create();
    $this->actingAs($owner);
    $valid = ['category_id' => $category->id, 'month' => '2026-08', 'currency' => 'USD', 'amount' => '15.50'];

    foreach ([
        ['month', '2026-13'],
        ['month', '2026-8'],
        ['month', '0000-01'],
        ['currency', 'EUR'],
        ['amount', '-1.00'],
        ['amount', '0.00'],
        ['amount', '1.234'],
        ['amount', '92233720368547758.08'],
        ['category_id', 'uncategorized'],
        ['category_id', $category->id + 100],
    ] as [$field, $value]) {
        $this->postJson('/budgets', [...$valid, $field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    $this->getJson('/budgets?month=2026-13&currency=EUR')->assertUnprocessable()->assertJsonValidationErrors(['month', 'currency']);
    $this->post('/budgets', $valid)->assertSessionHasNoErrors();
    $this->postJson('/budgets', [...$valid, 'amount' => '16.00'])->assertUnprocessable()->assertJsonValidationErrors('category_id');
    $plan = $this->get('/budgets?month=2026-08&currency=USD')->assertInertia(fn (Assert $page) => $page
        ->has('budgets', 1)
        ->where('budgets.0.limit_minor', '1550'));
    $this->putJson('/budgets/'.$plan->inertiaProps('budgets.0.id'), ['amount' => '1e2'])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');
});

test('the budget workspace and writes are scoped to the authenticated owner', function () {
    $this->travelTo(CarbonImmutable::parse('2026-08-20 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $ownCategory = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);
    $otherCategory = Category::factory()->for($other, 'owner')->create(['name' => 'Food']);
    $this->get('/budgets')->assertRedirect('/login');
    $this->post('/budgets')->assertRedirect('/login');
    $this->put('/budgets/1')->assertRedirect('/login');
    $this->delete('/budgets/1')->assertRedirect('/login');

    $base = ['month' => '2026-08', 'currency' => 'PEN', 'amount' => '10.00'];
    $otherBudget = Budget::factory()->for($other, 'owner')->create([
        'category_id' => $otherCategory->id,
        'limit_minor' => 1000,
    ])->id;
    $this->actingAs($owner)->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->has('budgets', 0)
        ->has('category_options', 1)
        ->where('category_options.0.id', $ownCategory->id));
    $this->postJson('/budgets', [...$base, 'category_id' => $otherCategory->id])->assertUnprocessable()->assertJsonValidationErrors('category_id');
    $this->put("/budgets/{$otherBudget}", ['amount' => '1.00'])->assertNotFound();
    $this->delete("/budgets/{$otherBudget}")->assertNotFound();

    $this->post('/budgets', [...$base, 'category_id' => $ownCategory->id])->assertSessionHasNoErrors();
    Transaction::factory()->for($other, 'owner')->pen()->create([
        'category_id' => $ownCategory->id, 'occurred_on' => '2026-08-13', 'amount_minor' => 50,
    ]);
    $this->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->has('budgets', 1)
        ->where('budgets.0.actual_minor', '0'));
    $this->actingAs($other)->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.id', $otherBudget)
        ->where('budgets.0.limit_minor', '1000'));
});
