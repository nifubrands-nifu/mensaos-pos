<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Plugin;
use App\Plugins\PluginManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The Plugins screen: list, install what is already on disk, configure, test, enable. Code is never uploaded here. */
class PluginController extends Controller
{
    public function __construct(private readonly PluginManager $plugins) {}

    public function index(): JsonResponse
    {
        return response()->json(['ok' => true, 'plugins' => $this->plugins->listing(), 'problems' => $this->plugins->problems()]);
    }

    /** Registers a plugin folder that is already in plugins/. */
    public function install(string $plugin): JsonResponse
    {
        $row = $this->plugins->register($plugin);

        return $this->one($row);
    }

    public function configure(Request $request, string $plugin): JsonResponse
    {
        $in = $request->validate(['settings' => ['required', 'array']]);
        $row = Plugin::findOrFail($plugin);
        $changed = $this->plugins->configure($row, $in['settings']);

        return $this->one($row->refresh(), ['changed' => $changed]);
    }

    public function enable(Request $request, string $plugin): JsonResponse
    {
        $in = $request->validate(['enabled' => ['required', 'boolean']]);
        $row = Plugin::findOrFail($plugin);
        $this->plugins->setEnabled($row, (bool) $in['enabled']);

        return $this->one($row->refresh());
    }

    public function test(string $plugin): JsonResponse
    {
        $row = Plugin::findOrFail($plugin);
        $r = $this->plugins->test($row);

        return $this->one($row->refresh(), ['test' => $r]);
    }

    public function action(Request $request, string $plugin, string $action): JsonResponse
    {
        $row = Plugin::findOrFail($plugin);
        $r = $this->plugins->runAction($row, $action, (array) $request->input('input', []));

        return $this->one($row->refresh(), ['action' => $r]);
    }

    private function one(Plugin $row, array $extra = []): JsonResponse
    {
        return response()->json(['ok' => true, 'plugin' => $this->plugins->describe($row)] + $extra);
    }
}
