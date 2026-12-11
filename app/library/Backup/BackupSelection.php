<?php
declare(strict_types=1);

namespace app\library\Backup;

use app\library\Storage\SchemaMigrations;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteStore;
use InvalidArgumentException;

/**
 * Flag seleksi backup berkala **per volume** (opt-in), disimpan pada store
 * logis `backup` — koleksi `volumes` di basis data SQLite
 * (`config('deploy.sqlite_file')`, dahulu `database/backup.json`), agar skema
 * store `apps` tidak berubah (PLAN_VOLUME_BACKUP.md).
 *
 * Bentuk data (per volume):
 *   {"scheduled":bool,"mode":"snapshot|sync","updated_at":"<ISO>","updated_by":"<userId>","server_id":"<id>"?}
 *
 * **Mode retensi (per volume)**: `snapshot` = versioning harian+pekanan
 * (`--keep-daily`/`--keep-weekly`), `sync` = cermin "selalu baru"
 * (`--keep-last 1`). Default **snapshot** (perilaku lama), entri/kunci `mode`
 * absen ⇒ snapshot. Mode disimpan di entri yang **sama** dengan `scheduled`
 * (merge, bukan timpa) sehingga toggle jadwal tidak menghapus mode dan
 * sebaliknya.
 *
 * **Dimensi server (multi-server F4, plan §4.2/§4.3)**: nama volume bisa sama di
 * dua server ⇒ kunci seleksi di-scope server lewat
 * {@see BackupRegistry::scopeKey()} (server lokal tanpa prefiks — data lama tetap
 * valid), dan `server_id` disimpan di dokumen entri (tanpa perubahan skema).
 *
 * Default **OFF** (opt-in): volume tanpa entri / tanpa kunci `scheduled`
 * dianggap **tidak** terjadwal, sehingga volume baru harus dinyalakan secara
 * eksplisit. Pengecualian: volume yang **sudah pernah punya snapshot restic**
 * di-backfill otomatis ke ON (lihat `backfill()`) agar backup yang sudah ada
 * tidak berhenti terjadwal tanpa disengaja.
 *
 * Tanpa cache lintas-request (worker Webman persistent): isi store dimemoize
 * **per instance** saja (instance dibuat per request/run), bukan di properti
 * global/controller. Mutasi lewat `SqliteStore::update()` (satu transaksi).
 * Instance dengan `$path` di konstruktor agar path dapat di-override saat tes
 * (pola `UserStore`).
 */
final class BackupSelection
{
    /** Mode retensi baku: versioning harian+pekanan (perilaku lama). */
    public const MODE_SNAPSHOT = 'snapshot';

    /** Mode retensi cermin: hanya satu snapshot terbaru (`--keep-last 1`). */
    public const MODE_SYNC = 'sync';

    /**
     * Mode retensi yang sah — dipakai validasi endpoint/agent dan normalisasi.
     *
     * @var array<int,string>
     */
    public const MODES = [self::MODE_SNAPSHOT, self::MODE_SYNC];

    private SqliteStore $store;

    /**
     * Memo isi store — dibaca sekali per instance lalu dipakai ulang.
     *
     * `isScheduled()` dipanggil **per baris volume** (mis. `withScheduled()`
     * atau run berkala), sehingga tanpa memo store dibaca N kali per request.
     * Instance dibuat per request/run (`new BackupSelection()`), jadi memo tidak
     * pernah bertahan lintas-request pada worker Webman persistent.
     *
     * `null` = belum dibaca; `[]` (store kosong) tetap memo valid.
     *
     * @var array<string,mixed>|null
     */
    private ?array $memo = null;

    /**
     * @param string|null $path path berkas .sqlite store `backup`;
     *                          null = {@see self::defaultPath()}
     *                          (`config('deploy.sqlite_file')`)
     */
    public function __construct(?string $path = null)
    {
        $this->store = new SqliteStore(
            'backup',
            SchemaMigrations::storeDefinitions()['backup'],
            $path ?? self::defaultPath()
        );
    }

    /**
     * Path default berkas basis data .sqlite: `config('deploy.sqlite_file')`.
     *
     * Nama dipertahankan agar pemakai lama (`VolumeBackupService`, tes) tidak
     * berubah; nilainya kini berkas DB, bukan `database/backup.json`.
     */
    public static function defaultPath(): string
    {
        return (string) config('deploy.sqlite_file', base_path() . '/database/rames.sqlite');
    }

    public function path(): string
    {
        return $this->store->path();
    }

    /**
     * Apakah volume ikut run backup berkala.
     *
     * Entri absen / kunci `scheduled` absen ⇒ **false** (default OFF/opt-in).
     *
     * @param string $serverId server pemilik volume (`''`/`local` = server ini)
     */
    public function isScheduled(string $name, string $serverId = ''): bool
    {
        $data = $this->data();
        $entry = $data['volumes'][BackupRegistry::scopeKey($serverId, $name)] ?? null;
        if (!is_array($entry) || !array_key_exists('scheduled', $entry)) {
            return false;
        }

        return (bool) $entry['scheduled'];
    }

    /**
     * Normalisasi nilai mode: nilai sah dikembalikan apa adanya, selain itu
     * {@see self::MODE_SNAPSHOT} (aman untuk data lama/entri tanpa `mode`).
     */
    public static function normalizeMode(string $mode): string
    {
        $mode = trim($mode);

        return in_array($mode, self::MODES, true) ? $mode : self::MODE_SNAPSHOT;
    }

    /**
     * Mode retensi sebuah volume.
     *
     * Entri absen / kunci `mode` absen ⇒ {@see self::MODE_SNAPSHOT} (perilaku
     * lama: versioning harian+pekanan). Nilai tak dikenal di store juga jatuh ke
     * snapshot, sehingga store yang ditulis tangan tidak pernah mematikan
     * retensi tanpa disengaja.
     *
     * @param string $serverId server pemilik volume (`''`/`local` = server ini)
     */
    public function modeOf(string $name, string $serverId = ''): string
    {
        $data = $this->data();
        $entry = $data['volumes'][BackupRegistry::scopeKey($serverId, $name)] ?? null;
        if (!is_array($entry) || !array_key_exists('mode', $entry) || !is_scalar($entry['mode'])) {
            return self::MODE_SNAPSHOT;
        }

        return self::normalizeMode((string) $entry['mode']);
    }

    /**
     * Simpan mode retensi sebuah volume (nama & mode divalidasi **sebelum**
     * menulis — fail-fast, tanpa efek samping).
     *
     * Entri eksisting **di-merge** (kunci `scheduled` dan kunci lain
     * dipertahankan) sehingga mengubah mode tidak mematikan jadwal backup.
     *
     * @param string $actorId  userId pelaku (jejak audit ringan; boleh kosong)
     * @param string $serverId server pemilik volume (`''`/`local` = server ini)
     * @throws \InvalidArgumentException mode di luar {@see self::MODES}
     */
    public function setMode(string $name, string $mode, string $actorId = '', string $serverId = ''): void
    {
        VolumeStateGuard::assertVolumeName($name);
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException(
                'Mode backup tidak dikenal: "' . $mode . '" (harus ' . implode(' atau ', self::MODES) . ').'
            );
        }

        $serverId = trim($serverId) === '' ? ServerStore::LOCAL_ID : trim($serverId);
        $key = BackupRegistry::scopeKey($serverId, $name);

        $this->store->update(function (array &$data) use ($key, $mode, $actorId, $serverId): void {
            if (!isset($data['version'])) {
                $data['version'] = 1;
            }
            if (!isset($data['volumes']) || !is_array($data['volumes'])) {
                $data['volumes'] = [];
            }
            $existing = $data['volumes'][$key] ?? null;
            $entry = is_array($existing) ? $existing : [];
            $entry['mode'] = $mode;
            $entry['updated_at'] = date('c');
            $entry['updated_by'] = $actorId;
            $entry['server_id'] = $serverId;
            $data['volumes'][$key] = $entry;
        });

        // Segarkan memo (bukan state lintas-request; instance hidup per request/run).
        $this->memo = $this->store->read();
    }

    /**
     * Isi store seleksi (koleksi `volumes`) — dibaca sekali lalu dimemoize per
     * instance.
     *
     * @return array<string,mixed>
     */
    private function data(): array
    {
        return $this->memo ??= $this->store->read();
    }

    /**
     * Set flag jadwal sebuah volume (nama divalidasi fail-fast).
     *
     * Entri eksisting **di-merge** (kunci `mode` dan kunci lain dipertahankan) —
     * mematikan/menyalakan jadwal tidak boleh menghapus mode retensi.
     *
     * @param string $actorId  userId pelaku (untuk jejak audit ringan; boleh kosong)
     * @param string $serverId server pemilik volume (`''`/`local` = server ini)
     */
    public function setScheduled(string $name, bool $scheduled, string $actorId = '', string $serverId = ''): void
    {
        VolumeStateGuard::assertVolumeName($name);
        $serverId = trim($serverId) === '' ? ServerStore::LOCAL_ID : trim($serverId);
        $key = BackupRegistry::scopeKey($serverId, $name);

        $this->store->update(function (array &$data) use ($key, $scheduled, $actorId, $serverId): void {
            if (!isset($data['version'])) {
                $data['version'] = 1;
            }
            if (!isset($data['volumes']) || !is_array($data['volumes'])) {
                $data['volumes'] = [];
            }
            $existing = $data['volumes'][$key] ?? null;
            $entry = is_array($existing) ? $existing : [];
            $entry['scheduled'] = $scheduled;
            $entry['updated_at'] = date('c');
            $entry['updated_by'] = $actorId;
            $entry['server_id'] = $serverId;
            $data['volumes'][$key] = $entry;
        });

        // Segarkan memo agar `isScheduled()`/`explicit()` pasca-mutasi membaca
        // keadaan terbaru tanpa perlu instance baru (bukan state lintas-request).
        $this->memo = $this->store->read();
    }

    /**
     * Backfill: tandai volume yang **sudah pernah punya snapshot restic** agar
     * tetap terjadwal meski default kini OFF (opt-in). Dipanggil setelah
     * enumerasi snapshot (refresh catalog / akhir run backup).
     *
     * Untuk setiap nama yang **belum punya entri eksplisit**, tulis
     * `{"scheduled":true,"updated_at":"<ISO>","updated_by":"system"}`.
     * Entri eksplisit (ON maupun OFF) **tidak** ditimpa ⇒ idempotent. Entri yang
     * ada tetapi belum punya kunci `scheduled` (mis. hanya `mode`) **di-merge**
     * sehingga mode retensinya tidak hilang. Semua nama ditulis dalam **satu**
     * `SqliteStore::update`; nama divalidasi fail-fast SEBELUM menulis apa pun.
     *
     * @param array<int,string> $volumeNames
     */
    public function backfill(array $volumeNames): void
    {
        $names = [];
        foreach ($volumeNames as $name) {
            $name = (string) $name;
            if ($name === '') {
                continue;
            }
            VolumeStateGuard::assertVolumeName($name);
            $names[$name] = true;
        }
        if ($names === []) {
            return;
        }

        $this->store->update(function (array &$data) use ($names): void {
            if (!isset($data['version'])) {
                $data['version'] = 1;
            }
            if (!isset($data['volumes']) || !is_array($data['volumes'])) {
                $data['volumes'] = [];
            }
            foreach (array_keys($names) as $name) {
                // Backfill jalur lokal: kunci = nama volume apa adanya (server ini).
                $existing = $data['volumes'][$name] ?? null;
                if (is_array($existing) && array_key_exists('scheduled', $existing)) {
                    continue; // hormati entri eksplisit (ON/OFF) — idempotent
                }
                $entry = is_array($existing) ? $existing : [];
                $entry['scheduled'] = true;
                $entry['updated_at'] = date('c');
                $entry['updated_by'] = 'system';
                if (!isset($entry['server_id']) || !is_scalar($entry['server_id'])) {
                    $entry['server_id'] = ServerStore::LOCAL_ID;
                }
                $data['volumes'][$name] = $entry;
            }
        });

        // Segarkan memo agar pembacaan pasca-backfill pada instance yang sama
        // sudah benar (bukan state lintas-request).
        $this->memo = $this->store->read();
    }

    /**
     * Entri **eksplisit** saja (yang pernah ditulis lewat UI), untuk memulihkan
     * status toggle di frontend — volume default (tanpa entri) tidak muncul.
     *
     * Kunci hasil = **nama volume** (bukan kunci ber-`server_id`), sesuai kontrak
     * JSON UI lama. `$serverId` membatasi ke satu server (`''`/`local` = server
     * ini, perilaku lama); entri server lain tidak ikut agar toggle satu server
     * tidak mengubah baris server lain.
     *
     * @return array<string,bool>
     */
    public function explicit(string $serverId = ''): array
    {
        $wanted = trim($serverId) === '' ? ServerStore::LOCAL_ID : trim($serverId);

        $data = $this->data();
        $out = [];
        foreach ((array) ($data['volumes'] ?? []) as $key => $entry) {
            if (!is_array($entry) || !array_key_exists('scheduled', $entry)) {
                continue;
            }
            $key = (string) $key;
            if (BackupRegistry::serverOfKey($key) !== $wanted) {
                continue;
            }
            $out[BackupRegistry::volumeOfKey($key)] = (bool) $entry['scheduled'];
        }

        return $out;
    }

    /**
     * Nama volume yang **terjadwal (ON)** dikelompokkan per server — dipakai
     * pemicu berkala (`cli/backup.php run` tanpa `serverId`) supaya volume milik
     * server agent juga ter-backup terjadwal, masing-masing dikirim ke **server
     * pemiliknya** (plan §4.3: satu clock di control plane, pekerjaan di server).
     *
     * Kunci hasil = id server (`local` untuk server ini); nilainya nama volume
     * unik (terurut sesuai penyimpanan). Entri tanpa kunci `scheduled` atau
     * bernilai OFF **tidak** ikut (default OFF/opt-in, sama dengan
     * {@see self::isScheduled()}).
     *
     * @return array<string,array<int,string>>
     */
    public function scheduledByServer(): array
    {
        $data = $this->data();

        /** @var array<string,array<string,true>> $grouped */
        $grouped = [];
        foreach ((array) ($data['volumes'] ?? []) as $key => $entry) {
            if (!is_array($entry) || !array_key_exists('scheduled', $entry) || (bool) $entry['scheduled'] !== true) {
                continue;
            }
            $key = (string) $key;
            $name = BackupRegistry::volumeOfKey($key);
            if ($name === '') {
                continue;
            }
            $grouped[BackupRegistry::serverOfKey($key)][$name] = true;
        }

        $out = [];
        foreach ($grouped as $serverId => $names) {
            $out[$serverId] = array_keys($names);
        }

        return $out;
    }

    /**
     * Entri seleksi **semua server** (kunci apa adanya) — dipakai `backfill()`.
     *
     * @return array<string,mixed>
     */
    public function raw(): array
    {
        return (array) ($this->data()['volumes'] ?? []);
    }

    /**
     * Pindahkan entri seleksi volume dari scope server agent ke scope **local**
     * (fitur `localize`: app agent dikonsolidasikan ke host dashboard).
     *
     * Hanya kunci `{serverId}::{volume}` untuk volume yang diberikan yang
     * disentuh — entri server/app lain tidak pernah dibaca-tulis. Kunci tujuan
     * (`{volume}`) yang **sudah ada** tidak ditimpa: entri itu dilaporkan
     * `skipped` agar jadwal/mode yang berlaku di scope local tidak hilang.
     *
     * Satu `SqliteStore::update` (atomik). Nama volume tidak sah dilewati
     * (dilaporkan), bukan menggagalkan seluruh remap.
     *
     * @param string            $serverId id server agent sumber
     * @param array<int,string> $volumes  nama volume milik app (hasil bukti daemon)
     * @return array{moved:array<int,string>,skipped:array<int,array{volume:string,reason:string}>}
     */
    public function remapToLocal(string $serverId, array $volumes): array
    {
        $serverId = trim($serverId);
        $wanted = [];
        $skipped = [];
        foreach ($volumes as $volume) {
            $name = trim((string) $volume);
            if ($name === '' || $serverId === '' || $serverId === ServerStore::LOCAL_ID) {
                continue;
            }
            try {
                VolumeStateGuard::assertVolumeName($name);
            } catch (\Throwable) {
                $skipped[] = ['volume' => $name, 'reason' => 'invalid_volume_name'];
                continue;
            }
            $wanted[$name] = true;
        }
        if ($wanted === []) {
            return ['moved' => [], 'skipped' => $skipped];
        }

        $moved = [];
        $this->store->update(function (array &$data) use ($serverId, $wanted, &$moved, &$skipped): void {
            if (!isset($data['version'])) {
                $data['version'] = 1;
            }
            if (!isset($data['volumes']) || !is_array($data['volumes'])) {
                $data['volumes'] = [];
            }

            $now = date('c');
            foreach (array_keys($wanted) as $name) {
                $sourceKey = BackupRegistry::scopeKey($serverId, $name);
                $entry = $data['volumes'][$sourceKey] ?? null;
                if (!is_array($entry)) {
                    continue;
                }
                if (array_key_exists($name, $data['volumes'])) {
                    $skipped[] = ['volume' => $name, 'reason' => 'target_exists'];
                    continue;
                }
                $entry['server_id'] = ServerStore::LOCAL_ID;
                $entry['updated_at'] = $now;
                $entry['updated_by'] = 'localize';
                $data['volumes'][$name] = $entry;
                unset($data['volumes'][$sourceKey]);
                $moved[] = $name;
            }
        });

        // Segarkan memo — pembacaan lanjutan pada instance yang sama harus
        // melihat kunci scope local (bukan state lintas-request).
        $this->memo = $this->store->read();

        return ['moved' => $moved, 'skipped' => $skipped];
    }

    /**
     * Pindahkan entri seleksi volume dari scope **local** ke scope server
     * **agent** (fitur `agentify`: app lokal dipindahkan ke server agent pada
     * host/daemon yang sama).
     *
     * Kebalikan {@see self::remapToLocal()}: kunci sumber `{volume}` (local)
     * dipindahkan ke `{serverId}::{volume}`. Kunci tujuan yang **sudah ada**
     * tidak ditimpa (`skipped`, `reason=target_exists`) agar jadwal/mode di
     * scope agent tidak hilang. Entri volume/app lain tidak pernah disentuh.
     *
     * Satu `SqliteStore::update` (atomik). Nama volume tidak sah dilewati
     * (dilaporkan), bukan menggagalkan seluruh remap.
     *
     * @param string            $serverId id server agent tujuan
     * @param array<int,string> $volumes  nama volume milik app (bukti daemon)
     * @return array{moved:array<int,string>,skipped:array<int,array{volume:string,reason:string}>}
     */
    public function remapToServer(string $serverId, array $volumes): array
    {
        $serverId = trim($serverId);
        $wanted = [];
        $skipped = [];
        foreach ($volumes as $volume) {
            $name = trim((string) $volume);
            if ($name === '' || $serverId === '' || $serverId === ServerStore::LOCAL_ID) {
                continue;
            }
            try {
                VolumeStateGuard::assertVolumeName($name);
            } catch (\Throwable) {
                $skipped[] = ['volume' => $name, 'reason' => 'invalid_volume_name'];
                continue;
            }
            $wanted[$name] = true;
        }
        if ($wanted === []) {
            return ['moved' => [], 'skipped' => $skipped];
        }

        $moved = [];
        $this->store->update(function (array &$data) use ($serverId, $wanted, &$moved, &$skipped): void {
            if (!isset($data['version'])) {
                $data['version'] = 1;
            }
            if (!isset($data['volumes']) || !is_array($data['volumes'])) {
                $data['volumes'] = [];
            }

            $now = date('c');
            foreach (array_keys($wanted) as $name) {
                $entry = $data['volumes'][$name] ?? null;
                if (!is_array($entry)) {
                    continue;
                }
                $targetKey = BackupRegistry::scopeKey($serverId, $name);
                if (array_key_exists($targetKey, $data['volumes'])) {
                    $skipped[] = ['volume' => $name, 'reason' => 'target_exists'];
                    continue;
                }
                $entry['server_id'] = $serverId;
                $entry['updated_at'] = $now;
                $entry['updated_by'] = 'agentify';
                $data['volumes'][$targetKey] = $entry;
                unset($data['volumes'][$name]);
                $moved[] = $name;
            }
        });

        // Segarkan memo — pembacaan lanjutan pada instance yang sama harus
        // melihat kunci scope agent (bukan state lintas-request).
        $this->memo = $this->store->read();

        return ['moved' => $moved, 'skipped' => $skipped];
    }
}
