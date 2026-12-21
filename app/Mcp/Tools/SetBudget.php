<?php

namespace App\Mcp\Tools;

use App\Actions\Budgets\ChangeBudgetLimit;
use App\Mcp\BudgetLimitTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('set_budget')]
#[Description('Set or replace a monthly category limit from the supplied month until the next scheduled change. Earlier months and other currencies are preserved. Use list_categories for the category ID. New limits require an active category. Use remove_budget to stop a limit.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class SetBudget extends BudgetLimitTool
{
    public function handle(Request $request, ChangeBudgetLimit $change): ResponseFactory
    {
        return $this->change($request, $change, remove: false);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'limit_minor' => $schema->string()->pattern('^[0-9]+$')->description('Positive monthly limit in minor units, maximum '.PHP_INT_MAX.'. For example, 1200.00 PEN is "120000".')->required(),
        ];
    }
}
