<?php

namespace Modules\CoreAi\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Modules\Core\DTOs\RemoteFetchResultDto;
use Modules\Core\Services\CredentialVault;
use Modules\CoreAi\Models\AiModel;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Services\AiProviderClient;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử đồng bộ riêng cho cổng Wokey (`api.wokey.ai`)
 * qua `GET /v1/models?output_modalities=all` & ánh xạ capability tự động,
 * đồng thời đảm bảo các provider OpenAI-compatible khác không bị ảnh hưởng.
 * =====================================================================
 */
class CoreAiWokeySyncModelsTest extends TestCase
{
    use RefreshDatabase;

    private function adminHeaders(): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('coreai.view', 'admin');
        Permission::findOrCreate('coreai.manage', 'admin');

        $admin = User::create([
            'name'     => 'Admin Wokey Test',
            'email'    => 'wokey-admin-' . uniqid('', true) . '@test.local',
            'password' => Hash::make('secret123'),
        ]);
        $admin->givePermissionTo(['coreai.view', 'coreai.manage']);

        return ['Authorization' => 'Bearer ' . $admin->createToken('test')->plainTextToken];
    }

    public function test_wokey_sync_uses_output_modalities_all_and_maps_capabilities_from_metadata(): void
    {
        $provider = AiProvider::create([
            'key'               => 'wokey',
            'name'              => 'WOKEY',
            'kind'              => 'official',
            'driver'            => 'openai-compatible',
            'base_url'          => 'https://api.wokey.ai/v1',
            'api_key_encrypted' => app(CredentialVault::class)->encrypt('wk-test-key'),
            'is_active'         => true,
        ]);

        $capturedUrl = null;
        $clientMock = Mockery::mock(AiProviderClient::class)->makePartial();
        $clientMock->shouldReceive('request')
            ->once()
            ->andReturnUsing(static function ($prov, string $method, string $url) use (&$capturedUrl): RemoteFetchResultDto {
                $capturedUrl = $url;
                $body = (string) json_encode([
                    'object' => 'list',
                    'data'   => [
                        [
                            'id'           => 'nano-banana-3',
                            'name'         => 'Nano Banana 3',
                            'architecture' => [
                                'input_modalities'  => ['text', 'image'],
                                'output_modalities' => ['image'],
                            ],
                            'supported_parameters' => ['prompt', 'size', 'n'],
                        ],
                        [
                            'id'           => 'claude-sonnet-5-5',
                            'name'         => 'Claude Sonnet 5.5',
                            'architecture' => [
                                'input_modalities'  => ['text', 'image'],
                                'output_modalities' => ['text'],
                            ],
                            'supported_parameters' => ['max_tokens', 'tools'],
                        ],
                        [
                            'id'           => 'grok-imagine-video-1.5',
                            'name'         => 'Grok Imagine Video 1.5',
                            'architecture' => [
                                'input_modalities'  => ['text', 'image'],
                                'output_modalities' => ['video'],
                            ],
                            'supported_parameters' => ['prompt'],
                        ],
                    ],
                ]);

                return new RemoteFetchResultDto(
                    status: 200,
                    body: $body,
                    headers: [],
                    finalUrl: $url,
                    contentType: 'application/json',
                );
            });
        $this->app->instance(AiProviderClient::class, $clientMock);

        $headers = $this->adminHeaders();
        $this->withHeaders($headers)
            ->postJson("/api/v1/admin/core-ai/providers/{$provider->id}/sync-models")
            ->assertOk()
            ->assertJsonPath('data.synced', 3)
            ->assertJsonPath('data.created', 3);

        $this->assertSame('https://api.wokey.ai/v1/models?output_modalities=all', $capturedUrl);

        $banana = AiModel::query()->where('ai_provider_id', $provider->id)->where('remote_model_id', 'nano-banana-3')->firstOrFail();
        $this->assertSame('Nano Banana 3', $banana->label);
        $this->assertSame([AiModel::CAP_IMAGE_GENERATION], $banana->capabilities_json);

        $sonnet = AiModel::query()->where('ai_provider_id', $provider->id)->where('remote_model_id', 'claude-sonnet-5-5')->firstOrFail();
        $this->assertSame('Claude Sonnet 5.5', $sonnet->label);
        $this->assertEqualsCanonicalizing(
            [AiModel::CAP_TEXT_GENERATION, AiModel::CAP_VISION, AiModel::CAP_TOOL_CALLING],
            $sonnet->capabilities_json,
        );

        $video = AiModel::query()->where('ai_provider_id', $provider->id)->where('remote_model_id', 'grok-imagine-video-1.5')->firstOrFail();
        $this->assertSame([], $video->capabilities_json);
    }

    public function test_non_wokey_openai_compatible_provider_keeps_plain_models_endpoint(): void
    {
        $provider = AiProvider::create([
            'key'               => 'generic-gw',
            'name'              => 'Generic Gateway',
            'kind'              => 'official',
            'driver'            => 'openai-compatible',
            'base_url'          => 'https://api.example.com/v1',
            'api_key_encrypted' => app(CredentialVault::class)->encrypt('gen-key'),
            'is_active'         => true,
        ]);

        $capturedUrl = null;
        $clientMock = Mockery::mock(AiProviderClient::class)->makePartial();
        $clientMock->shouldReceive('request')
            ->once()
            ->andReturnUsing(static function ($prov, string $method, string $url) use (&$capturedUrl): RemoteFetchResultDto {
                $capturedUrl = $url;

                return new RemoteFetchResultDto(
                    status: 200,
                    body: (string) json_encode([
                        'data' => [
                            ['id' => 'custom-model-1', 'name' => 'Custom 1'],
                        ],
                    ]),
                    headers: [],
                    finalUrl: $url,
                    contentType: 'application/json',
                );
            });
        $this->app->instance(AiProviderClient::class, $clientMock);

        $this->withHeaders($this->adminHeaders())
            ->postJson("/api/v1/admin/core-ai/providers/{$provider->id}/sync-models")
            ->assertOk()
            ->assertJsonPath('data.synced', 1)
            ->assertJsonPath('data.created', 1);

        $this->assertSame('https://api.example.com/v1/models', $capturedUrl);

        $m = AiModel::query()->where('ai_provider_id', $provider->id)->where('remote_model_id', 'custom-model-1')->firstOrFail();
        $this->assertSame('custom-model-1', $m->label);
        $this->assertSame([], $m->capabilities_json);
    }
}
