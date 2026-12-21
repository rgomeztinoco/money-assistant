<?php

namespace App\Mcp\Tools;

use App\Actions\Budgets\SetCategoryBudgetGroup as ClassifyCategory;
use App\BudgetGroup;
use App\Models\Category;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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

#[Name('set_category_budget_group')]
#[Description('Assign a category to needs, wants, savings or unclassified across all months and currencies. Pass explicit null to clear an override and inherit the parent group. A root defaults to unclassified. Does not set limits or change transactions.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class SetCategoryBudgetGroup extends Tool
{
    public function handle(Request $request, ClassifyCategory $classify): ResponseFactory|Response
    {
        $owner = $request->user();
        assert($owner instanceof User);
        Validator::validate(['arguments' => $request->all()], ['arguments' => 'array:category_id,group']);
        $data = $request->validate([
            'category_id' => ['required', 'integer:strict', 'min:1'],
            'group' => ['present', Rule::requiredIf($request->get('group') !== null), 'nullable', Rule::enum(BudgetGroup::class)],
        ]);
        $category = Category::query()->whereBelongsTo($owner, 'owner')->whereKey($data['category_id'])->first();
        if ($category === null) {
            return Response::error('Category not found.');
        }

        $classify->handle($category, isset($data['group']) ? BudgetGroup::from($data['group']) : null);

        return Response::structured([
            'category_id' => $category->id,
            'override' => $category->budget_group,
            'group' => $category->budget_group ?? $category->parent()->whereBelongsTo($owner, 'owner')->value('budget_group') ?? BudgetGroup::Unclassified->value,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'category_id' => $schema->integer()->min(1)->required(),
            'group' => $schema->string()->enum([...array_column(BudgetGroup::cases(), 'value'), null])->nullable()->required(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'category_id' => $schema->integer()->required(),
            'override' => $schema->string()->enum([...array_column(BudgetGroup::cases(), 'value'), null])->nullable()->required(),
            'group' => $schema->string()->enum(BudgetGroup::class)->required(),
        ];
    }
}
