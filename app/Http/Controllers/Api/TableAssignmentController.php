<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Services\Service\TableAssignments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Managers and supervisors (TABLE_ASSIGN) give waiters their tables or sections. */
class TableAssignmentController extends Controller
{
    public function __construct(private readonly TableAssignments $svc) {}

    public function show(): JsonResponse
    {
        return response()->json($this->svc->board())->header('Cache-Control', 'no-store');
    }

    public function update(Request $r, Staff $staff): JsonResponse
    {
        $in = $r->validate(['section_ids' => ['nullable', 'array', 'max:50'], 'section_ids.*' => ['integer'], 'table_ids' => ['nullable', 'array', 'max:300'], 'table_ids.*' => ['integer']]);
        $this->svc->set($r->user(), $staff, $in['section_ids'] ?? [], $in['table_ids'] ?? []);

        return response()->json($this->svc->board());
    }
}
