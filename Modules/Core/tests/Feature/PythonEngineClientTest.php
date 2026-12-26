<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\Core\Exceptions\PythonEngineException;
use Modules\Core\Services\PythonEngineClient;
use Modules\Identity\Models\User;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử hạ tầng Python Engine dùng chung tại `Modules/Core`
 * (`PythonEngineClientContract`, `PythonEngineClient`, endpoint health chung).
 * =====================================================================
 */
class PythonEngineClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('core.python_engine.url', 'http://127.0.0.1:8001');
        config()->set('core.python_engine.token', 'core-shared-python-token');
        config()->set('core.python_engine.connect_timeout', 3);
        config()->set('core.python_engine.default_timeout', 30);
    }

    public function test_core_binds_shared_python_engine_client_and_sends_internal_token(): void
    {
        $client = app(PythonEngineClientContract::class);
        $this->assertInstanceOf(PythonEngineClient::class, $client);
        $this->assertSame('http://127.0.0.1:8001', $client->baseUrl());

        Http::fake([
            'http://127.0.0.1:8001/health' => Http::response([
                'status'           => 'ok',
                'service'          => 'malibu-python-engine',
                'version'          => '0.2.0',
                'features'         => ['imposition'],
                'storage_ready'    => true,
                'token_configured' => true,
            ], 200),
            'http://127.0.0.1:8001/api/demo/ping' => Http::response([
                'ok' => true,
            ], 200),
        ]);

        $health = $client->health();
        $this->assertTrue($health['reachable']);
        $this->assertSame('malibu-python-engine', $health['service']);
        $this->assertSame(['imposition'], $health['features']);

        $res = $client->postJson('/api/demo/ping', ['hello' => 'world']);
        $this->assertTrue($res['ok']);

        Http::assertSent(static function (HttpClientRequest $req): bool {
            return $req->url() === 'http://127.0.0.1:8001/api/demo/ping'
                && $req->hasHeader('X-Internal-Token', 'core-shared-python-token');
        });
    }

    public function test_core_client_throws_python_engine_exception_on_error_response(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/api/demo/fail' => Http::response([
                'detail' => 'Token không hợp lệ',
            ], 401),
        ]);

        $this->expectException(PythonEngineException::class);
        $this->expectExceptionMessage('Token không hợp lệ');

        app(PythonEngineClientContract::class)->postJson('/api/demo/fail', []);
    }

    public function test_core_python_engine_health_endpoint_is_accessible_to_authenticated_admin(): void
    {
        $user = User::query()->create([
            'name'      => 'Core Health Admin',
            'email'     => 'core-py-health-' . uniqid() . '@example.test',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);
        Sanctum::actingAs($user, ['*']);

        Http::fake([
            'http://127.0.0.1:8001/health' => Http::response([
                'status'           => 'ok',
                'service'          => 'malibu-python-engine',
                'version'          => '0.2.0',
                'python_version'   => '3.12.16',
                'features'         => ['imposition'],
                'storage_ready'    => true,
                'token_configured' => true,
            ], 200),
        ]);

        $response = $this->getJson('/api/v1/admin/core/python-engine/health');
        $response->assertStatus(200)
            ->assertJsonPath('data.reachable', true)
            ->assertJsonPath('data.service', 'malibu-python-engine')
            ->assertJsonPath('data.features.0', 'imposition');
    }
}
