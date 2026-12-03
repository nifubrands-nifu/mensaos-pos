<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrderItem;
use App\Services\Kitchen\KitchenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The kitchen display's API. Guarded by KITCHEN_VIEW on the route group. */
class KitchenController extends Controller
{
    public function __construct(private readonly KitchenService $kitchen) {}

    /** Serving and dispatch steps: chefs always may; others need the dispatch right. */
    private function dispatcher(Request $request): \App\Models\Staff
    {
        $u = $request->user();
        if (! $u->hasPermission('KITCHEN_COOK') && ! $u->hasPermission('KITCHEN_DISPATCH')) {
            throw new \App\Exceptions\ApiException('You do not have dispatch rights.', 'NOT_ALLOWED', 403);
        }

        return $u;
    }

    public function board(Request $request): JsonResponse
    {
        return response()->json(['ok' => true] + $this->kitchen->board(\App\Services\Kitchen\KitchenService::placeFilter($request->query('place'))));
    }

    public function status(Request $request, int $line): JsonResponse
    {
        $in = $request->validate(['status' => ['required', 'string', 'in:queued,cooking,ready,served'], 'chef_id' => ['nullable', 'integer']]);
        $l = $this->kitchen->setStatus($request->user(), $line, $in['status'], $in['chef_id'] ?? null);

        return response()->json(['ok' => true, 'item' => ['id' => $l->id, 'status' => $l->status]]);
    }

    public function bump(Request $request, int $job): JsonResponse
    {
        $in = $request->validate(['chef_id' => ['nullable', 'integer']]);
        $this->kitchen->bump($request->user(), $job, $in['chef_id'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function bumpItems(Request $request): JsonResponse
    {
        $in = $request->validate(['item_ids' => ['required', 'array', 'min:1', 'max:60'], 'item_ids.*' => ['integer'], 'chef_id' => ['nullable', 'integer']]);

        return response()->json(['ok' => true, 'bumped' => $this->kitchen->bumpItems($request->user(), $in['item_ids'], $in['chef_id'] ?? null)]);
    }

    public function bumpOrder(Request $request, int $order): JsonResponse
    {
        $in = $request->validate(['chef_id' => ['nullable', 'integer']]);

        return response()->json(['ok' => true, 'tickets' => $this->kitchen->bumpOrder($request->user(), $order, $in['chef_id'] ?? null, KitchenService::placeFilter($request->input('place')))]);
    }

    /** Dispatch screen: ready lines are served. */
    public function serveTicket(Request $request, int $job): JsonResponse
    {
        return response()->json(['ok' => true, 'served' => $this->kitchen->serveTicket($this->dispatcher($request), $job)]);
    }

    public function serveOrder(Request $request, int $order): JsonResponse
    {
        return response()->json(['ok' => true, 'served' => $this->kitchen->serveOrder($this->dispatcher($request), $order)]);
    }

    public function serveItems(Request $request): JsonResponse
    {
        $in = $request->validate(['item_ids' => ['required', 'array', 'min:1', 'max:60'], 'item_ids.*' => ['integer']]);

        return response()->json(['ok' => true, 'served' => $this->kitchen->serveItems($this->dispatcher($request), $in['item_ids'])]);
    }

    /** Dispatch screen: a collection or delivery order's manual step (packaging…) is confirmed. */
    public function step(Request $request, \App\Models\Order $order): JsonResponse
    {
        $in = $request->validate(['step' => ['required', 'string', 'max:40']]);

        return response()->json(['ok' => true, 'state' => app(\App\Services\Kitchen\DelcoSteps::class)->advance($this->dispatcher($request), $order, $in['step'])]);
    }

    public function fireCourse(Request $request, int $order): JsonResponse
    {
        $in = $request->validate(['course_no' => ['required', 'integer', 'min:1', 'max:20']]);
        $this->kitchen->fireCourse($request->user(), $order, (int) $in['course_no']);

        return response()->json(['ok' => true]);
    }

    public function recall(Request $request, int $job): JsonResponse
    {
        $this->kitchen->recall($request->user(), $job);

        return response()->json(['ok' => true]);
    }

    public function acknowledge(Request $request, int $job): JsonResponse
    {
        $this->kitchen->acknowledgeCancel($request->user(), $job);

        return response()->json(['ok' => true]);
    }

    public function weight(Request $request, int $line): JsonResponse
    {
        $in = $request->validate(['net_kg' => ['required', 'numeric'], 'reason' => ['required', 'string', 'min:3', 'max:255'], 'authorizer_pin' => ['nullable', 'string', 'max:12']]);
        $this->kitchen->adjustWeight($request->user(), $line, (float) $in['net_kg'], $in['reason'], $in['authorizer_pin'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function recipe(Request $request, int $item): JsonResponse
    {
        return response()->json(['ok' => true, 'recipe' => $this->kitchen->recipe($item, max(0.001, (float) $request->query('qty', 1)))]);
    }
}
