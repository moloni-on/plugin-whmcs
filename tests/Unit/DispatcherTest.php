<?php

declare(strict_types=1);

namespace MoloniOn\Tests\Unit;

use MoloniOn\Admin\Container;
use MoloniOn\Admin\Dispatcher;
use MoloniOn\Api\ApiClient;
use MoloniOn\Services\DocumentService;
use MoloniOn\Support\Context;
use MoloniOn\Support\Request;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WHMCS\Database\Capsule;

/**
 * How each op may be triggered: anything that changes state needs a POST with a
 * valid token, while the read-only document links and the OAuth return are GET.
 */
final class DispatcherTest extends TestCase
{
    /** @var ApiClient&MockObject */
    private ApiClient $api;

    /** @var DocumentService&MockObject */
    private DocumentService $documents;

    protected function setUp(): void
    {
        $this->api = $this->createMock(ApiClient::class);
        $this->documents = $this->createMock(DocumentService::class);
        $this->documents->method('bulkCreateDocuments')
            ->willReturn(['created' => [10], 'skipped' => [], 'failed' => []]);

        $this->storeSession('token');
    }

    protected function tearDown(): void
    {
        Capsule::$rows = [];
        Capsule::$writes = [];
        Context::reset();
        $_REQUEST = [];
        $_SESSION = [];
    }

    /**
     * @return array<string,array{0:array<string,mixed>,1:string}>
     */
    public function mutatingOps(): array
    {
        return [
            'create' => [['op' => 'createDocument', 'order_id' => '10'], 'createDocumentFromOrder'],
            'bulk create' => [['op' => 'bulkCreate', 'order_ids' => ['10']], 'bulkCreateDocuments'],
            'discard' => [['op' => 'discard', 'order_id' => '10'], 'mod_moloni_on_orders.updateOrInsert'],
            'restore' => [['op' => 'revert', 'order_id' => '10'], 'mod_moloni_on_orders.updateOrInsert'],
            'save settings' => [['op' => 'saveSettings'], 'mod_moloni_on_config.updateOrInsert'],
            'clear logs' => [['op' => 'clearLogs'], 'mod_moloni_on_logs.delete'],
            'select company' => [['op' => 'selectCompany', 'company_id' => '9'], 'mod_moloni_on_auth.update'],
            'log out' => [['op' => 'logout'], 'mod_moloni_on_auth.update'],
        ];
    }

    /**
     * @dataProvider mutatingOps
     * @param array<string,mixed> $params
     */
    public function testMutatingOpDoesNothingByGet(array $params): void
    {
        $this->documents->expects(self::never())->method(self::anything());

        // Even a valid token in the link must not make it work.
        $this->dispatch('GET', $params + ['token' => 'valid']);

        self::assertSame([], Capsule::$writes);
        self::assertSame(5, Context::$companyId);
    }

    /**
     * @dataProvider mutatingOps
     * @param array<string,mixed> $params
     */
    public function testMutatingOpIsRejectedByPostWithoutValidToken(array $params): void
    {
        $this->documents->expects(self::never())->method(self::anything());

        try {
            $this->dispatch('POST', $params + ['token' => 'forged']);
            self::fail('The request was not halted.');
        } catch (RuntimeException $e) {
            self::assertSame('Invalid token', $e->getMessage());
        }

        self::assertSame([], Capsule::$writes);
    }

    /**
     * @dataProvider mutatingOps
     * @param array<string,mixed> $params
     */
    public function testMutatingOpRunsByPostWithValidToken(array $params, string $effect): void
    {
        $isWrite = strpos($effect, '.') !== false;

        if (!$isWrite) {
            $this->documents->expects(self::once())->method($effect);
        }

        $this->dispatch('POST', $params + ['token' => 'valid']);

        if ($isWrite) {
            self::assertContains($effect, Capsule::$writes);
        }
    }

    public function testConnectDoesNothingByGet(): void
    {
        $this->storeSession('');
        $this->api->expects(self::never())->method('register');

        $this->dispatch('GET', ['op' => 'connect']);

        self::assertSame([], Capsule::$writes);
    }

    public function testConnectIsRejectedByPostWithoutValidToken(): void
    {
        $this->storeSession('');
        $this->api->expects(self::never())->method('register');
        $this->expectExceptionMessage('Invalid token');

        $this->dispatch('POST', ['op' => 'connect', 'token' => 'forged']);
    }

    public function testConnectRunsByPostWithValidToken(): void
    {
        $this->storeSession('');
        $this->api->expects(self::once())->method('register')->willReturn('client');
        $this->api->method('authorizeUrl')->willReturn('https://example.test/authorize');

        $html = $this->dispatch('POST', ['op' => 'connect', 'token' => 'valid']);

        self::assertStringContainsString('https://example.test/authorize', $html);
    }

    public function testOpenDocumentStillWorksAsLink(): void
    {
        $this->documents->expects(self::once())->method('documentViewUrl')->with(7)
            ->willReturn('https://example.test/document/7');

        $html = $this->dispatch('GET', ['op' => 'openDocument', 'document_id' => '7']);

        self::assertStringContainsString('https://example.test/document/7', $html);
    }

    public function testDownloadPdfStillWorksAsLink(): void
    {
        // Streaming ends in exit, so stop at the service call.
        $this->documents->expects(self::once())->method('downloadPdf')->with(7)
            ->willThrowException(new RuntimeException('reached'));

        $this->dispatch('GET', ['op' => 'downloadPdf', 'document_id' => '7']);
    }

    public function testAuthorizationReturnStillWorksByGet(): void
    {
        $this->storeSession('');
        $_SESSION['moloni_on_oauth'] = ['state' => 'abc', 'verifier' => 'verifier'];
        $this->api->expects(self::once())->method('grant')
            ->willReturn(['accessToken' => 'new', 'refreshToken' => 'new']);

        $this->dispatch('GET', ['code' => 'code', 'state' => 'abc']);

        self::assertContains('mod_moloni_on_auth.update', Capsule::$writes);
    }

    private function storeSession(string $accessToken): void
    {
        Capsule::$rows['mod_moloni_on_auth'] = [(object) [
            'id' => 1,
            'client_id' => 'client',
            'client_secret' => '',
            'access_token' => $accessToken,
            'refresh_token' => 'refresh',
            'access_expire' => time() + 3600,
            'refresh_expire' => time() + 3600,
            'company_id' => 5,
        ]];
    }

    /**
     * @param array<string,mixed> $params
     */
    private function dispatch(string $method, array $params): string
    {
        $_REQUEST = $params;
        $isPost = $method === 'POST';
        $request = new Request($isPost ? [] : $params, $isPost ? $params : [], ['REQUEST_METHOD' => $method]);

        $container = new class ($this->api, $this->documents) extends Container {
            private ApiClient $api;
            private DocumentService $documents;

            public function __construct(ApiClient $api, DocumentService $documents)
            {
                parent::__construct(__DIR__ . '/../../templates', 'addonmodules.php?module=moloni_on');
                $this->api = $api;
                $this->documents = $documents;
            }

            public function apiClient(): ApiClient
            {
                return $this->api;
            }

            public function documents(): DocumentService
            {
                return $this->documents;
            }
        };

        return (new Dispatcher($container, [], $request))->dispatch();
    }
}
