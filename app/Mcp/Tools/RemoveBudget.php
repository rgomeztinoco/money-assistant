<?php

namespace App\Mcp\Tools;

use App\Actions\Budgets\ChangeBudgetLimit;
use App\Mcp\BudgetLimitTool;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('remove_budget')]
#[Description('Stop the recurring category limit in this currency starting in the specified month. Earlier months and later scheduled changes are preserved. Returns a null limit even when no limit was active.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RemoveBudget extends BudgetLimitTool
{
    public function handle(Request $request, ChangeBudgetLimit $change): ResponseFactory
    {
        return $this->change($request, $change, remove: true);
    }
}
