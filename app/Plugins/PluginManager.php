<?php

namespace App\Plugins;

use App\Exceptions\ApiException;
use App\Models\Plugin;
use App\Plugins\Contracts\AttendanceSource;
use App\Plugins\Contracts\FiscalProvider;
use App\Plugins\Contracts\LoyaltyProvider;
use App\Plugins\Contracts\PaymentProvider;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Finds, installs, configures and runs plugins.
 *
 * A plugin is a folder under plugins/ with a plugin.json manifest and its code. "Installed" means it is
 * registered in the `plugins` table; "enabled" means the POS may use it. Code is only ever added from the
 * command line (php artisan plugin:install), never uploaded through the browser. Settings are stored encrypted
 * and secrets are never sent back to the screen. Every call into plugin code goes through guard(), so a broken
 * plugin turns into an unhealthy plugin, never into a broken POS.
 */
class PluginManager
{
    /** Plugin type => the interface its class must implement. */
    public const CONTRACTS = ['payment' => PaymentProvider::class, 'fiscal' => FiscalProvider::class, 'attendance' => AttendanceSource::class, 'loyalty' => LoyaltyProvider::class];

    public const TYPES = ['payment', 'fiscal', 'attendance', 'loyalty'];

    public const FIELD_TYPES = ['text', 'secret', 'select', 'number', 'boolean', 'url'];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $found = null;

    /** @var array<string, string> */
    private array $problems = [];

    private static bool $autoloading = false;

    private ?string $unpackRoot = null;

    public function path(): string
    {
        return rtrim((string) config('pos.plugins_path', base_path('plugins')), '/\\');
    }

    // ------------------------------------------------------------------ discovery

    /** @return array<string, array<string, mixed>> manifests of the folders on disk, keyed by id, each with a `_path` */
    public function manifests(bool $fresh = false): array
    {
        if ($this->found !== null && ! $fresh) {
            return $this->found;
        }
        $this->found = [];
        $this->problems = [];
        $files = glob($this->path().'/*/plugin.json') ?: [];
        foreach ((array) config('pos.plugins_also', []) as $extra) {   // extra read-only folders (tests add their fixtures here)
            $files = array_merge($files, glob(rtrim((string) $extra, '/\\').'/*/plugin.json') ?: []);
        }
        foreach ($files as $file) {
            try {
                $m = $this->validate(json_decode((string) file_get_contents($file), true), dirname($file));
                $m['_path'] = dirname($file);
                $this->found[$m['id']] = $m;
            } catch (\Throwable $e) {
                $this->problems[basename(dirname($file))] = $e->getMessage();
            }
        }

        return $this->found;
    }

    /** @return array<string, string> folder => why its manifest was rejected */
    public function problems(): array
    {
        $this->manifests();

        return $this->problems;
    }

    /** Makes plugin classes loadable. Called once at boot. */
    public function registerAutoloaders(): void
    {
        if (self::$autoloading) {
            return;
        }
        self::$autoloading = true;
        spl_autoload_register(function (string $class) {
            foreach ($this->manifests() as $m) {
                $ns = $m['namespace'];
                if (str_starts_with($class, $ns)) {
                    $file = $m['_path'].'/'.trim($m['autoload'], '/').'/'.str_replace('\\', '/', substr($class, strlen($ns))).'.php';
                    if (is_file($file)) {
                        require_once $file;
                    }

                    return;
                }
            }
        });
    }

    /** @param mixed $m @return array<string, mixed> */
    public function validate(mixed $m, ?string $dir): array
    {
        if (! is_array($m)) {
            throw new \InvalidArgumentException('plugin.json is not valid JSON.');
        }
        foreach (['id', 'name', 'version', 'type', 'class', 'namespace'] as $k) {
            if (empty($m[$k]) || ! is_string($m[$k])) {
                throw new \InvalidArgumentException("plugin.json needs a text value for \"$k\".");
            }
        }
        if (! preg_match('/^[a-z0-9][a-z0-9-]{1,40}$/', $m['id'])) {
            throw new \InvalidArgumentException('The plugin id may use lowercase letters, digits and dashes only.');
        }
        if ($dir !== null && basename($dir) !== $m['id']) {
            throw new \InvalidArgumentException('The plugin folder must be named after its id ('.$m['id'].').');
        }
        if (! in_array($m['type'], self::TYPES, true)) {
            throw new \InvalidArgumentException('Unknown plugin type "'.$m['type'].'" (supported: '.implode(', ', self::TYPES).').');
        }
        if (! str_ends_with($m['namespace'], '\\')) {
            throw new \InvalidArgumentException('The namespace must end with a backslash.');
        }
        $m['autoload'] = is_string($m['autoload'] ?? null) ? $m['autoload'] : 'src';
        if (str_contains($m['autoload'], '..')) {
            throw new \InvalidArgumentException('The autoload folder must stay inside the plugin.');
        }
        $m['config'] = array_values(array_filter((array) ($m['config'] ?? []), 'is_array'));
        foreach ($m['config'] as $f) {
            if (empty($f['key']) || empty($f['label']) || ! in_array($f['type'] ?? 'text', self::FIELD_TYPES, true)) {
                throw new \InvalidArgumentException('Every setting needs a key, a label and a known type.');
            }
        }
        $m['actions'] = array_values(array_filter((array) ($m['actions'] ?? []), fn ($a) => is_array($a) && ! empty($a['id']) && ! empty($a['label'])));

        return $m;
    }

    // ------------------------------------------------------------------ installation

    /** Copies a plugin folder (or unpacks a .zip) into plugins/ and registers it. Command line only. */
    public function install(string $source, bool $force = false): Plugin
    {
        $tmp = null;
        if (is_file($source) && str_ends_with(strtolower($source), '.zip')) {
            $source = $tmp = $this->unzip($source);
        }
        if (! is_dir($source)) {
            throw new ApiException('Give the path of a plugin folder or a .zip file.', 'BAD_REQUEST', 422);
        }
        try {
            $manifest = $this->validate(json_decode((string) @file_get_contents($source.'/plugin.json'), true), null);
        } catch (\InvalidArgumentException $e) {
            $this->cleanUnpack();
            throw new ApiException($e->getMessage(), 'PLUGIN_INVALID', 422);
        }
        $id = $manifest['id'];
        $dest = $this->path().'/'.$id;

        if (is_dir($dest) && realpath($dest) !== realpath($source)) {
            if (! $force) {
                throw new ApiException("Plugin $id is already installed. Use --force to replace its code (settings are kept).", 'PLUGIN_EXISTS', 409);
            }
            File::deleteDirectory($dest);
        }
        if (! is_dir($dest)) {
            File::ensureDirectoryExists($this->path());
            File::copyDirectory($source, $dest);
        }
        $this->cleanUnpack();

        $manifest = $this->validate(json_decode((string) file_get_contents($dest.'/plugin.json'), true), $dest);
        $this->found = null;

        return $this->register($manifest['id'], true);
    }

    /** Registers a plugin whose folder is already in plugins/ (also used by the plugin screen's Install button). */
    public function register(string $id, bool $audit = true): Plugin
    {
        $m = $this->manifests(true)[$id] ?? throw new ApiException("No plugin folder called $id was found.", 'NOT_FOUND', 404);
        $row = Plugin::find($id);
        if ($row) {
            $row->update(['name' => $m['name'], 'version' => $m['version'], 'type' => $m['type'], 'manifest' => $this->publicManifest($m)]);

            return $row;
        }
        $row = new Plugin(['id' => $id, 'name' => $m['name'], 'version' => $m['version'], 'type' => $m['type'], 'enabled' => false,
            'manifest' => $this->publicManifest($m), 'installed_at' => now()]);
        $row->setConfig(['webhook_token' => Str::random(40)]);
        $row->save();
        $audit && AuditLogger::log(AuditEvents::PLUGIN_INSTALLED, null, ['plugin' => $id, 'version' => $m['version']], null, null, ['entity_type' => 'plugin']);

        return $row;
    }

    /** Registers every folder on disk that is not registered yet; marks registered ones whose folder vanished. */
    public function sync(): void
    {
        $found = $this->manifests(true);
        foreach ($found as $id => $m) {
            Plugin::find($id) ?: $this->register($id, false);
        }
        foreach (Plugin::all() as $row) {
            if (! isset($found[$row->id])) {
                $row->update(['health' => 'missing', 'health_message' => 'The plugin folder is gone.', 'health_checked_at' => now()]);
            }
        }
    }

    private function cleanUnpack(): void
    {
        $this->unpackRoot && File::deleteDirectory($this->unpackRoot);
        $this->unpackRoot = null;
    }

    private function unzip(string $zip): string
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new ApiException('PHP\'s zip extension is not available. Unpack the plugin and give its folder instead.', 'ZIP_UNAVAILABLE', 422);
        }
        $za = new \ZipArchive;
        if ($za->open($zip) !== true) {
            throw new ApiException('That zip file could not be opened.', 'PLUGIN_INVALID', 422);
        }
        for ($i = 0; $i < $za->numFiles; $i++) {
            $n = (string) $za->getNameIndex($i);
            if (str_contains($n, '..') || str_starts_with($n, '/') || str_contains($n, ':')) {
                $za->close();
                throw new ApiException('The zip contains an unsafe path ('.$n.').', 'PLUGIN_INVALID', 422);
            }
        }
        $tmp = $this->unpackRoot = storage_path('app/plugin-unpack-'.Str::random(8));
        File::ensureDirectoryExists($tmp);
        $za->extractTo($tmp);
        $za->close();
        // The manifest may sit at the top or inside one folder.
        if (! is_file($tmp.'/plugin.json')) {
            $dirs = glob($tmp.'/*', GLOB_ONLYDIR) ?: [];
            if (count($dirs) === 1 && is_file($dirs[0].'/plugin.json')) {
                return $dirs[0];
            }
            $this->cleanUnpack();
            throw new ApiException('The zip has no plugin.json.', 'PLUGIN_INVALID', 422);
        }

        return $tmp;
    }

    // ------------------------------------------------------------------ settings

    /** The manifest without server paths, safe to show on the plugin screen. */
    private function publicManifest(array $m): array
    {
        return array_diff_key($m, ['_path' => 1]);
    }

    /** @return array<string, mixed> */
    public function describe(Plugin $row): array
    {
        $m = $this->manifests()[$row->id] ?? ($row->manifest ?? []);
        $cfg = $row->config();
        $fields = [];
        foreach (($m['config'] ?? []) as $f) {
            $secret = ($f['type'] ?? 'text') === 'secret';
            $fields[] = array_diff_key($f, ['default' => 1]) + [
                'value' => $secret ? null : ($cfg[$f['key']] ?? ($f['default'] ?? null)),
                'is_set' => isset($cfg[$f['key']]) && $cfg[$f['key']] !== '',
            ];
        }

        return [
            'id' => $row->id, 'name' => $row->name, 'version' => $row->version, 'type' => $row->type, 'enabled' => $row->enabled,
            'health' => $row->health, 'health_message' => $row->health_message, 'health_checked_at' => $row->health_checked_at?->toIso8601String(),
            'description' => $m['description'] ?? null, 'author' => $m['author'] ?? null,
            'capabilities' => $m['capabilities'] ?? [], 'fields' => $fields, 'actions' => $m['actions'] ?? [],
            'configured' => $this->isConfigured($row), 'webhook_url' => $this->webhookUrl($row), 'installed' => true,
            'present' => isset($this->manifests()[$row->id]),
        ];
    }

    /** @return list<array<string, mixed>> installed plugins plus folders that are present but not yet installed */
    public function listing(): array
    {
        $out = Plugin::orderBy('name')->get()->map(fn (Plugin $p) => $this->describe($p))->all();
        $installed = array_column($out, 'id');
        foreach ($this->manifests() as $id => $m) {
            if (! in_array($id, $installed, true)) {
                $out[] = ['id' => $id, 'name' => $m['name'], 'version' => $m['version'], 'type' => $m['type'], 'installed' => false,
                    'description' => $m['description'] ?? null, 'enabled' => false, 'health' => 'unknown', 'fields' => [], 'actions' => []];
            }
        }

        return $out;
    }

    public function isConfigured(Plugin $row): bool
    {
        $cfg = $row->config();
        foreach (($this->manifests()[$row->id]['config'] ?? $row->manifest['config'] ?? []) as $f) {
            if (! empty($f['required']) && (! isset($cfg[$f['key']]) || $cfg[$f['key']] === '')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Saves settings from the screen. A blank secret keeps the stored one. Returns the changed keys (never values).
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public function configure(Plugin $row, array $input): array
    {
        $m = $this->manifests()[$row->id] ?? throw new ApiException('The plugin folder is missing.', 'PLUGIN_UNAVAILABLE', 409);
        $cfg = $row->config();
        $changed = [];
        foreach ($m['config'] as $f) {
            $k = $f['key'];
            if (! array_key_exists($k, $input)) {
                continue;
            }
            $v = $input[$k];
            $type = $f['type'] ?? 'text';
            if ($type === 'secret' && ($v === null || $v === '')) {
                continue;   // keep what is stored
            }
            $v = is_string($v) ? trim($v) : $v;
            if ($v === '' || $v === null) {
                if (! empty($f['required'])) {
                    throw new ApiException($f['label'].' is required.', 'VALIDATION_FAILED', 422);
                }
                unset($cfg[$k]);
                $changed[] = $k;

                continue;
            }
            $v = match ($type) {
                'number' => is_numeric($v) ? $v + 0 : throw new ApiException($f['label'].' must be a number.', 'VALIDATION_FAILED', 422),
                'boolean' => filter_var($v, FILTER_VALIDATE_BOOLEAN),
                'url' => filter_var($v, FILTER_VALIDATE_URL) ? rtrim((string) $v, '/') : throw new ApiException($f['label'].' must be a full web address.', 'VALIDATION_FAILED', 422),
                'select' => in_array((string) $v, array_map(fn ($o) => (string) (is_array($o) ? $o['value'] : $o), $f['options'] ?? []), true) ? $v : throw new ApiException($f['label'].' is not one of the choices.', 'VALIDATION_FAILED', 422),
                default => (string) $v,
            };
            if (($cfg[$k] ?? null) !== $v) {
                $changed[] = $k;
            }
            $cfg[$k] = $v;
        }
        $row->setConfig($cfg);
        $row->save();
        AuditLogger::log(AuditEvents::PLUGIN_CONFIGURED, null, ['plugin' => $row->id, 'changed' => $changed], null, null, ['entity_type' => 'plugin']);

        return $changed;
    }

    /** A plugin whose module is not in the licence cannot be switched on, and one already on is switched off when the licence stops listing its module. */
    public function disableUnlicensed(): int
    {
        $n = 0;
        foreach (Plugin::where('enabled', true)->get() as $row) {
            $m = \App\Services\Sync\LicensedModules::ofPlugin((string) $row->id, (string) $row->type);
            if ($m && ! \App\Services\Sync\LicensedModules::has($m)) {
                $row->update(['enabled' => false]);
                AuditLogger::log(AuditEvents::PLUGIN_DISABLED, null, ['plugin' => $row->id, 'reason' => 'not licensed'], null, null, ['entity_type' => 'plugin']);
                $n++;
            }
        }

        return $n;
    }

    public function setEnabled(Plugin $row, bool $on): void
    {
        if ($on && ($m = \App\Services\Sync\LicensedModules::ofPlugin((string) $row->id, (string) $row->type)) && ! \App\Services\Sync\LicensedModules::has($m)) {
            throw new ApiException('This plugin is not part of your MensaOS licence. Ask your administrator to add the module in the Back Office.', 'NOT_LICENSED', 403);
        }
        if ($on) {
            if (! isset($this->manifests()[$row->id])) {
                throw new ApiException('The plugin folder is missing, so it cannot be enabled.', 'PLUGIN_UNAVAILABLE', 409);
            }
            if (! $this->isConfigured($row)) {
                throw new ApiException('Fill in the required settings before enabling this plugin.', 'PLUGIN_NOT_CONFIGURED', 422);
            }
        }
        $row->update(['enabled' => $on]);
        AuditLogger::log($on ? AuditEvents::PLUGIN_ENABLED : AuditEvents::PLUGIN_DISABLED, null, ['plugin' => $row->id], null, null, ['entity_type' => 'plugin']);
    }

    // ------------------------------------------------------------------ running plugin code

    public function webhookUrl(Plugin $row): string
    {
        $cfg = $row->config();
        $base = rtrim((string) ($cfg['callback_base_url'] ?? config('app.url')), '/');
        if ($row->type === 'attendance') {
            return $base.'/iclock/cdata';   // the fixed address ZKTeco readers push to; readers are recognised by serial number
        }

        return $base.'/api/webhooks/payments/'.$row->id.'/'.($cfg['webhook_token'] ?? '');
    }

    /** The provider object for an enabled payment plugin. */
    public function provider(string $id): PaymentProvider
    {
        $row = Plugin::find($id);
        if (! $row || ! $row->enabled || $row->type !== 'payment') {
            throw new ApiException('That payment method is not available.', 'PLUGIN_UNAVAILABLE', 409);
        }

        return $this->instance($row);
    }

    /** The driver of an enabled plugin of the given type (fiscal, attendance). */
    public function driver(string $id, string $type): object
    {
        $row = Plugin::find($id);
        if (! $row || ! $row->enabled || $row->type !== $type) {
            throw new ApiException('That plugin is not available.', 'PLUGIN_UNAVAILABLE', 409);
        }

        return $this->instance($row);
    }

    public function instance(Plugin $row): object
    {
        $m = $this->manifests()[$row->id] ?? null;
        if (! $m) {
            $this->health($row, 'missing', 'The plugin folder is gone.');
            throw new ApiException($row->name.' is not available: its folder is missing.', 'PLUGIN_UNAVAILABLE', 409);
        }
        $class = $m['class'];
        $contract = self::CONTRACTS[$row->type] ?? PaymentProvider::class;
        if (! class_exists($class) || ! is_subclass_of($class, $contract)) {
            $this->health($row, 'error', 'The provider class could not be loaded.');
            throw new ApiException($row->name.' is not available: its code could not be loaded.', 'PLUGIN_UNAVAILABLE', 409);
        }

        return new $class($row->config(), $row->id);
    }

    /**
     * Runs plugin code so that nothing it does can escape. On an exception the plugin is marked unhealthy and
     * $onFail decides what the caller gets instead.
     *
     * @template T
     *
     * @param  \Closure(object): T  $fn
     * @param  \Closure(string): T  $onFail  receives a message that is safe to show
     * @return T
     */
    public function guard(string $id, \Closure $fn, \Closure $onFail): mixed
    {
        try {
            $row = Plugin::find($id);

            return $fn($row && $row->type !== 'payment' ? $this->driver($id, $row->type) : $this->provider($id));
        } catch (ApiException $e) {
            return $onFail($e->getMessage());
        } catch (\Throwable $e) {
            $row = Plugin::find($id);
            $message = $this->redact($row, $e->getMessage());
            $row && $this->health($row, 'error', mb_substr(class_basename($e).': '.$message, 0, 250));
            report($e);

            return $onFail(($row?->name ?? $id).' is not responding. Try again, or use another payment method.');
        }
    }

    /** Runs the plugin's own connectivity test and records the result as its health. @return array{ok: bool, message: string} */
    public function test(Plugin $row): array
    {
        $r = $this->guardRow($row, fn ($p) => $p->test(), fn (string $m) => ['ok' => false, 'message' => $m]);
        $this->health($row, $r['ok'] ? 'ok' : 'error', mb_substr((string) $r['message'], 0, 250));

        return $r;
    }

    /** Runs a manifest action (for example Register IPN) and merges any settings it returns. @return array{ok: bool, message: string} */
    public function runAction(Plugin $row, string $action, array $input = []): array
    {
        $declared = collect($this->manifests()[$row->id]['actions'] ?? [])->pluck('id')->all();
        if (! in_array($action, $declared, true)) {
            throw new ApiException('That plugin has no such action.', 'NOT_FOUND', 404);
        }
        $r = $this->guardRow($row, fn ($p) => $p->action($action, $input + ['webhook_url' => $this->webhookUrl($row)]), fn (string $m) => ['ok' => false, 'message' => $m]);
        if (! empty($r['config']) && is_array($r['config'])) {
            $row->setConfig(array_merge($row->config(), $r['config']));
            $row->save();
        }
        unset($r['config']);

        return $r;
    }

    /** Like guard() but works on a plugin that is not enabled yet (testing before switching on). */
    public function guardRow(Plugin $row, \Closure $fn, \Closure $onFail): mixed
    {
        try {
            return $fn($this->instance($row));
        } catch (ApiException $e) {
            return $onFail($e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return $onFail($row->name.' failed: '.mb_substr($this->redact($row, $e->getMessage()), 0, 200));
        }
    }

    public function health(Plugin $row, string $state, ?string $message = null): void
    {
        $row->update(['health' => $state, 'health_message' => $message, 'health_checked_at' => now()]);
    }

    /** Removes any stored secret from text before it is shown or stored. */
    private function redact(?Plugin $row, string $text): string
    {
        if (! $row) {
            return $text;
        }
        $secrets = [];
        foreach (($this->manifests()[$row->id]['config'] ?? []) as $f) {
            if (($f['type'] ?? '') === 'secret' && ! empty($row->config()[$f['key']])) {
                $secrets[] = (string) $row->config()[$f['key']];
            }
        }
        $secrets[] = (string) ($row->config()['webhook_token'] ?? '');

        return str_replace(array_filter($secrets), '***', $text);
    }
}
