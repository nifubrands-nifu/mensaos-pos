<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ActionRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /** State of every menu button for the signed-in employee. */
    public function actions(Request $request): JsonResponse
    {
        return response()->json(['ok' => true, 'actions' => ActionRegistry::forStaff($request->user())]);
    }
}
