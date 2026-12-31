# Represent all confirmed money movements as Transactions

Accepted. The [linked payment rules](#linked-payments) supersede the original repayment and monthly target rules below.

## Original decision

Every confirmed posted movement is represented by one Transaction with two independent facts: Movement Direction records whether money moved out or in, while Transaction Kind records Spending, Refund or reimbursement, Income, Transfer, or Debt. Statement confirmation links every actual Statement Movement to a Transaction and continues to exclude balances, limits, headings, and other informational values.

Period reporting keeps currencies separate and exposes separate summaries: Net Spending is Spending minus Refunds and reimbursements; Income is separate; and Moved to Savings is outbound Savings Transfers minus inbound Savings Transfers. Card payments and ordinary internal Transfers affect none of these summaries. Debt principal contributes neither to Net Spending nor Income. Full repayments made and collected remain visible as separate period totals for each currency. The model does not calculate net external cash flow.

Spending and Refunds may use Spending Categories, Merchant Rules, Receipt Breakdowns, and Refund relationships. Income uses its separate Income Source taxonomy. Transfers use a Transfer Purpose, with Savings summarized and card payments or other internal Transfers excluded from Spending and Income.

The debt-management MVP in issues #255, #257, and #258 intentionally extends this decision with Debt and a limited DebtEntry obligation ledger. Opening balances, explicit dated interest charges, and signed non-cash adjustments create no Transaction. Additional borrowing, lending, repayments, and collections reuse one Transaction for each actual posted movement. Explicit owner allocation preserves a Transaction's identity, full posted amount, source references, currency, and independent Movement Direction. Corrections, voiding, and restoration keep its obligation effect and reports consistent.

A repayment has an exact debt-specific principal/interest allocation, without repurposing Receipt Breakdown. Paid interest contributes to Net Spending and may use an owner-assigned Spending Category; received interest contributes to Income under the fixed Interest received source. The full repayment reduces the obligation once. A newly confirmed interest charge can be saved atomically with a payment but remains independent when the payment is edited, reassigned, unlinked, or voided. An incorrect charge is corrected with a dated signed balance adjustment.

Optional monthly targets compare with full non-voided repayments in the current Lima calendar month. Outgoing and incoming commitments and currencies remain separate. Settled debts add no active commitment. Home shows current outstanding balances separately from selected-period financial totals. Financial MCP exposes owner-scoped read-only debt and allocation reads under the existing financial-data permission and source privacy contract.

This extension does not introduce full account balances, net worth, home-equity accounting, a general accounting engine, or automatic migration of mortgage and card-payment classifications. A full mortgage payment may remain Spending under Housing. It supersedes ADR-0001 and ADR-0002.

## Linked payments

Each posted movement still has one Transaction. A debt link can now coexist with Spending. The payment plan supplies recurring reservations and monthly progress.

### Reporting contract

| Event | Breakdown | Budget | Debt |
| --- | --- | --- | --- |
| Direct repayment counted as Spending | Full Transaction in the selected Category | Replace the reservation with the amount paid on the payment date | Apply the payment once |
| Purchase financed after it was recorded | Keep the purchase in its original Category and period | Replace the financed purchase's budget contribution with installments under Debt payments | Link the purchase as the origin of the plan |
| Installment covered by a card payment | Card payment stays a Transfer | Apply only the confirmed portion to the installment | Reduce the linked obligation once |
| Borrowing or lending | No Spending or Income | No installment payment | Record funding in the correct direction |
| Collection | Only known interest received counts as Income | Show expected collections separately from spending capacity | Reduce the receivable |

The **total payable** is the sum of payments still required under the agreement. It can include future financing interest. A creditor's **outstanding balance** can instead represent the amount still to be amortized. Keep the basis explicit when reconciling a schedule. Never add financing charges already included in a total, or subtract an entire installment from principal alone. With an inclusive total, each payment reduces the remaining payable by its full amount. An optional principal and interest split explains a payment without changing Spending. Unknown interest remains distinct from zero.

### Simple schedules

An owner can track a debt without a schedule, link an existing recurring payment, or generate a monthly plan from the total payable, first due date and a fixed amount, installment count or payoff date. The final installment absorbs rounding. An occurrence retains its original scheduled date when rescheduled. Ordinary recurring payments can also have an inclusive end date or count.

An unambiguous direct match requires a compatible merchant, currency, amount and date within three days. Card allocations require confirmation. A partial payment leaves the remainder due. A payment may cover multiple installments. Confirmation without a separate Transaction records the payment on the debt. Ambiguous charges remain available for review.

Overdue obligations carry into the current budget once. Missed personal goals do not double the next reservation. After an extra payment the owner chooses whether to finish earlier or lower future installments. Until then reservations are capped at the remaining payable, earliest first. A settled debt stops reserving money.

A manual category limit or covering parent limit takes precedence. Otherwise paid and outstanding commitments supply the automatic allocation. Unrelated spending cannot increase that allocation. Paid amounts count on their payment dates. The limit editor uses the full selected month and calculates the total limit and available amount in either direction.

### Deferred work

[Issue #291](https://github.com/rgomeztinoco/money-assistant/issues/291) covers lender-provided schedules, revised schedules after additional payments and structured creation through MCP. A schedule alone cannot establish that a payment happened.

### Transition safeguards

Use additive schema changes before retiring existing links or monthly targets. Keep historical decisions and payment splits. A target alone cannot supply a due date, and an old interest Category cannot identify the full payment's Category. Preview ambiguous classifications, already-counted purchases and schedule differences privately. Verify balances, totals, source identities and reservation changes before applying a one-time reconciliation after deployment. Keep existing data intact on a mismatch. Retire legacy fields only once reads and reconciliation no longer depend on them.
