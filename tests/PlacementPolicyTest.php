<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\DeployWorkerLauncher;
use app\library\Deploy\PlacementPolicy;
use app\library\Storage\ServerStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Kebijakan penempatan app (dashboard = control plane):
 *  - `isLegacyLocal()` mengenali scope `local` termasuk dokumen lama tanpa
 *    `server_id`;
 *  - target create/migrate wajib `kind=agent` (null/kosong = galat, bukan
 *    default lokal);
 *  - matriks mode worker untuk app legacy (hanya stop/start/teardown).
 */
class PlacementPolicyTest extends TestCase
{
    public function testIsLegacyLocalNormalisesMissingServerIdToLocal(): void
    {
        self::assertTrue(PlacementPolicy::isLegacyLocal([]));
        self::assertTrue(PlacementPolicy::isLegacyLocal(['server_id' => '']));
        self::assertTrue(PlacementPolicy::isLegacyLocal(['server_id' => '  ']));
        self::assertTrue(PlacementPolicy::isLegacyLocal(['server_id' => ServerStore::LOCAL_ID]));
        self::assertFalse(PlacementPolicy::isLegacyLocal(['server_id' => 'agent-1']));
    }

    public function testAssertAgentTargetRejectsMissingAndLocalServer(): void
    {
        try {
            PlacementPolicy::assertAgentTarget(null, 'membuat app baru');
            self::fail('server target null harus ditolak');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('membuat app baru', $e->getMessage());
            self::assertStringContainsString('pilih server agent', $e->getMessage());
            self::assertStringContainsString('Rames tidak lagi men-deploy app di dashboard', $e->getMessage());
        }

        try {
            PlacementPolicy::assertAgentTarget(
                ['id' => 'local', 'name' => 'local', 'kind' => 'local'],
                'membuat app baru'
            );
            self::fail('server lokal harus ditolak');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('membuat app baru', $e->getMessage());
            self::assertStringContainsString('server lokal (dashboard)', $e->getMessage());
            self::assertStringContainsString('pilih server agent', $e->getMessage());
        }

        try {
            PlacementPolicy::assertAgentTarget(['id' => 'aneh', 'name' => 'aneh'], 'create');
            self::fail('server tanpa kind agent harus ditolak (fail-closed)');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('bukan server agent', $e->getMessage());
        }
    }

    public function testAssertAgentTargetAcceptsAgentKind(): void
    {
        PlacementPolicy::assertAgentTarget(
            ['id' => 'agent-1', 'name' => 'agent-1', 'kind' => 'agent'],
            'membuat app baru'
        );

        self::assertTrue(true, 'server kind=agent lolos');
    }

    public function testWorkerModeMatrixForLegacyAppMatchesConstants(): void
    {
        $legacy = ['id' => 'a1', 'name' => 'demo', 'server_id' => ServerStore::LOCAL_ID];

        foreach (DeployWorkerLauncher::MODES as $mode) {
            $allowed = in_array($mode, PlacementPolicy::LEGACY_ALLOWED_MODES, true);
            try {
                PlacementPolicy::assertWorkerMode($legacy, $mode);
                self::assertTrue($allowed, 'mode ' . $mode . ' hanya boleh lolos bila ada di daftar izin');
            } catch (RuntimeException $e) {
                self::assertFalse($allowed, 'mode ' . $mode . ' seharusnya diizinkan');
                self::assertStringContainsString('server lokal (legacy)', $e->getMessage());
                self::assertStringContainsString('deploy dilarang', $e->getMessage());
                self::assertStringContainsString('stop, start, teardown', $e->getMessage());
                self::assertStringContainsString('Pindahkan app ke server agent', $e->getMessage());
            }
        }
    }

    /**
     * Gerbang bersama untuk aksi tulis control plane (vhost/domain/reload/SSL)
     * memakai daftar aksi yang sama — tidak ada daftar duplikat.
     */
    public function testLegacyReadOnlyBlocksDomainAndSslWrites(): void
    {
        $legacy = ['id' => 'a1', 'name' => 'demo', 'server_id' => ServerStore::LOCAL_ID];

        foreach (['nginx_write', 'nginx_remove', 'nginx_reload', 'ssl_issue', 'ssl_revoke', 'apply_env'] as $action) {
            try {
                PlacementPolicy::assertLegacyReadOnly($legacy, $action);
                self::fail('aksi ' . $action . ' harus ditolak untuk app legacy lokal');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('server lokal (legacy)', $e->getMessage());
                self::assertStringContainsString('dashboard tidak lagi men-deploy/mengelola app di host ini', $e->getMessage());
                self::assertStringContainsString('"' . $action . '"', $e->getMessage());
                self::assertStringContainsString('stop, start, teardown', $e->getMessage());
                self::assertStringContainsString('Pindahkan app ke server agent', $e->getMessage());
            }
        }

        // Aksi yang tetap diizinkan untuk app legacy (siklus hidup dasar) tidak
        // melempar, supaya pemanggil yang memakai gerbang ini tidak salah tolak.
        foreach (PlacementPolicy::LEGACY_ALLOWED_MODES as $action) {
            PlacementPolicy::assertLegacyReadOnly($legacy, $action);
        }

        self::assertTrue(true);
    }

    public function testLegacyReadOnlyIsNoOpForAgentApp(): void
    {
        $agentApp = ['id' => 'a1', 'name' => 'demo', 'server_id' => 'agent-1'];

        foreach (['nginx_write', 'ssl_issue', 'ssl_revoke', 'apply_env'] as $action) {
            PlacementPolicy::assertLegacyReadOnly($agentApp, $action);
        }

        self::assertTrue(true, 'app server agent tidak terpengaruh kebijakan read-only lokal');
    }

    public function testWorkerModeIsNoOpForAgentApp(): void
    {
        $agentApp = ['id' => 'a1', 'name' => 'demo', 'server_id' => 'agent-1'];

        foreach (DeployWorkerLauncher::MODES as $mode) {
            PlacementPolicy::assertWorkerMode($agentApp, $mode);
        }

        self::assertTrue(true, 'semua mode lolos untuk app di server agent');
    }

    public function testAllowedAndForbiddenModeConstantsCoverModesExactly(): void
    {
        $allowed = PlacementPolicy::LEGACY_ALLOWED_MODES;
        $forbidden = PlacementPolicy::LEGACY_FORBIDDEN_MODES;

        self::assertSame([], array_values(array_intersect($allowed, $forbidden)), 'daftar izin & larangan harus disjoin');
        self::assertSame([], array_values(array_diff(DeployWorkerLauncher::MODES, [...$allowed, ...$forbidden])));
        self::assertSame([], array_values(array_diff([...$allowed, ...$forbidden], DeployWorkerLauncher::MODES)));
        self::assertSame(['stop', 'start', 'teardown'], $allowed);
    }
}
