<?php
declare(strict_types=1);

namespace app\controller\app;

use app\library\Relocate\MigrationBusyException;
use app\library\Relocate\MigrationLauncher;
use app\library\Storage\AppStore;
use InvalidArgumentException;
use RuntimeException;
use support\Request;

/**
 * Aksi dashboard untuk memindahkan satu app antar-server agent (relokasi fase
 * 4a). Controller hanya mediator: seluruh preflight/spawn/status ada di
 * {@see MigrationLauncher}.
 *
 * Route: `POST /apps/{id}/migrate` (ability `migrate` — owner/admin) dan
 * `GET /api/apps/{id}/migration/status` (ability `view` untuk polling UI).
 * Penolakan hak akses tetap **404** lewat `findApp()` (bukan 403).
 */
class MigrationController extends AppControllerBase
{
    public function start(Request $request, string $id)
    {
        $app = $this->findApp($id, 'migrate');

        $target = $request->post('target_server_id');
        $target = is_scalar($target) ? trim((string) $target) : '';

        $rawInclude = $request->post('include_data');
        $includeData = true;
        if ($rawInclude !== null && is_scalar($rawInclude)) {
            $includeData = !in_array(strtolower(trim((string) $rawInclude)), ['0', 'false', 'off', 'no'], true);
        }

        try {
            $record = $this->migrationLauncher()->start($app, $target, $includeData);
        } catch (InvalidArgumentException $e) {
            return $this->fail($request, $app, $id, $e->getMessage(), 422);
        } catch (MigrationBusyException $e) {
            return $this->fail($request, $app, $id, $e->getMessage(), 409, ['busy' => true]);
        } catch (RuntimeException $e) {
            return $this->fail($request, $app, $id, $e->getMessage(), 500);
        }

        if ($request->expectsJson()) {
            return json([
                'code' => 0,
                'migration_id' => (string) ($record['migration_id'] ?? ''),
                'status' => (string) ($record['status'] ?? 'queued'),
                'from' => (string) ($record['from'] ?? ''),
                'to' => (string) ($record['to'] ?? ''),
                'warnings' => array_values((array) ($record['warnings'] ?? [])),
            ]);
        }

        flash_set('success', 'Migrasi app dimulai — app sumber dihentikan sementara sampai data berpindah.');

        return redirect('/apps/' . $id);
    }

    public function status(Request $request, string $id)
    {
        $app = $this->findApp($id, 'view');
        $serverId = AppStore::serverIdOf($app);
        $serverName = '';

        try {
            $serverName = (string) ($this->serverForApp($app)['name'] ?? '');
        } catch (\Throwable $e) {
            // server hilang dari registry: status tetap bisa dipantau
        }

        return json([
            'code' => 0,
            'migration' => $this->migrationLauncher()->status((string) $app['id']),
            'app' => [
                'id' => (string) ($app['id'] ?? ''),
                'name' => (string) ($app['name'] ?? ''),
                'server_id' => $serverId,
                'server_name' => $serverName,
                'status' => (string) ($app['status'] ?? 'unknown'),
                'stage' => $app['stage'] ?? null,
                'message' => (string) ($app['message'] ?? ''),
            ],
        ]);
    }

    /**
     * @param array<string,mixed> $app
     * @param array<string,mixed> $extra
     */
    private function fail(Request $request, array $app, string $id, string $message, int $status, array $extra = []): \Webman\Http\Response
    {
        $message = $this->appErrorText($app, $message);

        if ($request->expectsJson()) {
            return json(array_merge(['code' => 1, 'error' => $message], $extra))->withStatus($status);
        }

        flash_set('error', $message);

        return redirect('/apps/' . $id);
    }

    /** Seam uji: harness controller dapat mengganti launcher (path store temp). */
    protected function migrationLauncher(): MigrationLauncher
    {
        return new MigrationLauncher();
    }
}
