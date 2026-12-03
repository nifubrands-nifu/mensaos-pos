<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FloorLayout;
use App\Models\RestaurantTable;
use App\Services\Host\FloorLayoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The floor editor (needs FLOOR_LAYOUT). */
class FloorLayoutController extends Controller
{
    public function __construct(private readonly FloorLayoutService $svc) {}

    private function state(array $extra = [], int $status = 200): JsonResponse
    {
        return response()->json(['ok' => true] + $extra + $this->svc->state(), $status)->header('Cache-Control', 'no-store');
    }

    public function show(): JsonResponse
    {
        return $this->state();
    }

    public function update(Request $r): JsonResponse
    {
        $in = $r->validate(['tables' => ['required', 'array', 'min:1', 'max:300'], 'tables.*.id' => ['required', 'integer'], 'tables.*.x' => ['nullable', 'numeric'], 'tables.*.y' => ['nullable', 'numeric'],
            'tables.*.shape' => ['nullable', 'string', 'max:10'], 'tables.*.seats' => ['nullable', 'integer'], 'tables.*.label' => ['nullable', 'string', 'max:40'], 'tables.*.section_id' => ['nullable', 'integer']]);
        $n = $this->svc->update($r->user(), array_map(fn ($t) => array_filter($t, fn ($v) => $v !== null), $in['tables']));

        return $this->state(['changed' => $n]);
    }

    public function addTable(Request $r): JsonResponse
    {
        $in = $r->validate(['section_id' => ['required', 'integer'], 'label' => ['required', 'string', 'max:40'], 'seats' => ['required', 'integer', 'min:1', 'max:50'], 'shape' => ['required', 'in:square,circle'],
            'x' => ['nullable', 'numeric', 'between:0,100'], 'y' => ['nullable', 'numeric', 'between:0,100']]);
        $this->svc->addTable($r->user(), $in['section_id'], $in['label'], $in['seats'], $in['shape'], (float) ($in['x'] ?? 50), (float) ($in['y'] ?? 50));

        return $this->state([], 201);
    }

    public function deleteTable(Request $r, RestaurantTable $table): JsonResponse
    {
        $this->svc->deleteTable($r->user(), $table);

        return $this->state();
    }

    public function addSection(Request $r): JsonResponse
    {
        $this->svc->addSection($r->user(), (string) $r->validate(['name' => ['required', 'string', 'max:100']])['name']);

        return $this->state([], 201);
    }

    public function saveSetup(Request $r): JsonResponse
    {
        $this->svc->saveSetup($r->user(), (string) $r->validate(['name' => ['required', 'string', 'max:60']])['name']);

        return $this->state([], 201);
    }

    public function applySetup(Request $r, FloorLayout $layout): JsonResponse
    {
        $n = $this->svc->applySetup($r->user(), $layout);

        return $this->state(['moved' => $n]);
    }

    public function deleteSetup(Request $r, FloorLayout $layout): JsonResponse
    {
        $this->svc->deleteSetup($r->user(), $layout);

        return $this->state();
    }
}
