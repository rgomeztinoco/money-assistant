<?php

use App\Models\Budget;
use App\Models\Category;
use App\Models\RecurringExpense;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 16:00 UTC'));
    $this->owner = User::factory()->create();
    $this->actingAs($this->owner);
    $this->category = Category::factory()->for($this->owner, 'owner')->create();
    Budget::factory()->for($this->owner, 'owner')->create(['category_id' => $this->category->id, 'currency' => 'PEN', 'month' => '2026-01', 'limit_minor' => 50000]);
    $this->input = ['name' => 'Internet', 'amount' => '90', 'currency' => 'PEN', 'frequency' => 'monthly', 'first_due_on' => '2026-01-15', 'category_id' => $this->category->id];
    $this->charges = Transaction::factory()->for($this->owner, 'owner')->for($this->category)->spending()->pen()->state(['description' => 'Internet', 'amount_minor' => 9000, 'occurred_on' => '2026-01-15']);
});

test('a recurring expense created from spending reserves the next bill and replaces it with one matching charge', function () {
    $source = $this->charges->create(['occurred_on' => '2025-12-15']);
    $this->post(route('transactions.yearly_payment.store', $source), $this->input)->assertSessionHasNoErrors();
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->where('occurrences.0.status', 'planned')->where('plan.native_targets.0.annual_target_minor', '0')->has('plan.commitments', 0)->where('recurring_plans.0.frequency', 'monthly'));
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.actual_minor', '0')->where('summary.planned_minor', '9000')->where('summary.available_minor', '41000'));
    $charge = $this->charges->create(['category_id' => null]);
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->where('occurrences.0.status', 'paid')->where('occurrences.0.transaction_id', $charge->id));
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.actual_minor', '9000')->where('summary.planned_minor', '0')->where('summary.recurring_paid_minor', '9000')->where('summary.available_minor', '41000'));
});

test('amount differences and competing charges require confirmation and undo restores the reservation', function (bool $ambiguous) {
    $this->post('/recurring-expenses', $this->input)->assertSessionHasNoErrors();
    $charge = $this->charges->create(['amount_minor' => $ambiguous ? 9000 : 9500]);
    if ($ambiguous) {
        $this->charges->create();
    }
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->where('occurrences.0.status', 'planned')->has('occurrences.0.candidates', $ambiguous ? 2 : 1));
    $url = route('yearly_payments.occurrences.update', RecurringExpense::firstOrFail());
    $this->put($url, ['scheduled_on' => '2026-01-15', 'action' => 'match', 'transaction_id' => $charge->id])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '0')->where('summary.recurring_paid_minor', (string) $charge->amount_minor));
    $this->put($url, ['scheduled_on' => '2026-01-15', 'action' => 'undo'])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '9000')->where('summary.recurring_paid_minor', '0'));
})->with([true, false]);

test('overdue and current reservations stay separate through a skip or date change', function () {
    $this->post('/recurring-expenses', [...$this->input, 'first_due_on' => '2025-12-31'])->assertSessionHasNoErrors();
    $url = route('yearly_payments.occurrences.update', RecurringExpense::firstOrFail());
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->where('occurrences.0.status', 'overdue')->where('occurrences.1.due_on', '2026-01-31')->where('occurrences.2.due_on', '2026-02-28'));
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '18000')->where('summary.overdue_minor', '9000')->where('budgets.0.available_minor', '32000'));
    $this->put($url, ['scheduled_on' => '2025-12-31', 'action' => 'skip'])->assertSessionHasNoErrors();
    $this->put($url, ['scheduled_on' => '2026-01-31', 'action' => 'reschedule', 'rescheduled_to' => '2026-02-02'])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '0'));
    $this->get('/budgets?period=month&anchor=2026-02-01')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '18000'));
    $this->assertDatabaseCount('transactions', 0);
});

test('annual savings include the cushion but only the bill is reserved in the due month', function () {
    $this->post('/recurring-expenses', [...$this->input, 'frequency' => 'yearly', 'amount' => '2400', 'cushion' => '120', 'first_due_on' => '2026-11-05'])->assertSessionHasNoErrors();
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->where('plan.native_targets.0.monthly_recommendation_minor', '21000'));
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '0'));
    $this->get('/budgets?period=month&anchor=2026-11-01')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '240000'));
});

test('only the owner can match a valid bill to an eligible charge', function () {
    $this->post('/recurring-expenses', $this->input)->assertSessionHasNoErrors();
    $plan = RecurringExpense::firstOrFail();
    $url = route('yearly_payments.occurrences.update', $plan);
    $data = ['scheduled_on' => '2026-01-15', 'action' => 'match'];
    $other = User::factory()->create();
    $this->put($url, $data + ['transaction_id' => $this->charges->create(['user_id' => $other->id])->id])->assertNotFound();
    foreach ([['currency' => 'USD'], ['description' => 'Unrelated'], ['occurred_on' => '2026-01-11'], ['voided_at' => now()]] as $attributes) {
        $this->put($url, $data + ['transaction_id' => $this->charges->create($attributes)->id])->assertSessionHasErrors('action');
    }
    $this->actingAs($other)->put($url, ['action' => 'skip', 'scheduled_on' => '2026-01-15'])->assertForbidden();
    $this->assertDatabaseCount('recurring_expense_occurrences', 0);
});

test('pausing a weekly plan keeps matched spending out of the ordinary pace and resuming skips paused dates', function () {
    $this->post('/recurring-expenses', [...$this->input, 'frequency' => 'weekly'])->assertSessionHasNoErrors();
    $this->charges->create();
    $url = route('yearly_payments.state.update', RecurringExpense::firstOrFail());
    $this->put($url, ['is_active' => false])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.recurring_paid_minor', '9000')->where('summary.planned_minor', '0'));
    $this->travelTo(CarbonImmutable::parse('2026-01-26 16:00 UTC'));
    $this->put($url, ['is_active' => true])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.recurring_paid_minor', '9000')->where('summary.planned_minor', '9000')->where('summary.overdue_minor', '0'));
});

test('a price change keeps the paid bill linked and only changes future reservations', function () {
    $this->post('/recurring-expenses', $this->input)->assertSessionHasNoErrors();
    $this->charges->create();
    $plan = RecurringExpense::firstOrFail();
    $this->put(route('yearly_payments.update', $plan), [...$this->input, 'amount' => '105'])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.recurring_paid_minor', '9000')->where('summary.planned_minor', '0'));
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->where('recurring_plans.0.next_due_on', '2026-02-15')->where('occurrences.1.amount_minor', '10500'));
});

test('moving a paid bill by one day keeps the match in the plan, Home and Budgets until Undo', function () {
    $this->post('/recurring-expenses', $this->input)->assertSessionHasNoErrors();
    $plan = RecurringExpense::sole();
    $url = route('yearly_payments.occurrences.update', $plan);
    $charge = $this->charges->create(['amount_minor' => 9500]);
    $this->put($url, ['scheduled_on' => '2026-01-15', 'action' => 'match', 'transaction_id' => $charge->id])->assertSessionHasNoErrors();

    $this->put(route('yearly_payments.update', $plan), [...$this->input, 'first_due_on' => '2026-01-16'])->assertSessionHasNoErrors();

    $this->get('/recurring-expenses')->assertInertia(fn (Assert $page) => $page
        ->where('occurrences.0.scheduled_on', '2026-01-16')
        ->where('occurrences.0.due_on', '2026-01-16')
        ->where('occurrences.0.transaction_id', $charge->id)
        ->where('recurring_plans.0.next_due_on', '2026-02-16'));
    $this->get('/?currency=PEN')->assertInertia(fn (Assert $page) => $page
        ->where('upcoming_bills.0.due_on', '2026-02-16')
        ->where('budget_snapshots.0.available_minor', '40500'));
    $this->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->where('summary.recurring_paid_minor', '9500')
        ->where('summary.planned_minor', '0')
        ->where('summary.available_minor', '40500'));

    $this->put($url, ['scheduled_on' => '2026-01-16', 'action' => 'undo'])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->where('summary.actual_minor', '9500')
        ->where('summary.planned_minor', '9000')
        ->where('summary.recurring_paid_minor', '0'));
    $this->assertDatabaseCount('transactions', 1);
});

test('a paid bill outside the revised schedule stays visible until Undo without reviving the old bill', function (array $changes) {
    $this->post('/recurring-expenses', $this->input)->assertSessionHasNoErrors();
    $plan = RecurringExpense::sole();
    $charge = $this->charges->create();
    $this->put(route('yearly_payments.update', $plan), [...$this->input, ...$changes])->assertSessionHasNoErrors();

    $this->get('/recurring-expenses')->assertInertia(fn (Assert $page) => $page
        ->where('occurrences.0.scheduled_on', '2026-01-15')
        ->where('occurrences.0.status', 'paid')
        ->where('occurrences.0.transaction_id', $charge->id)
        ->where('occurrences.0.currency', 'PEN'));
    $this->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->where('summary.recurring_paid_minor', '9000')
        ->where('summary.planned_minor', '0'));

    $this->put(route('yearly_payments.occurrences.update', $plan), [
        'scheduled_on' => '2026-01-15', 'action' => 'undo',
    ])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $page) => $page
        ->where('summary.recurring_paid_minor', '0')
        ->where('summary.actual_minor', '9000')
        ->where('summary.planned_minor', '0'));
})->with([
    'new start' => [['first_due_on' => '2026-02-20']],
    'no due date' => [['frequency' => 'yearly', 'first_due_on' => null]],
    'different currency' => [['first_due_on' => '2026-02-01', 'currency' => 'USD']],
]);

test('later schedule edits cannot use a paid bill in another currency to cover a new bill', function () {
    $this->post('/recurring-expenses', $this->input)->assertSessionHasNoErrors();
    $plan = RecurringExpense::sole();
    $charge = $this->charges->create();
    foreach (['2026-02-01', '2026-01-16'] as $date) {
        $this->put(route('yearly_payments.update', $plan), [
            ...$this->input, 'currency' => 'USD', 'first_due_on' => $date,
        ])->assertSessionHasNoErrors();
    }

    $this->get('/recurring-expenses')->assertInertia(fn (Assert $page) => $page
        ->where('occurrences.0.scheduled_on', '2026-01-15')
        ->where('occurrences.0.transaction_id', $charge->id)
        ->where('occurrences.0.currency', 'PEN')
        ->where('occurrences.1.scheduled_on', '2026-01-16')
        ->where('occurrences.1.currency', 'USD')
        ->where('occurrences.1.status', 'planned'));
});

test('old recurring expense bookmarks preserve the selected plan on the new route', function () {
    $this->get('/yearly-payments?plan=17')->assertStatus(301)->assertRedirect('/recurring-expenses?plan=17');
    $this->get('/yearly-payments')->assertRedirect('/recurring-expenses');
});

test('a weekly budget keeps the scheduled price after matching a different amount and an extra visit', function () {
    Budget::query()->delete();
    $input = [...$this->input, 'frequency' => 'weekly', 'first_due_on' => '2026-01-07'];
    $this->post('/recurring-expenses', $input)->assertSessionHasNoErrors();
    $plan = RecurringExpense::sole();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.limit_minor', '36000'));

    $visit = $this->charges->create(['occurred_on' => '2026-01-07', 'amount_minor' => 11000]);
    $this->put(route('yearly_payments.occurrences.update', $plan), ['scheduled_on' => '2026-01-07', 'action' => 'match', 'transaction_id' => $visit->id])->assertSessionHasNoErrors();
    $this->charges->create(['occurred_on' => '2026-01-09', 'amount_minor' => 9000]);
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p
        ->where('summary.limit_minor', '36000')->where('budgets.0.limit_minor', '36000')
        ->where('budgets.0.monthly.2026-01.limit_minor', '36000')->where('summary.daily.30.pace_minor', '36000')
        ->where('summary.actual_minor', '20000')->where('summary.planned_minor', '27000')
        ->where('summary.available_minor', '-11000')->where('summary.commitments.0.expected_minor', '9000')
        ->where('summary.commitments.0.amount_minor', '11000'));

    $this->put(route('yearly_payments.update', $plan), [...$input, 'amount' => '100'])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.limit_minor', '38000'));
});

test('linking a differently priced visit to a weekly plan consumes one reservation', function () {
    Budget::query()->delete();
    $this->post('/recurring-expenses', [...$this->input, 'frequency' => 'weekly'])->assertSessionHasNoErrors();
    $visit = $this->charges->create(['amount_minor' => 8000, 'description' => 'Visit']);
    $this->post(route('transactions.yearly_payment.store', $visit), ['yearly_payment_id' => RecurringExpense::sole()->id])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p
        ->where('summary.limit_minor', '27000')->where('summary.actual_minor', '8000')
        ->where('summary.planned_minor', '18000')->where('summary.available_minor', '1000'));
});

test('an extra linked visit does not reopen the bill paid on its due date', function () {
    Budget::query()->delete();
    $this->post('/recurring-expenses', [...$this->input, 'frequency' => 'weekly', 'first_due_on' => '2026-01-07'])->assertSessionHasNoErrors();
    $plan = RecurringExpense::sole();
    foreach (['2026-01-07', '2026-01-09'] as $date) {
        $this->charges->create(['occurred_on' => $date, 'recurring_expense_id' => $plan->id]);
    }
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p
        ->where('summary.limit_minor', '36000')->where('summary.actual_minor', '18000')
        ->where('summary.planned_minor', '27000')->where('summary.available_minor', '-9000'));
});

test('a payment one day early keeps its expected amount in the due month and the category history', function () {
    Budget::query()->delete();
    $this->travelTo(CarbonImmutable::parse('2026-03-04 16:00 UTC'));
    $this->post('/recurring-expenses', [...$this->input, 'first_due_on' => '2026-02-01'])->assertSessionHasNoErrors();
    $this->charges->create(['occurred_on' => '2026-01-31']);
    $this->get('/budgets?month=2026-01')->assertInertia(fn (Assert $p) => $p
        ->where('summary.outside_minor', '9000')->where('summary.limit_minor', null)
        ->where('summary.matched_minor', '9000')->where('summary.expected_minor', '0'));
    $this->get('/budgets?month=2026-02')->assertInertia(fn (Assert $p) => $p
        ->where('summary.limit_minor', '9000')->where('summary.actual_minor', '0')->where('summary.planned_minor', '0')
        ->where('summary.expected_minor', '9000')->where('summary.matched_minor', '0')->has('summary.commitments', 1));
    $this->get('/budgets?month=2026-03')->assertInertia(fn (Assert $p) => $p
        ->where('budgets.0.history.11.limit_minor', '9000')->where('budgets.0.history.11.actual_minor', '0'));
});

test('a late manual match preserves the closed plan and only uses current funds if covered', function (bool $continues) {
    Budget::query()->delete();
    $this->travelTo(CarbonImmutable::parse('2026-02-10 16:00 UTC'));
    $this->post('/recurring-expenses', $this->input + ($continues ? [] : ['ends_on' => '2026-01-31']))->assertSessionHasNoErrors();
    $plan = RecurringExpense::sole();
    $this->get('/budgets?month=2026-01')->assertInertia(fn (Assert $p) => $p->where('summary.available_minor', '9000')
        ->where('summary.planned_minor', '0')->where('summary.unpaid_minor', '9000'));
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', $continues ? '18000' : '0')
        ->where('summary.outside_overdue_minor', $continues ? '0' : '9000'));
    $charge = $this->charges->create(['occurred_on' => '2026-02-02', 'amount_minor' => 9500]);
    $this->getJson(route('yearly_payments.matches', [$plan, 'scheduled_on' => '2026-01-15', 'month' => '2026-02']))->assertJsonPath('0.id', $charge->id);
    $this->put(route('yearly_payments.occurrences.update', $plan), ['scheduled_on' => '2026-01-15', 'action' => 'match', 'manual' => true, 'transaction_id' => $charge->id])->assertSessionHasNoErrors();
    $this->get('/budgets?month=2026-01')->assertInertia(fn (Assert $p) => $p->where('summary.limit_minor', '9000')
        ->where('summary.actual_minor', '0')->where('summary.unpaid_minor', '9000')->where('summary.commitments.0.date', '2026-02-02'));
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.actual_minor', $continues ? '9500' : '0')
        ->where('summary.planned_minor', $continues ? '9000' : '0')->where('summary.outside_minor', $continues ? '0' : '9500')
        ->where('summary.outside_overdue_minor', '0')->where('summary.available_minor', $continues ? '-9500' : null));
})->with([true, false]);

test('manual search and matching reject unavailable charges and preserve automatic matches', function () {
    $this->post('/recurring-expenses', [...$this->input, 'first_due_on' => '2025-12-15'])->assertSessionHasNoErrors();
    $plan = RecurringExpense::sole();
    $used = $this->charges->create();
    $voided = $this->charges->create(['voided_at' => now()]);
    $foreign = $this->charges->create(['user_id' => User::factory()->create()->id]);
    $usd = $this->charges->usd()->create();
    $eligible = $this->charges->create(['description' => 'Another description', 'occurred_on' => '2026-01-06']);
    $search = route('yearly_payments.matches', [$plan, 'scheduled_on' => '2025-12-15', 'month' => '2026-01']);
    $this->getJson($search)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $eligible->id);
    $url = route('yearly_payments.occurrences.update', $plan);
    $data = ['scheduled_on' => '2025-12-15', 'action' => 'match', 'manual' => true];
    foreach ([$used, $voided, $usd] as $charge) {
        $this->put($url, $data + ['transaction_id' => $charge->id])->assertSessionHasErrors('action');
    }
    $this->put($url, $data + ['transaction_id' => $foreign->id])->assertNotFound();
    $this->actingAs(User::factory()->create())->getJson($search)->assertForbidden();
});
