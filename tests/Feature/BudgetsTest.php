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
        ->where('period.unit', 'month')
        ->where('period.anchor', '2026-09-01')
        ->where('currency', 'PEN')
        ->has('budgets', 1)
        ->where('budgets.0.category.path', 'Groceries')
        ->where('budgets.0.limit_minor', '9007199254740993')
        ->where('summary.remaining_minor', '9007199254740993')
        ->where('budgets.0.actual_minor', '0')
        ->where('budgets.0.remaining_minor', '9007199254740993')
        ->where('budgets.0.daily.29.pace_minor', '9007199254740993')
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
    $transactions->for($archived)->create(['occurred_on' => '2026-08-12', 'amount_minor' => 1000]);
    $transactions->for($food)->create(['occurred_on' => '2026-08-14']);
    $transactions->for($food)->create(['occurred_on' => '2026-07-31']);
    $transactions->usd()->for($food)->create(['occurred_on' => '2026-08-03']);
    Transaction::factory()->pen()->for($food)->create(['occurred_on' => '2026-08-03']);

    $this->actingAs($owner)->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->has('budgets', 0)
        ->where('summary.limit_minor', null)
        ->where('summary.remaining_minor', null)
        ->where('summary.actual_minor', '0')
        ->where('summary.outside_minor', '5500')->where('summary.coverage_percent', null)
        ->missing('summary.history')
        ->has('unbudgeted', 3)
        ->where('unbudgeted.2.category.path', 'Unused')
        ->has('unbudgeted.2.daily', 0)
        ->where('unbudgeted.0.category.id', $food->id)
        ->where('unbudgeted.0.actual_minor', '4500')
        ->where('unbudgeted.1.category.path', 'Food > Dining')
        ->where('unbudgeted.1.daily.12.actual_minor', '5000')
        ->where('unbudgeted.1.limit_minor', null));
    $this->assertDatabaseCount('budgets', 0);
});

test('budgeted categories show monthly and cumulative daily net spending using report allocations', function () {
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
        ->has('summary.daily', 31)
        ->where('summary.daily.0.actual_minor', '4000')
        ->where('summary.daily.1.actual_minor', '6000')
        ->where('summary.daily.2.actual_minor', '10900')
        ->has('budgets', 3)
        ->has('unbudgeted', 0)
        ->where('summary.limit_minor', '5500')
        ->where('summary.uncategorized_minor', '1100')->where('summary.actual_minor', '650')
        ->where('summary.remaining_minor', '4850')
        ->where('summary.daily.30.actual_minor', '650')
        ->where('budgets.0.category.path', 'Food')
        ->where('budgets.0.actual_minor', '650')
        ->where('budgets.0.remaining_minor', '-150')
        ->where('budgets.0.daily.30.actual_minor', '650')
        ->where('budgets.1.category.path', 'Food > Dining')
        ->where('budgets.1.category.id', $dining->id)
        ->where('budgets.1.category.parent_budget_id', fn ($id) => $id !== null)
        ->where('budgets.1.actual_minor', '-5100')
        ->where('budgets.1.remaining_minor', '8100')
        ->where('budgets.1.daily.30.actual_minor', '-5100')
        ->where('budgets.2.category.path', 'Transport')
        ->where('budgets.2.actual_minor', '0'));

    $foodLimit = Budget::query()->where('category_id', $food->id)->sole();
    $this->delete("/budgets/{$foodLimit->id}")->assertRedirect();
    $this->get('/budgets?month=2026-08&currency=PEN')->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.category.parent_budget_id', null)
        ->where('summary.limit_minor', '8000')
        ->where('summary.outside_minor', '5750')->where('summary.actual_minor', '-5100')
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
        ->where('budgets.0.daily.13.actual_minor', '123')
        ->where('budgets.0.daily.14.actual_minor', null));
    $this->get('/budgets?month=2026-09&currency=USD')->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.limit_minor', '8000')
        ->where('budgets.0.actual_minor', '234'));
    $this->get('/budgets?month=2026-10')->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.limit_minor', '7000')
        ->where('budgets.0.actual_minor', '0'));
    $this->get('/budgets?month=2026-10&currency=USD')->assertInertia(fn (Assert $page) => $page
        ->has('budgets', 1)
        ->where('summary.limit_minor', '8000')
        ->has('category_options', 0));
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
        ->has('budgets', 3)
        ->where('budgets.2.category.archived', true)
        ->has('category_options', 0));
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
        ->has('unbudgeted', 1)
        ->where('unbudgeted.0.category.id', $ownCategory->id)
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
test('limits carry forward until their next change and stopping one never revives an older limit', function () {
    $owner = User::factory()->create();
    $category = Category::factory()->for($owner, 'owner')->create();
    $budget = Budget::factory()->for($owner, 'owner')->create(['category_id' => $category->id, 'month' => '2026-01', 'limit_minor' => 31000]);
    $this->actingAs($owner);
    $this->get('/budgets?month=2026-05')->assertInertia(fn (Assert $page) => $page->where('summary.limit_minor', '31000'));
    $this->put("/budgets/{$budget->id}", ['month' => '2026-06', 'amount' => '600'])->assertSessionHasNoErrors();
    $this->get('/budgets?month=2026-05')->assertInertia(fn (Assert $page) => $page->where('summary.limit_minor', '31000'));
    $july = $this->get('/budgets?month=2026-07')->assertInertia(fn (Assert $page) => $page->where('summary.limit_minor', '60000'));
    $id = $july->inertiaProps('budgets.0.id');
    $this->delete("/budgets/{$id}", ['month' => '2026-07'])->assertSessionHasNoErrors();
    $this->get('/budgets?month=2026-06')->assertInertia(fn (Assert $page) => $page->where('summary.limit_minor', '60000'));
    $this->get('/budgets?month=2026-08')->assertInertia(fn (Assert $page) => $page->has('budgets', 0));
    $this->post('/budgets', ['category_id' => $category->id, 'currency' => 'PEN', 'month' => '2026-07', 'amount' => '20'])->assertSessionHasNoErrors();
    $this->get('/budgets?month=2026-08')->assertInertia(fn (Assert $page) => $page->where('summary.limit_minor', '2000'));
});
test('reporting periods prorate monthly changes and return cumulative actuals, pace and twelve periods of history', function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-02 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $category = Category::factory()->for($owner, 'owner')->create();
    $plans = Budget::factory()->for($owner, 'owner');
    $plans->create(['category_id' => $category->id, 'month' => '2026-01', 'limit_minor' => 31000]);
    $plans->create(['category_id' => $category->id, 'month' => '2026-06', 'limit_minor' => 60000]);
    $transactions = Transaction::factory()->for($owner, 'owner')->for($category)->pen();
    $transactions->create(['occurred_on' => '2026-05-30', 'amount_minor' => 2500]);
    $transactions->create(['occurred_on' => '2026-06-01', 'amount_minor' => 1000]);
    $transactions->refund()->create(['occurred_on' => '2026-06-02', 'amount_minor' => 100]);
    $transactions->create(['occurred_on' => '2026-06-03', 'amount_minor' => 500]);
    $this->actingAs($owner);
    $this->get('/budgets?period=custom&date_from=2026-05-30&date_to=2026-06-04')->assertInertia(fn (Assert $page) => $page
        ->where('summary.limit_minor', '10000')
        ->where('summary.actual_minor', '3400')
        ->where('summary.daily.1.pace_minor', '2000')
        ->where('summary.daily.2.actual_minor', '3500')
        ->where('summary.daily.3.actual_minor', '3400')
        ->where('summary.daily.4.actual_minor', null)
        ->where('summary.daily.5.pace_minor', '10000')
        ->where('budgets.0.history.11.period.date_from', '2026-05-24')
        ->where('budgets.0.history.11.limit_minor', '6000'));
    $this->get('/budgets?period=week&anchor=2026-04-30')->assertInertia(fn (Assert $page) => $page
        ->where('summary.limit_minor', '7133')
        ->where('period.date_from', '2026-04-27')
        ->where('period.date_to', '2026-05-03'));
    $this->get('/budgets?period=quarter&anchor=2026-06-02')->assertInertia(fn (Assert $page) => $page
        ->where('summary.limit_minor', '122000')
        ->where('budgets.0.history.11.limit_minor', '93000'));
    $this->get('/budgets?period=year&anchor=2026-06-02')->assertInertia(fn (Assert $page) => $page
        ->where('summary.limit_minor', '575000')
        ->where('summary.actual_minor', '3400')
        ->has('summary.daily', 365)
        ->where('summary.daily.364.pace_minor', '575000')
        ->has('budgets.0.history', 12)
        ->where('budgets.0.history.0.period.date_from', '2014-01-01')
        ->where('budgets.0.history.11.limit_minor', null));
    $this->getJson('/budgets?period=custom&date_from=2026-06-01&date_to=2026-05-31')->assertUnprocessable();
});
test('budget groups belong to categories, inherit from parents and accept explicit overrides only for the owner', function () {
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);
    $child = Category::factory()->for($owner, 'owner')->for($food, 'parent')->create(['name' => 'Dining']);
    $other = Category::factory()->create();
    Budget::factory()->for($owner, 'owner')->create(['category_id' => $child->id]);
    $this->actingAs($owner);
    $this->putJson("/budgets/categories/{$other->id}/group", ['group' => 'needs'])->assertNotFound();
    $this->putJson("/budgets/categories/{$food->id}/group", ['group' => 'other'])->assertUnprocessable();
    $this->put("/budgets/categories/{$food->id}/group", ['group' => 'needs'])->assertRedirect();
    $this->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->where('group_options.0', ['value' => 'needs', 'label' => 'Needs'])
        ->has('group_options', 4)
        ->has('classifications', 2)
        ->where('budgets.0.category.group', 'needs')
        ->where('classifications.1.override', null));
    foreach (['wants', 'savings', 'unclassified', null] as $group) {
        $this->put("/budgets/categories/{$child->id}/group", ['group' => $group])->assertRedirect();
        $this->get('/budgets')->assertInertia(fn (Assert $page) => $page
            ->where('budgets.0.category.group', $group ?? 'needs')
            ->where('classifications.1.override', $group));
    }
});
test('prorated totals equal the visible allocations and handle changes in parent coverage', function () {
    $this->travelTo(CarbonImmutable::parse('2026-04-10 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);
    $child = Category::factory()->for($owner, 'owner')->for($food, 'parent')->create(['name' => 'Dining']);
    $health = Category::factory()->for($owner, 'owner')->create(['name' => 'Health']);
    $plans = Budget::factory()->for($owner, 'owner');
    $plans->create(['category_id' => $child->id, 'month' => '2026-01', 'limit_minor' => 3000]);
    $plans->create(['category_id' => $food->id, 'month' => '2026-02', 'limit_minor' => 10000]);
    $plans->create(['category_id' => $health->id, 'month' => '2026-02', 'limit_minor' => 10000]);
    $transactions = Transaction::factory()->for($owner, 'owner')->for($child)->pen();
    $transactions->create(['occurred_on' => '2026-01-10', 'amount_minor' => 900]);
    $transactions->create(['occurred_on' => '2026-02-10', 'amount_minor' => 400]);
    $this->actingAs($owner)->get('/budgets?period=quarter&anchor=2026-01-15')->assertInertia(fn (Assert $page) => $page
        ->where('summary.limit_minor', '43000')
        ->where('summary.actual_minor', '1300')
        ->where('budgets.0.actual_minor', '400')
        ->where('budgets.1.actual_minor', '1300'));
    $this->get('/budgets?period=quarter&anchor=2026-04-15')->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.history.11.actual_minor', '400')
        ->missing('summary.history'));
    $this->get('/budgets?period=custom&date_from=2026-04-01&date_to=2026-04-01')->assertInertia(fn (Assert $page) => $page
        ->where('budgets.0.limit_minor', '333')
        ->where('budgets.2.limit_minor', '333')
        ->where('summary.limit_minor', '666')
        ->where('summary.daily.0.pace_minor', '666'));
});

test('category history keeps spending separate before and after a limit is set', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);
    $rent = Category::factory()->for($owner, 'owner')->create(['name' => 'Rent']);
    $transactions = Transaction::factory()->for($owner, 'owner')->pen();
    foreach (['2026-11-01', '2026-12-01'] as $date) {
        $transactions->for($food)->create(['occurred_on' => $date, 'amount_minor' => 10000]);
        $transactions->for($rent)->create(['occurred_on' => $date, 'amount_minor' => 100000]);
    }
    Budget::factory()->for($owner, 'owner')->create(['category_id' => $food->id, 'month' => '2026-12']);

    $this->actingAs($owner)->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->missing('summary.history')
        ->where('summary.outside_minor', '100000')->where('summary.actual_minor', '10000')
        ->where('budgets.0.history.11.actual_minor', '0')
        ->where('budgets.0.history.11.limit_minor', null)
        ->has('unbudgeted', 1)
        ->where('unbudgeted.0.category.id', $rent->id)
        ->where('unbudgeted.0.actual_minor', '100000')
        ->has('unbudgeted.0.history', 12)
        ->where('unbudgeted.0.history.11.actual_minor', '100000')
        ->where('unbudgeted.0.history.11.limit_minor', null));
});

test('a fully refunded category still has activity and a selectable daily report', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $category = Category::factory()->for($owner, 'owner')->create();
    $payments = Transaction::factory()->for($owner, 'owner')->pen()->for($category);
    $payments->create(['occurred_on' => '2026-12-01', 'amount_minor' => 4500]);
    $payments->refund()->create(['occurred_on' => '2026-12-03', 'amount_minor' => 4500]);

    $this->actingAs($owner)->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->where('unbudgeted.0.actual_minor', '0')
        ->where('unbudgeted.0.daily.0.actual_minor', '4500')
        ->where('unbudgeted.0.daily.2.actual_minor', '0'));
});

test('activity in limited children is covered even after overspending and parent totals stay intact', function () {
    $this->travelTo(CarbonImmutable::parse('2026-04-18 18:00:00 UTC'));
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create(['name' => 'Food']);
    $dining = Category::factory()->for($owner, 'owner')->for($food, 'parent')->create(['name' => 'Dining']);
    Budget::factory()->for($owner, 'owner')->create(['category_id' => $dining->id, 'month' => '2026-04', 'currency' => 'PEN', 'limit_minor' => 6000]);
    $spending = Transaction::factory()->for($owner, 'owner')->pen()->spending()->state(['occurred_on' => '2026-04-10']);
    $spending->for($dining)->create(['amount_minor' => 8000]);
    $this->actingAs($owner)->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->where('unbudgeted.0.actual_minor', '8000')->where('unbudgeted.0.uncovered_minor', null));
    $spending->for($food)->create(['amount_minor' => 2000]);
    $this->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->where('unbudgeted.0.actual_minor', '10000')->where('unbudgeted.0.uncovered_minor', '2000'));
});

test('Budgets and Home keep outside and uncategorized spending separate even with parent limits and refunds', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00:00', 'America/Lima'));
    $owner = User::factory()->create();
    $categories = Category::factory()->for($owner, 'owner');
    $parent = $categories->create(['name' => 'Essentials']);
    $child = $categories->for($parent, 'parent')->create(['name' => 'Supplies']);
    $other = $categories->create(['name' => 'Repairs']);
    Budget::factory()->for($owner, 'owner')->create(['category_id' => $parent->id, 'month' => '2026-08', 'limit_minor' => 10000]);
    $charges = Transaction::factory()->for($owner, 'owner')->pen()->state(['occurred_on' => '2026-08-10']);
    $charges->for($child)->create(['amount_minor' => 7000]);
    $charges->for($other)->create(['amount_minor' => 5000]);
    $charges->for($other)->refund()->create(['amount_minor' => 1000]);
    $charges->create(['amount_minor' => 1500, 'category_id' => null]);
    $this->actingAs($owner)->get('/budgets?month=2026-08')->assertInertia(fn (Assert $page) => $page
        ->where('summary.actual_minor', '7000')->where('summary.available_minor', '3000')
        ->where('summary.daily.9.actual_minor', '7000')->where('summary.outside_minor', '4000')
        ->where('summary.total_minor', '12500')->where('summary.coverage_percent', 52)
        ->has('summary.outside', 1)->where('summary.outside.0.path', 'Repairs')->where('summary.outside.0.amount_minor', '4000')
        ->where('summary.uncategorized_minor', '1500')->where('budgets.0.actual_minor', '7000'));
    $this->get('/?currency=PEN&period=month&anchor=2026-08-01')->assertInertia(fn (Assert $page) => $page
        ->where('budget_snapshots.0.actual_minor', '7000')->where('budget_snapshots.0.outside_minor', '4000')
        ->where('budget_snapshots.0.uncategorized_minor', '1500')->where('budget_snapshots.0.available_minor', '3000'));
});

test('outside history and transactions respect the effective month even within a quarter', function () {
    $this->travelTo(CarbonImmutable::parse('2026-04-03 12:00 UTC'));
    $owner = User::factory()->create();
    $food = Category::factory()->for($owner, 'owner')->create();
    Budget::factory()->for($owner, 'owner')->create(['category_id' => $food->id, 'month' => '2026-02', 'limit_minor' => 20000]);
    $charges = Transaction::factory()->for($owner, 'owner')->for($food)->pen();
    foreach (['2025-12-01' => 3000, '2026-01-01' => 10000, '2026-02-01' => 15000, '2026-03-01' => 15000] as $date => $amount) {
        $charges->create(['occurred_on' => $date, 'amount_minor' => $amount]);
    }
    $this->actingAs($owner)->get('/budgets?period=quarter&anchor=2026-02-01')->assertInertia(fn (Assert $p) => $p
        ->where('summary.actual_minor', '30000')->where('summary.limit_minor', '40000')->where('budgets.0.actual_minor', '30000')
        ->where("editor_months.{$food->id}.2026-01.actual_minor", '10000')
        ->has('budgets.0.transactions', 2)->where('budgets.0.transactions.1.date', '2026-02-01')
        ->where('summary.outside_minor', '10000')->where('summary.outside_history.11.actual_minor', '3000')
        ->has('summary.outside.0.transactions', 1)->where('summary.outside.0.transactions.0.date', '2026-01-01')
        ->where('summary.outside.0.history.11.actual_minor', '3000')->where('summary.coverage_percent', 75));
    $this->get('/budgets?period=quarter&anchor=2026-04-01')->assertInertia(fn (Assert $p) => $p
        ->where('budgets.0.history.11.actual_minor', '30000')->where('summary.outside_history.11.actual_minor', '10000'));
});
