<?php

namespace App\Mcp;

use App\Actions\Budgets\ChangeBudgetLimit;
use App\Currency;
use App\Http\Requests\IndexBudgetsRequest;
use App\Models\User;
use App\Rules\ExactMinorAmount;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

abstract class BudgetLimitTool extends Tool
{
    protected function change(Request $request, ChangeBudgetLimit $change, bool $remove): ResponseFactory
    {
        $owner = $request->user();
        assert($owner instanceof User);

        $rules = [
            'category_id' => ['required', 'integer:strict', 'min:1'],
            'month' => ['required', 'string', IndexBudgetsRequest::MonthRule],
            'currency' => ['required', Rule::enum(Currency::class)],
        ];
        if (! $remove) {
            $rules['limit_minor'] = ['required', new ExactMinorAmount];
        }
        Validator::validate(['arguments' => $request->all()], ['arguments' => 'array:'.implode(',', array_keys($rules))]);
        $data = $request->validate($rules);
        $limitMinor = $remove ? 0 : (int) $data['limit_minor'];
        $change->handle($owner, $data['category_id'], Currency::from($data['currency']), $data['month'], $limitMinor);

        return Response::structured([...$data, 'limit_minor' => $limitMinor > 0 ? (string) $limitMinor : null]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'category_id' => $schema->integer()->min(1)->required(),
            'month' => $schema->string()->pattern('^(?!0000)[0-9]{4}-(0[1-9]|1[0-2])$')->description('First affected month, YYYY-MM.')->required(),
            'currency' => $schema->string()->enum(Currency::class)->required(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'category_id' => $schema->integer()->required(),
            'month' => $schema->string()->required(),
            'currency' => $schema->string()->enum(Currency::class)->required(),
            'limit_minor' => $schema->string()->nullable()->required(),
        ];
    }
}
