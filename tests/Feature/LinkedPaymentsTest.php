<?php

use App\Models\Category;
use App\Models\Debt;
use App\Models\RecurringExpense;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2028-03-13 18:00 UTC'));
    $this->owner = User::factory()->create();
    $this->actingAs($this->owner);
    $this->category = Category::factory()->for($this->owner, 'owner')->create();
    $this->loan = ['name' => 'Workshop', 'counterparty' => 'Studio', 'currency' => 'PEN', 'direction' => 'owed', 'opening_balance_minor' => '36000', 'opened_on' => '2028-02-10', 'repayment_mode' => 'spending', 'category_id' => $this->category->id];
    $this->bill = ['name' => 'Studio', 'amount' => '120', 'currency' => 'PEN', 'frequency' => 'monthly', 'first_due_on' => '2028-03-12', 'category_id' => $this->category->id];
});

test('an installment stays in its category once when an existing purchase pays down a linked debt', function () {
    $this->post('/recurring-expenses', $this->bill)->assertSessionHasNoErrors();
    $this->post('/debts', [...$this->loan, 'plan_mode' => 'link', 'plan_id' => RecurringExpense::sole()->id])->assertSessionHasNoErrors();
    $debt = Debt::sole();
    $payment = Transaction::factory()->for($this->owner, 'owner')->for($this->category)->spending()->pen()->create(['amount_minor' => 12000, 'occurred_on' => '2028-03-12', 'description' => 'Studio']);
    $this->post(route('debts.entries.store', $debt), ['kind' => 'repayment', 'transaction_id' => $payment->id, 'principal_minor' => 11100, 'interest_minor' => 900])->assertSessionHasNoErrors();
    $this->get('/breakdown?period=month&anchor=2028-03-01')->assertInertia(fn (Assert $p) => $p->where('summary.PEN.net_spending_minor', '12000')->where('summary.PEN.debt_payments_made_minor', '12000')
        ->where('transaction_days.0.transactions.0.category_amounts_minor.'.$this->category->id, '12000'));
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->where('occurrences.0.status', 'paid')->where('occurrences.0.transaction_id', $payment->id));
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.actual_minor', '12000')->where('summary.planned_minor', '0')->where('summary.limit_minor', '12000')->where('budgets.0.category.id', $this->category->id)->where('summary.available_minor', '0'));
    $this->get('/debts/'.$debt->id)->assertInertia(fn (Assert $p) => $p->where('debt.balance_minor', '24000')->where('entries.0.interest_minor', '900'));
});

test('scheduled payments reserve only unpaid amounts and stop at the last installment', function () {
    $this->post('/debts', [...$this->loan, 'plan_mode' => 'fixed', 'payment_minor' => '15500', 'first_due_on' => '2028-03-12'])->assertSessionHasNoErrors();
    $debt = Debt::sole();
    $this->post(route('debts.entries.store', $debt), ['kind' => 'repayment', 'occurred_on' => '2028-03-13', 'amount' => '40', 'description' => 'First part'])->assertSessionHasNoErrors();
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->has('occurrences', 3)->where('occurrences.0.outstanding_minor', '11500')->where('occurrences.2.amount_minor', '5000'));
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '11500')->where('summary.actual_minor', '4000')->where('summary.limit_minor', '15500')->has('summary.commitments', 2));
    $this->post(route('debts.entries.store', $debt), ['kind' => 'repayment', 'occurred_on' => '2028-03-13', 'amount' => '115', 'description' => 'Second part'])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '0')->where('summary.actual_minor', '15500')->where('summary.limit_minor', '15500'));
});

test('recording a unique direct charge links the plan and undo removes its debt effect', function () {
    $this->post('/debts', [...$this->loan, 'plan_mode' => 'count', 'installment_count' => 3, 'first_due_on' => '2028-03-12'])->assertSessionHasNoErrors();
    $this->post('/transactions', ['kind' => 'spending', 'direction' => 'debit', 'currency' => 'PEN', 'amount' => '120', 'occurred_on' => '2028-03-12', 'description' => 'Studio'])->assertSessionHasNoErrors();
    $this->get('/debts/'.Debt::sole()->id)->assertInertia(fn (Assert $p) => $p->where('debt.balance_minor', '24000')->where('entries.0.split_known', false));
    $this->put(route('yearly_payments.occurrences.update', RecurringExpense::sole()), ['scheduled_on' => '2028-03-12', 'action' => 'undo'])->assertSessionHasNoErrors();
    $this->get('/debts/'.Debt::sole()->id)->assertInertia(fn (Assert $p) => $p->where('debt.balance_minor', '36000'));
});

test('a financed purchase affects spending once and the confirmed card portion consumes its reservation', function () {
    $purchase = Transaction::factory()->for($this->owner, 'owner')->spending()->pen()->create(['occurred_on' => '2028-02-10', 'amount_minor' => 36000]);
    $this->post('/debts', [...$this->loan, 'purchase_id' => $purchase->id, 'repayment_mode' => 'financed', 'payment_method' => 'card', 'plan_mode' => 'count', 'installment_count' => 3, 'first_due_on' => '2028-03-12'])->assertSessionHasNoErrors();
    $this->get('/budgets?month=2028-02')->assertInertia(fn (Assert $p) => $p->where('summary.actual_minor', '0')->where('summary.financed_minor', '36000')->where('summary.net_spending_minor', '36000'));
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '12000'));
    $transfer = Transaction::factory()->for($this->owner, 'owner')->pen()->create(['kind' => 'transfer', 'direction' => 'debit', 'transfer_purpose' => 'card_payment', 'amount_minor' => 57000, 'occurred_on' => '2028-03-12']);
    $this->put(route('yearly_payments.occurrences.update', RecurringExpense::sole()), ['scheduled_on' => '2028-03-12', 'transaction_id' => $transfer->id, 'interest_minor' => 225, 'action' => 'match'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('debt_entries', ['card_payment_id' => $transfer->id, 'interest_minor' => 225, 'principal_minor' => 11775, 'split_known' => true]);
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '0')->where('summary.actual_minor', '12000')->where('summary.available_minor', '0')->where('summary.installments_minor', '12000')->where('summary.net_spending_minor', '0'));
    $this->get('/breakdown?period=month&anchor=2028-03-01')->assertInertia(fn (Assert $p) => $p->where('summary.PEN.net_spending_minor', '0')->where('summary.PEN.debt_payments_made_minor', '12000'));
    $this->get('/debts/'.Debt::sole()->id)->assertInertia(fn (Assert $p) => $p->where('debt.balance_minor', '24000'));
});

test('extra payments cap reservations until the owner chooses how to adjust the plan', function () {
    $this->post('/debts', [...$this->loan, 'plan_mode' => 'count', 'installment_count' => 6, 'first_due_on' => '2028-03-12'])->assertSessionHasNoErrors();
    $debt = Debt::sole();
    $this->post(route('debts.entries.store', $debt), ['kind' => 'repayment', 'occurred_on' => '2028-03-12', 'amount' => '160', 'description' => 'Extra payment'])->assertSessionHasNoErrors();
    $this->get('/debts/'.$debt->id)->assertInertia(fn (Assert $p) => $p->where('debt.adjustment_pending', true));
    $this->get('/budgets?month=2028-07')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '2000'));
    $this->put('/debts/'.$debt->id.'/plan', ['strategy' => 'reduce'])->assertSessionHasNoErrors();
    $this->get('/budgets?month=2028-07')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '4000'));
    $this->get('/debts/'.$debt->id)->assertInertia(fn (Assert $p) => $p->where('debt.adjustment_pending', false)->where('debt.balance_minor', '20000'));
});

test('a manual parent limit includes the child reservations only once and an end date is inclusive', function () {
    $parent = Category::factory()->for($this->owner, 'owner')->create();
    $this->category->update(['parent_id' => $parent->id]);
    $this->post('/recurring-expenses', [...$this->bill, 'ends_on' => '2028-04-12'])->assertSessionHasNoErrors();
    $this->post('/budgets', ['category_id' => $parent->id, 'amount' => '320', 'month' => '2028-03', 'currency' => 'PEN'])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.limit_minor', '32000')->has('summary.commitments', 1)->where('summary.available_minor', '20000'));
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->has('occurrences', 2));
});

test('one early payment keeps the scheduled allocations in their due months and undo restores every reservation', function () {
    $this->post('/debts', [...$this->loan, 'plan_mode' => 'date', 'first_due_on' => '2028-04-30', 'payoff_on' => '2028-06-30'])->assertSessionHasNoErrors();
    $url = route('yearly_payments.occurrences.update', RecurringExpense::sole());
    $this->put($url, ['scheduled_on' => '2028-04-30', 'action' => 'confirm', 'paid_on' => '2028-03-11', 'paid_minor' => '18000', 'cover_next' => true])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.actual_minor', '0')->where('summary.outside_minor', '18000')->where('summary.limit_minor', null)->where('summary.planned_minor', '0')->has('summary.commitments', 2));
    $this->get('/budgets?month=2028-05')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '6000')->where('summary.limit_minor', '12000'));
    $this->put($url, ['scheduled_on' => '2028-04-30', 'action' => 'undo'])->assertSessionHasNoErrors();
    $this->get('/budgets?month=2028-04')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '12000'));
    expect(Debt::sole()->balance()->value())->toBe('36000');
    $this->assertDatabaseCount('transactions', 0);
});

test('ambiguous direct payments require confirmation and other owners cannot claim a payment', function () {
    foreach (['Workshop', 'Materials'] as $name) {
        $this->post('/debts', [...$this->loan, 'name' => $name, 'plan_mode' => 'count', 'installment_count' => 3, 'first_due_on' => '2028-03-12'])->assertSessionHasNoErrors();
    }
    $this->post('/transactions', ['kind' => 'spending', 'direction' => 'debit', 'currency' => 'PEN', 'amount' => '120', 'occurred_on' => '2028-03-12', 'description' => 'Studio'])->assertSessionHasNoErrors();
    $this->assertDatabaseCount('debt_entries', 0);
    $plans = RecurringExpense::orderBy('id')->get();
    $url = route('yearly_payments.occurrences.update', $plans[0]);
    $args = ['action' => 'match', 'transaction_id' => Transaction::sole()->id, 'scheduled_on' => '2028-03-12'];
    $this->actingAs(User::factory()->create())->put($url, $args)->assertForbidden();
    $this->actingAs($this->owner)->put($url, $args)->assertSessionHasNoErrors();
    $this->put(route('yearly_payments.occurrences.update', $plans[1]), $args)->assertSessionHasErrors('action');
    $this->assertDatabaseCount('debt_entries', 1);
});

test('missed goals leave the next month unchanged while obligations carry forward once', function () {
    foreach (['goal', 'obligation'] as $type) {
        $this->post('/debts', [...$this->loan, 'plan_type' => $type, 'plan_mode' => 'count', 'installment_count' => 3, 'first_due_on' => '2028-02-12'])->assertSessionHasNoErrors();
    }
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '36000')->has('summary.commitments', 3));
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->where('occurrences.0.status', 'missed')->where('occurrences.1.status', 'overdue'));
});

test('a finite yearly bill stops contributing to the annual plan after its last due date', function () {
    $this->post('/recurring-expenses', ['name' => 'Club membership', 'currency' => 'PEN', 'amount' => '63', 'frequency' => 'yearly', 'due_month_day' => '06-07', 'ends_on' => '2028-06-07'])->assertSessionHasNoErrors();
    $this->travelTo(CarbonImmutable::parse('2029-01-20 18:00 UTC'));
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->where('plan.native_targets.0.annual_target_minor', '0')->where('plan.commitments.0.next_due_on', null));
});

test('linking a plan with an existing matched charge preserves one withdrawal and one paid installment', function () {
    $this->post('/recurring-expenses', $this->bill)->assertSessionHasNoErrors();
    Transaction::factory()->for($this->owner, 'owner')->for($this->category)->spending()->pen()->create(['amount_minor' => 12000, 'occurred_on' => '2028-03-12', 'description' => 'Studio']);
    $this->post('/debts', [...$this->loan, 'plan_mode' => 'link', 'plan_id' => RecurringExpense::sole()->id])->assertSessionHasNoErrors();
    expect(Debt::sole()->balance()->value())->toBe('24000');
    $this->assertDatabaseCount('transactions', 1);
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '0')->where('summary.actual_minor', '12000'));
});

test('linking an older debt to a plan counts the original payment in full and retains its interest details', function () {
    $this->post('/recurring-expenses', $this->bill)->assertSessionHasNoErrors();
    $debt = Debt::factory()->for($this->owner, 'owner')->create(collect($this->loan)->except(['category_id', 'repayment_mode'])->all());
    $this->post(route('debts.entries.store', $debt), ['kind' => 'repayment', 'occurred_on' => '2028-03-12', 'amount' => '120', 'description' => 'Historical charge', 'principal' => '113', 'interest' => '7'])->assertSessionHasNoErrors();
    $original = Transaction::sole()->id;
    $this->put(route('debts.update', $debt), [...$this->loan, 'plan_mode' => 'link', 'plan_id' => RecurringExpense::sole()->id])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('transactions', ['id' => $original, 'kind' => 'spending', 'category_id' => $this->category->id]);
    $this->assertDatabaseHas('debt_entries', ['transaction_id' => $original, 'interest_minor' => 700]);
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '0')->where('summary.actual_minor', '12000'));
    $this->post(route('transactions.void.store', $original))->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '12000')->where('summary.actual_minor', '0'));
    $this->delete(route('transactions.void.destroy', $original))->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '0')->where('summary.actual_minor', '12000'));
});

test('automatic limits include a child commitment once without creating room for unrelated spending', function () {
    $parent = Category::factory()->for($this->owner, 'owner')->create();
    $this->category->update(['parent_id' => $parent->id]);
    $this->post('/recurring-expenses', $this->bill)->assertSessionHasNoErrors();
    $this->post('/recurring-expenses', [...$this->bill, 'name' => 'Printing', 'category_id' => $parent->id, 'amount' => '15'])->assertSessionHasNoErrors();
    Transaction::factory()->for($this->owner, 'owner')->for($this->category)->spending()->pen()->create(['amount_minor' => 2100, 'occurred_on' => '2028-03-08', 'description' => 'Other']);
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.limit_minor', '13500')->where('summary.planned_minor', '13500')->where('summary.available_minor', '-2100')->where('budgets.0.limit_minor', '13500')->where('budgets.0.available_minor', '-2100'));
});

test('an ordinary bill and a loan cannot both automatically claim the same charge', function () {
    $this->post('/recurring-expenses', $this->bill)->assertSessionHasNoErrors();
    $this->post('/debts', [...$this->loan, 'plan_mode' => 'count', 'installment_count' => 3, 'first_due_on' => '2028-03-12'])->assertSessionHasNoErrors();
    $this->post('/transactions', ['kind' => 'spending', 'direction' => 'debit', 'currency' => 'PEN', 'amount' => '120', 'occurred_on' => '2028-03-12', 'description' => 'Studio'])->assertSessionHasNoErrors();
    $this->assertDatabaseCount('debt_entries', 0);
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.planned_minor', '24000'));
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $p) => $p->has('occurrences.0.candidates', 1)->has('occurrences.1.candidates', 1));
});

test('a card transfer can cover two purchases without exceeding the unallocated amount', function () {
    $transfer = Transaction::factory()->for($this->owner, 'owner')->pen()->create(['kind' => 'transfer', 'direction' => 'debit', 'transfer_purpose' => 'card_payment', 'amount_minor' => 16000, 'occurred_on' => '2028-03-12']);
    foreach (['Tools', 'Materials'] as $name) {
        $purchase = Transaction::factory()->for($this->owner, 'owner')->spending()->pen()->create(['occurred_on' => '2028-02-10', 'amount_minor' => 36000]);
        $this->post('/debts', [...$this->loan, 'name' => $name, 'purchase_id' => $purchase->id, 'repayment_mode' => 'financed', 'payment_method' => 'card', 'plan_mode' => 'count', 'installment_count' => 3, 'first_due_on' => '2028-03-12'])->assertSessionHasNoErrors();
    }
    $plans = RecurringExpense::orderBy('id')->get();
    $args = ['scheduled_on' => '2028-03-12', 'transaction_id' => $transfer->id, 'action' => 'match'];
    $this->put(route('yearly_payments.occurrences.update', $plans[0]), $args)->assertSessionHasNoErrors();
    $this->put(route('yearly_payments.occurrences.update', $plans[1]), $args)->assertSessionHasErrors('action');
    $this->put(route('yearly_payments.occurrences.update', $plans[1]), [...$args, 'paid_minor' => 4000])->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.actual_minor', '16000')->where('summary.planned_minor', '8000'));
    $this->post(route('transactions.void.store', $transfer))->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.actual_minor', '0')->where('summary.planned_minor', '24000'));
    $this->delete(route('transactions.void.destroy', $transfer))->assertSessionHasNoErrors();
    $this->get('/budgets')->assertInertia(fn (Assert $p) => $p->where('summary.actual_minor', '16000')->where('summary.planned_minor', '8000'));
    $this->assertDatabaseCount('transactions', 3);
});

test('a financed purchase cannot double as a repayment of another debt', function () {
    $purchase = Transaction::factory()->for($this->owner, 'owner')->spending()->pen()->create(['occurred_on' => '2028-02-10', 'amount_minor' => 36000]);
    $this->post('/debts', [...$this->loan, 'purchase_id' => $purchase->id, 'repayment_mode' => 'financed', 'payment_method' => 'card', 'plan_mode' => 'count', 'installment_count' => 3, 'first_due_on' => '2028-03-12'])->assertSessionHasNoErrors();
    $this->post('/debts', [...$this->loan, 'name' => 'Other'])->assertSessionHasNoErrors();
    $other = Debt::where('name', 'Other')->sole();
    $this->post(route('debts.entries.store', $other), ['kind' => 'repayment', 'transaction_id' => $purchase->id])->assertSessionHasErrors('debt_id');
    $this->assertDatabaseCount('debt_entries', 0);
});

test('editing a linked plan keeps partial payments on their installment and protects paid dates', function () {
    $this->post('/debts', [...$this->loan, 'plan_mode' => 'count', 'installment_count' => 3, 'first_due_on' => '2028-03-12'])->assertSessionHasNoErrors();
    $plan = RecurringExpense::sole();
    $billUrl = route('yearly_payments.occurrences.update', $plan);
    $editUrl = route('yearly_payments.update', $plan);
    $this->put($billUrl, ['scheduled_on' => '2028-04-12', 'action' => 'confirm', 'paid_minor' => 4000])->assertSessionHasNoErrors();
    $input = [...$this->bill, 'occurrence_count' => 3, 'amount' => '130'];
    $this->put($editUrl, [...$input, 'first_due_on' => '2028-03-13'])->assertSessionHasErrors('first_due_on');
    $this->put($editUrl, [...$input, 'occurrence_count' => 1])->assertSessionHasErrors('ends_on');
    $this->put($editUrl, $input)->assertSessionHasNoErrors();

    $this->get('/recurring-expenses')->assertInertia(fn (Assert $page) => $page
        ->where('occurrences.1.scheduled_on', '2028-04-12')
        ->where('occurrences.1.paid_minor', '4000')
        ->where('occurrences.1.outstanding_minor', '9000'));
    $this->put($billUrl, ['scheduled_on' => '2028-04-12', 'action' => 'undo'])->assertSessionHasNoErrors();
    expect(Debt::sole()->balance()->value())->toBe('36000');
    $this->assertDatabaseCount('transactions', 0);
});

test('paid history outside a revised schedule stays separate when the plan is linked to a debt', function () {
    $this->post('/recurring-expenses', $this->bill)->assertSessionHasNoErrors();
    $plan = RecurringExpense::sole();
    $charge = Transaction::factory()->for($this->owner, 'owner')->for($this->category)->spending()->pen()->create([
        'amount_minor' => 12000, 'occurred_on' => '2028-03-13', 'description' => 'Studio',
    ]);
    $this->put(route('yearly_payments.update', $plan), [...$this->bill, 'first_due_on' => '2028-03-16'])->assertSessionHasNoErrors();
    $this->post('/debts', [...$this->loan, 'plan_mode' => 'link', 'plan_id' => $plan->id])->assertSessionHasNoErrors();

    $this->get('/recurring-expenses')->assertInertia(fn (Assert $page) => $page
        ->where('occurrences.0.transaction_id', $charge->id)
        ->where('occurrences.0.scheduled_on', '2028-03-12')
        ->has('occurrences.1.candidates', 0)
        ->where('occurrences.1.outstanding_minor', '12000'));
    $this->put(route('yearly_payments.occurrences.update', $plan), [
        'scheduled_on' => '2028-03-12', 'action' => 'undo',
    ])->assertSessionHasNoErrors();
    $this->get('/recurring-expenses')->assertInertia(fn (Assert $page) => $page
        ->where('occurrences.0.scheduled_on', '2028-03-16'));
    expect(Debt::sole()->balance()->value())->toBe('36000');
    $this->assertDatabaseCount('transactions', 1);
});
