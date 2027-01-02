<?php

namespace App\Mcp\Tools;

use App\Actions\Budgets\ReadBudgets;
use App\Actions\Reporting\ReportingPeriod;
use App\BudgetGroup;
use App\Currency;
use App\Http\Requests\IndexBudgetsRequest;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_budgets')]
#[Description('Read category limits, groups, budget consumption, outstanding reservations and available amounts in one currency. Defaults to PEN and the current reporting month. Supply month (YYYY-MM), or period and anchor (YYYY-MM-DD), or period custom with inclusive date_from and date_to up to one year. Pass category_id to focus the summary and include 12 previous equivalent periods. Overall actual_minor includes covered spending only. Outside and uncategorized amounts are separate. Total includes all three, replacing financed purchases with installments. Coverage uses purchases before refunds. Closed periods report unpaid amounts separately. A null limit means no plan. Parents include children. Use the summary to avoid double counting. All amounts are exact minor-unit strings.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GetBudgets extends Tool
{
    private const array Periods = ['week', 'month', 'quarter', 'year', 'custom'];

    public function handle(Request $request, ReadBudgets $read): ResponseFactory|Response
    {
        $owner = $request->user();
        assert($owner instanceof User);
        $filters = $this->filters($request);
        $currency = Currency::from($filters['currency'] ?? 'PEN');
        $report = $read->handle($owner, $currency, ReportingPeriod::fromFilters($filters));
        $categoryId = $filters['category_id'] ?? null;
        $categories = [];
        $summary = $report['summary'];
        $scope = 'budgeted_categories';

        foreach ([...$report['budgets'], ...$report['unbudgeted']] as $row) {
            $category = $row['category'];
            if ($categoryId !== null && $category['id'] !== $categoryId) {
                continue;
            }

            $categories[] = [
                'category_id' => $category['id'],
                'path' => $category['path'],
                'group' => $category['group'],
                'override' => $category['override'],
                'archived' => $category['archived'] ?? false,
                ...Arr::only($row, ['limit_minor', 'actual_minor', 'remaining_minor', 'planned_minor', 'available_minor']),
            ];
            if ($categoryId !== null) {
                $scope = 'category';
                $summary = $row;
            }
        }
        if ($categoryId !== null && $categories === []) {
            return Response::error('Category not found for this period.');
        }

        return Response::structured([
            ...Arr::only($report, ['currency', 'today', 'period']),
            'scope' => $scope,
            'summary' => Arr::only($summary, ['outside_minor', 'outside_overdue_minor', 'overdue_minor', 'total_minor', 'uncategorized_minor', 'coverage_percent', 'financed_minor', 'installments_minor', 'net_spending_minor', 'unpaid_minor', 'limit_minor', 'actual_minor', 'remaining_minor', 'planned_minor', 'available_minor', 'matched_minor', 'expected_minor']),
            'categories' => $categories,
            ...$categoryId !== null ? ['history' => $summary['history']] : [
                'outside' => array_map(fn (array $item) => Arr::only($item, ['category_id', 'path', 'amount_minor']), $summary['outside']),
                'outside_history' => $summary['outside_history'],
            ],
        ]);
    }

    private function filters(Request $request): array
    {
        $rules = [
            'currency' => ['sometimes', 'required', Rule::enum(Currency::class)],
            'category_id' => ['sometimes', 'required', 'integer:strict', 'min:1'],
            'month' => ['sometimes', 'required', 'string', IndexBudgetsRequest::MonthRule, 'missing_with:period,anchor'],
            'period' => ['sometimes', 'required', Rule::in(self::Periods)],
            'anchor' => ['sometimes', 'required', 'date_format:Y-m-d', 'not_regex:/^0000-/', 'missing_if:period,custom'],
            'date_from' => ['required_if:period,custom', 'missing_unless:period,custom', 'date_format:Y-m-d', 'not_regex:/^0000-/'],
            'date_to' => ['required_if:period,custom', 'missing_unless:period,custom', 'date_format:Y-m-d', 'not_regex:/^0000-/', 'after_or_equal:date_from'],
        ];
        Validator::validate(['arguments' => $request->all()], ['arguments' => 'array:'.implode(',', array_keys($rules))]);
        $filters = Validator::make($request->all(), $rules)->after(IndexBudgetsRequest::checkRange(...))->validate();
        if (isset($filters['month'])) {
            $filters['anchor'] = $filters['month'].'-01';
        }

        $filters['period'] ??= 'month';

        return $filters;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'currency' => $schema->string()->enum(Currency::class)->default('PEN'),
            'category_id' => $schema->integer()->min(1),
            'month' => $schema->string()->pattern(IndexBudgetsRequest::MonthPattern),
            'period' => $schema->string()->enum(self::Periods),
            'anchor' => $schema->string()->format('date'),
            'date_from' => $schema->string()->format('date'),
            'date_to' => $schema->string()->format('date'),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        $period = $schema->object([
            'unit' => $schema->string()->enum(self::Periods)->required(),
            'anchor' => $schema->string()->required(),
            'date_from' => $schema->string()->required(),
            'date_to' => $schema->string()->required(),
        ])->withoutAdditionalProperties()->required();
        $amounts = [
            'limit_minor' => $schema->string()->nullable()->required(),
            'actual_minor' => $schema->string()->required(),
            'remaining_minor' => $schema->string()->nullable()->required(),
            'planned_minor' => $schema->string()->required(),
            'available_minor' => $schema->string()->nullable()->required(),
        ];

        $history = $schema->array()->items($schema->object([
            'period' => $period,
            'limit_minor' => $amounts['limit_minor'],
            'actual_minor' => $amounts['actual_minor'],
        ])->withoutAdditionalProperties());

        return [
            'currency' => $schema->string()->enum(Currency::class)->required(),
            'today' => $schema->string()->required(),
            'period' => $period,
            'scope' => $schema->string()->enum(['category', 'budgeted_categories'])->required(),
            'summary' => $schema->object([...$amounts, 'coverage_percent' => $schema->integer()->nullable(),
                ...array_fill_keys(['outside_minor', 'outside_overdue_minor', 'overdue_minor', 'total_minor', 'uncategorized_minor', 'financed_minor', 'installments_minor', 'net_spending_minor', 'unpaid_minor', 'matched_minor', 'expected_minor'], $schema->string())])->withoutAdditionalProperties()->required(),
            'categories' => $schema->array()->items($schema->object([
                'category_id' => $schema->integer()->required(),
                'path' => $schema->string()->required(),
                'group' => $schema->string()->enum(BudgetGroup::class)->required(),
                'override' => $schema->string()->enum([...array_column(BudgetGroup::cases(), 'value'), null])->nullable()->required(),
                'archived' => $schema->boolean()->required(),
                ...$amounts,
            ])->withoutAdditionalProperties())->required(),
            'outside' => $schema->array()->items($schema->object([
                'category_id' => $schema->integer()->required(),
                'path' => $schema->string()->required(),
                'amount_minor' => $schema->string()->required(),
            ])->withoutAdditionalProperties()),
            'history' => $history,
            'outside_history' => $history,
        ];
    }
}
