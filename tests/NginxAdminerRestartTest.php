<?php
declare(strict_types=1);

namespace Tests;

use app\controller\NginxController;
use app\library\Adminer\AdminerHelper;
use app\library\Auth\AppAccessDenied;
use PHPUnit\Framework\TestCase;
use support\Request;

class NginxAdminerRestartTest extends TestCase
{
    public function testNonAdminIsDeniedAsNotFoundWithoutCallingHelper(): void
    {
        $helper = new FakeRestartAdminerHelper();
        $controller = new FakeAdminerRestartNginxController(false, $helper);

        try {
            $controller->restartAdminer($this->post());
            self::fail('Non-admin seharusnya ditolak.');
        } catch (AppAccessDenied $e) {
            self::assertSame(404, $e->getCode());
            self::assertSame('nginx', $e->ability);
        }

        self::assertSame(0, $helper->restartCalls);
        self::assertSame([], $controller->flashes);
    }

    public function testAdminCallsHelperRestartAndRedirectsToNginxTab(): void
    {
        $helper = new FakeRestartAdminerHelper();
        $controller = new FakeAdminerRestartNginxController(true, $helper);

        $response = $controller->restartAdminer($this->post());

        self::assertSame(1, $helper->restartCalls);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/nginx?tab=nginx', $response->getHeader('Location'));
        self::assertSame('success', $controller->flashes[0]['type'] ?? null);
    }

    public function testHelperFailureIsFlashedAndRedirectsToNginxTab(): void
    {
        $helper = new FakeRestartAdminerHelper();
        $helper->failure = 'Docker Engine tidak tersedia';
        $controller = new FakeAdminerRestartNginxController(true, $helper);

        $response = $controller->restartAdminer($this->post());

        self::assertSame(1, $helper->restartCalls);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/nginx?tab=nginx', $response->getHeader('Location'));
        self::assertSame('error', $controller->flashes[0]['type'] ?? null);
        self::assertStringContainsString('Docker Engine tidak tersedia', $controller->flashes[0]['message']);
    }

    private function post(): Request
    {
        return new Request("POST /nginx/adminer/restart HTTP/1.1\r\nHost: localhost\r\n\r\n");
    }
}

class FakeRestartAdminerHelper extends AdminerHelper
{
    public int $restartCalls = 0;

    public ?string $failure = null;

    public function restart(): void
    {
        $this->restartCalls++;
        if ($this->failure !== null) {
            throw new \RuntimeException($this->failure);
        }
    }
}

class FakeAdminerRestartNginxController extends NginxController
{
    /** @var array<int,array{type:string,message:string}> */
    public array $flashes = [];

    public function __construct(
        private readonly bool $admin,
        private readonly AdminerHelper $helper,
    ) {
    }

    protected function isAdmin(): bool
    {
        return $this->admin;
    }

    protected function adminerHelper(): AdminerHelper
    {
        return $this->helper;
    }

    protected function flash(string $type, string $message): void
    {
        $this->flashes[] = ['type' => $type, 'message' => $message];
    }
}
