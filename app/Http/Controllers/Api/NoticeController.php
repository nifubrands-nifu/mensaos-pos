<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use App\Services\Notices\NoticeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NoticeController extends Controller
{
    public function __construct(private readonly NoticeService $svc) {}

    /** Public, read only, no names or amounts: the sign-in screen's feed. */
    public function login(): JsonResponse
    {
        return response()->json(['ok' => true] + $this->svc->forLogin())->header('Cache-Control', 'no-store');
    }

    public function index(): JsonResponse
    {
        return response()->json(['ok' => true, 'notices' => $this->svc->all(), 'license' => $this->svc->license()]);
    }

    public function store(Request $request): JsonResponse
    {
        $in = $request->validate([
            'level' => ['nullable', 'in:info,warning,critical'], 'title' => ['required', 'string', 'max:80'], 'body' => ['nullable', 'string', 'max:240'],
            'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date'], 'show_on_login' => ['nullable', 'boolean'],
        ]);

        return response()->json(['ok' => true, 'notice' => $this->svc->present($this->svc->create($request->user(), $in))], 201);
    }

    public function destroy(Request $request, Notice $notice): JsonResponse
    {
        $this->svc->remove($request->user(), $notice);

        return response()->json(['ok' => true]);
    }
}
