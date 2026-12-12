<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use app\library\Agent\TlsPinMaterializer;
use app\library\Deploy\AgentDeployer;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\TestCase;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * `AgentSettingsOps` (control plane → agent `POST /system/agent-settings`).
 *
 * Yang dikunci:
 *  - respons sukses meneruskan nilai efektif dari agent;
 *  - **agens versi lama** (404) menghasilkan pesan actionable ("agen versi lama"
 *    + jalan keluar manual), bukan "404 Not Found" mentah — supaya admin tidak
 *    terjebak lingkaran: update butuh opt-in, opt-in butuh endpoint baru.
 */
class AgentSettingsOpsTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames_agent_settings_ops_' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmp);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->removeTree($path . '/' . $entry);
        }
        @rmdir($path);
    }

    /** @return array<string,mixed> */
    private function server(): array
    {
        return [
            'tls_cert_pem' => $this->selfSignedPem(),
            'id' => 'srv-tencent',
            'name' => 'tencent',
            'kind' => 'agent',
            'enabled' => true,
            'base_url' => 'https://10.0.0.9:8443',
            'token' => 'agt_uji_settings_123',
            'agent_version' => '0.1.0',
            'min_control_plane_version' => '0.1.0',
            'capabilities' => ['deploy'],
        ];
    }

    /** Sertifikat self-signed uji (pinning TLS tidak dilonggarkan). */
    private function selfSignedPem(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => 'agent.test'], $key);
        self::assertNotFalse($csr);
        $cert = openssl_csr_sign($csr, null, $key, 1);
        self::assertNotFalse($cert);
        openssl_x509_export($cert, $pem);
        self::assertIsString($pem);

        return $pem;
    }

    private function deployer(SettingsHandler $handler): AgentDeployer
    {
        $server = $this->server();

        return new AgentDeployer(
            $server,
            new AgentClient($server, $handler, 25, new TlsPinMaterializer($this->tmp . '/agent-tls'))
        );
    }

    public function testPushSettingsReturnsEffectiveValue(): void
    {
        $handler = new SettingsHandler();
        $handler->reply(200, '{"code":0,"settings":{"update_allow_root":true}}');

        $result = $this->deployer($handler)->pushAgentSettings(['update_allow_root' => true]);

        self::assertTrue($result['update_allow_root']);
        self::assertSame(['/system/agent-settings'], $handler->paths());
    }

    public function testOldAgentWithoutEndpointGetsActionableMessage(): void
    {
        $handler = new SettingsHandler();
        $handler->reply(404, '{"code":404,"msg":"not found"}');

        try {
            $this->deployer($handler)->pushAgentSettings(['update_allow_root' => true]);
            $this->fail('404 dari agen lama harus diterjemahkan menjadi pesan actionable');
        } catch (AgentError $e) {
            self::assertSame(AgentError::UNSUPPORTED, $e->reason);
            self::assertStringContainsString('agen versi lama', $e->getMessage());
            self::assertStringContainsString('UPDATE_ALLOW_ROOT', $e->getMessage());
            self::assertStringContainsString('install.sh', $e->getMessage());
            self::assertStringNotContainsString('agt_uji_settings_123', $e->getMessage());
            self::assertStringNotContainsString('10.0.0.9', $e->getMessage());
        }
    }
}

/**
 * Handler Guzzle tiruan: mengantrikan respons (status + body).
 */
final class SettingsHandler
{
    /** @var array<int,string> */
    public array $calls = [];

    /** @var list<GuzzleResponse> */
    private array $queue = [];

    public function reply(int $status, string $body = ''): self
    {
        $this->queue[] = new GuzzleResponse($status, ['Content-Type' => 'application/json'], $body);

        return $this;
    }

    /** @return array<int,string> */
    public function paths(): array
    {
        return $this->calls;
    }

    public function __invoke(object $request, array $options): mixed
    {
        /** @var \Psr\Http\Message\RequestInterface $request */
        $this->calls[] = $request->getUri()->getPath();

        if ($this->queue === []) {
            throw new \RuntimeException('SettingsHandler: tidak ada respons tersisa');
        }

        return Create::promiseFor(array_shift($this->queue));
    }
}
