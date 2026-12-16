<?php

declare(strict_types=1);

namespace FireflyIII\Api\V1\Controllers;

use FireflyIII\Enums\UserRoleEnum;
use FireflyIII\Financial\Batch;
use FireflyIII\Financial\Snapshot;
use FireflyIII\Models\UserGroup;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FinancialController extends Controller
{
    protected array $acceptedRoles = [UserRoleEnum::FULL];

    private function household(Request $request): UserGroup
    {
        // Validate the expectation before native membership lookup casts it to int.
        if ($request->has('user_group_id')) {
            $id = $request->input('user_group_id');
            $valid = $request->isMethod('GET')
                ? is_string($id) && (string) (int) $id === $id && (int) $id > 0
                : !$request->query->has('user_group_id') && is_int($id) && $id > 0;
            if (!$valid) {
                throw ValidationException::withMessages(['user_group_id' => 'Expected a positive group ID.']);
            }
        }
        $group = $this->validateUserGroup($request);
        if ($group->id !== (int) $request->user()->user_group_id) {
            throw new AuthorizationException();
        }
        if ('pgsql' !== DB::connection()->getDriverName()) {
            throw ValidationException::withMessages(['database' => 'PostgreSQL required.'])->status(503);
        }

        return $group;
    }

    public function store(Request $request): JsonResponse
    {
        $group = $this->household($request);
        $input = $request->validate([
            'request_id' => ['required', 'string', 'regex:/^[a-zA-Z0-9._:-]{1,100}$/D'],
            'expected_revision' => 'required|integer|min:0',
            'commands' => 'required|array|list|min:1|max:100',
            'commands.*' => 'required|array',
            'commands.*.type' => 'required|string|max:64',
        ]);
        if (!$request->isJson() || !is_int($input['expected_revision']) || array_diff(array_keys($request->all()), ['request_id', 'commands', 'expected_revision', 'user_group_id'])) {
            throw ValidationException::withMessages(['request' => 'Expected JSON batch and integer revision.']);
        }
        $input['commands'] = $request->input('commands');

        return response()->json(['user_group_id' => (int) $group->id] + Batch::commit($group, $input))->header('Cache-Control', 'no-store');
    }

    public function snapshot(Request $request): JsonResponse
    {
        $group = $this->household($request);
        $input = $request->validate([
            'as_of' => 'required|date_format:Y-m-d',
            'through' => 'required|date_format:Y-m-d|after_or_equal:as_of',
            'revision' => 'sometimes|required|integer|min:0',
        ]);

        return response()->json(['user_group_id' => (int) $group->id] + Snapshot::read($group, $this->primaryCurrency, $input))->header('Cache-Control', 'no-store');
    }
}
