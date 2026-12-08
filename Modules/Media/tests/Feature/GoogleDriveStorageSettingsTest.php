<?php

namespace Modules\Media\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Models\User;
use Modules\Media\Actions\UploadMediaAssetAction;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Jobs\SyncAllMediaToGoogleDriveJob;
use Modules\Media\Jobs\SyncMediaAssetToGoogleDriveJob;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Services\GoogleDriveStorageService;
use Modules\Media\Services\GoogleDriveSyncStore;
use Modules\Media\Settings\MediaStorageSettings;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Modules\Settings\Registries\SettingsRegistry;
use Modules\Settings\Services\ModularSettingsService;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class GoogleDriveStorageSettingsTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedMediaDisks();
        Cache::flush();

        $this->artisan('migrate', [
            '--path'     => 'Modules/Media/database/settings',
            '--realpath' => true,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    protected function makePngUpload(string $name = 'sample.png', int $r = 0, int $g = 128, int $b = 255): UploadedFile
    {
        $img = imagecreatetruecolor(12, 12);
        imagefill($img, 0, 0, imagecolorallocate($img, $r, $g, $b));
        $tmp = tempnam(sys_get_temp_dir(), 'gd_test_') . '.png';
        imagepng($img, $tmp);
        imagedestroy($img);

        return new UploadedFile($tmp, $name, 'image/png', null, true);
    }

    protected function adminWithPermissions(array $perms): User
    {
        static $seq = 0;
        $seq++;

        $user = User::create([
            'name'     => "Storage Admin {$seq}",
            'email'    => "storage-admin-{$seq}@test.local",
            'password' => Hash::make('secret'),
        ]);

        foreach ($perms as $p) {
            $perm = Permission::findOrCreate($p, 'admin');
            $user->givePermissionTo($perm);
        }

        return $user;
    }

    public function test_media_storage_settings_registered_and_masked_on_get(): void
    {
        $registry = app(SettingsRegistry::class);
        $this->assertTrue($registry->has('storage'));
        $this->assertSame(MediaStorageSettings::class, $registry->resolveOrFail('storage'));

        $admin = $this->adminWithPermissions(['settings.storage.view', 'settings.storage.manage']);

        $res = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/settings/storage')
            ->assertOk();

        $values = $res->json('data.values');
        $this->assertSame('local', $values['default_storage_driver']);
        $this->assertFalse($values['google_drive_enabled']);
        $this->assertSame('service_account', $values['google_drive_auth_mode']);

        $this->assertFalse($values['google_drive_service_account_json_configured']);
        $this->assertFalse($values['google_drive_client_secret_configured']);
        $this->assertFalse($values['google_drive_refresh_token_configured']);

        $this->assertArrayNotHasKey('google_drive_service_account_json', $values);
        $this->assertArrayNotHasKey('google_drive_client_secret', $values);
        $this->assertArrayNotHasKey('google_drive_refresh_token', $values);
    }

    public function test_put_encrypts_secrets_and_preserves_them_when_omitted_or_empty(): void
    {
        $admin = $this->adminWithPermissions(['settings.storage.view', 'settings.storage.manage']);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/settings/storage', [
                'expected_version' => 1,
                'values'           => [
                    'default_storage_driver'     => 'google_drive',
                    'google_drive_enabled'       => true,
                    'google_drive_auth_mode'     => 'oauth2',
                    'google_drive_folder_id'     => 'folder-123',
                    'google_drive_client_id'     => 'test-client-id',
                    'google_drive_client_secret' => 'super-secret-value',
                    'google_drive_refresh_token' => 'refresh-token-value',
                ],
            ])
            ->assertOk();

        $rawRow = DB::table('settings')
            ->where('group', 'storage')
            ->where('name', 'google_drive_client_secret')
            ->first();

        $this->assertNotNull($rawRow);
        $this->assertStringNotContainsString('super-secret-value', (string) $rawRow->payload);

        $getRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/settings/storage')
            ->assertOk();

        $this->assertTrue($getRes->json('data.values.google_drive_client_secret_configured'));
        $this->assertTrue($getRes->json('data.values.google_drive_refresh_token_configured'));
        $this->assertArrayNotHasKey('google_drive_client_secret', $getRes->json('data.values'));

        // Cập nhật tiếp với secret để trống -> giữ nguyên secret đã mã hóa trong DB.
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/settings/storage', [
                'expected_version' => 2,
                'values'           => [
                    'google_drive_folder_id'     => 'folder-456',
                    'google_drive_client_secret' => '',
                    'google_drive_refresh_token' => null,
                ],
            ])
            ->assertOk();

        /** @var MediaStorageSettings $settings */
        $settings = app(MediaStorageSettings::class);
        $this->assertSame('folder-456', $settings->google_drive_folder_id);
        $this->assertSame('super-secret-value', $settings->google_drive_client_secret);
        $this->assertSame('refresh-token-value', $settings->google_drive_refresh_token);
    }

    public function test_ai_readable_storage_settings_never_exposes_secrets(): void
    {
        $service = app(ModularSettingsService::class);
        $entries = $service->getAiReadableSettings('storage');

        $this->assertArrayHasKey('default_storage_driver', $entries);
        $this->assertArrayHasKey('google_drive_enabled', $entries);
        $this->assertArrayHasKey('google_drive_folder_id', $entries);
        $this->assertNotEmpty($entries['default_storage_driver']['description'] ?? '');

        $this->assertArrayNotHasKey('google_drive_service_account_json', $entries);
        $this->assertArrayNotHasKey('google_drive_client_secret', $entries);
        $this->assertArrayNotHasKey('google_drive_refresh_token', $entries);
    }

    public function test_google_drive_connection_endpoint_with_fake_http(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fake-access-token',
                'expires_in'   => 3600,
                'token_type'   => 'Bearer',
            ], 200),
            'https://www.googleapis.com/drive/v3/about*' => Http::response([
                'user' => [
                    'displayName'  => 'Marketing Drive',
                    'emailAddress' => 'drive@example.com',
                ],
                'storageQuota' => [
                    'limit' => '16106127360',
                    'usage' => '1073741824',
                ],
            ], 200),
            'https://www.googleapis.com/drive/v3/files/folder-123*' => Http::response([
                'id'       => 'folder-123',
                'name'     => 'Marketing Assets',
                'mimeType' => 'application/vnd.google-apps.folder',
            ], 200),
        ]);

        $admin = $this->adminWithPermissions(['settings.storage.manage']);

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/media/storage/google-drive/test', [
                'google_drive_auth_mode'     => 'oauth2',
                'google_drive_folder_id'     => 'folder-123',
                'google_drive_client_id'     => 'client-id-1',
                'google_drive_client_secret' => 'client-secret-1',
                'google_drive_refresh_token' => 'refresh-token-1',
            ])
            ->assertOk();

        $this->assertTrue($res->json('success'));
        $this->assertTrue($res->json('data.ok'));
        $this->assertSame('drive@example.com', $res->json('data.account.email'));
        $this->assertSame('Marketing Assets', $res->json('data.folder.name'));
        $this->assertSame('1073741824', $res->json('data.quota.usage'));
    }

    public function test_google_drive_connection_fails_when_target_id_is_not_a_folder(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fake-access-token',
            ], 200),
            'https://www.googleapis.com/drive/v3/about*' => Http::response([
                'user' => [
                    'displayName'  => 'Marketing Drive',
                    'emailAddress' => 'drive@example.com',
                ],
            ], 200),
            'https://www.googleapis.com/drive/v3/files/not-a-folder*' => Http::response([
                'id'       => 'not-a-folder',
                'name'     => 'document.pdf',
                'mimeType' => 'application/pdf',
            ], 200),
        ]);

        $admin = $this->adminWithPermissions(['settings.storage.manage']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/media/storage/google-drive/test', [
                'google_drive_auth_mode'     => 'oauth2',
                'google_drive_folder_id'     => 'not-a-folder',
                'google_drive_client_id'     => 'client-id-1',
                'google_drive_client_secret' => 'client-secret-1',
                'google_drive_refresh_token' => 'refresh-token-1',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_sync_worker_rejects_when_google_drive_is_disabled(): void
    {
        $admin = $this->adminWithPermissions(['settings.storage.manage']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/media/storage/google-drive/sync')
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_sync_worker_dispatches_job_tracks_progress_and_is_idempotent(): void
    {
        $admin = $this->adminWithPermissions(['settings.storage.view', 'settings.storage.manage']);

        /** @var UploadMediaAssetAction $uploader */
        $uploader = app(UploadMediaAssetAction::class);
        $assetRoot = $uploader->execute($this->makePngUpload('root.png', 10, 20, 30), [
            'folder'     => 'root',
            'created_by' => $admin->id,
        ]);
        $assetSub = $uploader->execute($this->makePngUpload('sub.png', 40, 50, 60), [
            'folder'     => 'visual-styles',
            'created_by' => $admin->id,
        ]);

        // Bật cấu hình Google Drive qua Settings API.
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/settings/storage', [
                'expected_version' => 1,
                'values'           => [
                    'google_drive_enabled'          => true,
                    'google_drive_auth_mode'        => 'oauth2',
                    'google_drive_folder_id'        => 'root-drive-folder',
                    'google_drive_client_id'        => 'client-1',
                    'google_drive_client_secret'    => 'secret-1',
                    'google_drive_refresh_token'    => 'refresh-1',
                    'google_drive_make_public_link' => true,
                ],
            ])
            ->assertOk();

        Queue::fake();

        $dispatchRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/media/storage/google-drive/sync', ['force' => false])
            ->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.job.status', 'queued')
            ->assertJsonPath('data.stats.total_media', 2)
            ->assertJsonPath('data.stats.synced_media', 0)
            ->assertJsonPath('data.stats.pending_media', 2);

        $jobId = (string) $dispatchRes->json('data.job.job_id');
        Queue::assertPushed(SyncAllMediaToGoogleDriveJob::class, function (SyncAllMediaToGoogleDriveJob $job) use ($jobId): bool {
            return $job->jobId === $jobId && $job->force === false;
        });

        // Gửi tiếp khi worker đang queued -> chặn trùng lặp 409 Conflict.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/media/storage/google-drive/sync')
            ->assertStatus(409);

        $uploadCounter = 0;
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fake-token-sync',
            ], 200),
            'https://www.googleapis.com/drive/v3/files?*' => function ($request) {
                if ($request->method() === 'POST') {
                    return Http::response([
                        'id'   => 'drive-subfolder-visual-styles',
                        'name' => 'visual-styles',
                    ], 200);
                }

                return Http::response(['files' => []], 200);
            },
            'https://www.googleapis.com/upload/drive/v3/files*' => function () use (&$uploadCounter) {
                $uploadCounter++;

                return Http::response([
                    'id'             => "drive-file-{$uploadCounter}",
                    'name'           => "uploaded-{$uploadCounter}.png",
                    'webViewLink'    => "https://drive.google.com/file/d/drive-file-{$uploadCounter}/view",
                    'webContentLink' => "https://drive.google.com/uc?id=drive-file-{$uploadCounter}",
                ], 200);
            },
            'https://www.googleapis.com/drive/v3/files/*/permissions*' => Http::response([
                'id'   => 'anyoneWithLink',
                'type' => 'anyone',
                'role' => 'reader',
            ], 200),
        ]);

        // Thực thi job worker như queue worker thật chạy.
        $workerJob = new SyncAllMediaToGoogleDriveJob($jobId, false, null);
        $workerJob->handle(app(GoogleDriveStorageService::class), app(GoogleDriveSyncStore::class));

        $statusRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/media/storage/google-drive/sync-status?job_id=' . $jobId)
            ->assertOk()
            ->assertJsonPath('data.job.status', 'completed')
            ->assertJsonPath('data.job.progress', 100)
            ->assertJsonPath('data.job.processed', 2)
            ->assertJsonPath('data.job.uploaded', 2)
            ->assertJsonPath('data.job.failed', 0)
            ->assertJsonPath('data.stats.total_media', 2)
            ->assertJsonPath('data.stats.synced_media', 2)
            ->assertJsonPath('data.stats.pending_media', 0);

        $assetRoot->refresh();
        $assetSub->refresh();
        $this->assertSame('drive-file-1', $assetRoot->mediaFile()?->getCustomProperty('google_drive.file_id'));
        $this->assertSame('drive-file-2', $assetSub->mediaFile()?->getCustomProperty('google_drive.file_id'));
        $this->assertSame('drive-subfolder-visual-styles', $assetSub->mediaFile()?->getCustomProperty('google_drive.folder_id'));
        $this->assertTrue((bool) $assetRoot->mediaFile()?->getCustomProperty('google_drive.local_deleted'));
        $this->assertFalse(Storage::disk('media_public')->exists($assetRoot->mediaFile()->getPathRelativeToRoot()));
        $this->assertFalse(Storage::disk('media_public')->exists($assetSub->mediaFile()->getPathRelativeToRoot()));

        // Chạy lần 2 không force -> toàn bộ đều skipped (idempotent).
        $dispatchRes2 = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/media/storage/google-drive/sync', ['force' => false])
            ->assertStatus(202);
        $jobId2 = (string) $dispatchRes2->json('data.job.job_id');
        (new SyncAllMediaToGoogleDriveJob($jobId2, false, null))->handle(
            app(GoogleDriveStorageService::class),
            app(GoogleDriveSyncStore::class),
        );

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/media/storage/google-drive/sync-status?job_id=' . $jobId2)
            ->assertOk()
            ->assertJsonPath('data.job.status', 'completed')
            ->assertJsonPath('data.job.uploaded', 0)
            ->assertJsonPath('data.job.skipped', 2);
    }

    public function test_cron_command_respects_sync_media_flag_and_uploads_when_enabled(): void
    {
        $admin = $this->adminWithPermissions(['settings.storage.manage']);

        /** @var UploadMediaAssetAction $uploader */
        $uploader = app(UploadMediaAssetAction::class);
        $asset = $uploader->execute($this->makePngUpload('cron.png', 90, 80, 70), [
            'folder'     => 'root',
            'created_by' => $admin->id,
        ]);

        // Bật Google Drive nhưng tắt google_drive_sync_media -> cron thoát êm với code 0.
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/settings/storage', [
                'expected_version' => 1,
                'values'           => [
                    'google_drive_enabled'       => true,
                    'google_drive_auth_mode'     => 'oauth2',
                    'google_drive_folder_id'     => 'root-drive-folder',
                    'google_drive_client_id'     => 'client-1',
                    'google_drive_client_secret' => 'secret-1',
                    'google_drive_refresh_token' => 'refresh-1',
                    'google_drive_sync_media'    => false,
                ],
            ])
            ->assertOk();

        $this->artisan('media:sync-google-drive')->assertExitCode(0);
        $asset->refresh();
        $this->assertNull($asset->mediaFile()?->getCustomProperty('google_drive.file_id'));

        // Bật google_drive_sync_media -> cron upload thành công.
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/settings/storage', [
                'expected_version' => 2,
                'values'           => ['google_drive_sync_media' => true],
            ])
            ->assertOk();

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'cron-token'], 200),
            'https://www.googleapis.com/drive/v3/files?*' => Http::response(['files' => []], 200),
            'https://www.googleapis.com/upload/drive/v3/files*' => Http::response([
                'id'          => 'drive-cron-file-1',
                'name'        => 'cron.png',
                'webViewLink' => 'https://drive.google.com/file/d/drive-cron-file-1/view',
            ], 200),
        ]);

        $this->artisan('media:sync-google-drive')->assertExitCode(0);
        $asset->refresh();
        $media = $asset->mediaFile();
        $this->assertSame('drive-cron-file-1', $media?->getCustomProperty('google_drive.file_id'));
        $this->assertTrue((bool) $media?->getCustomProperty('google_drive.local_deleted'));
        $this->assertFalse(Storage::disk($media->disk)->exists($media->getPathRelativeToRoot()));

        // Chạy lại cron khi file local đã xóa -> vẫn skipped sạch sẽ (exit code 0).
        $this->artisan('media:sync-google-drive')->assertExitCode(0);
    }

    public function test_offloaded_media_serves_transparently_from_google_drive_after_local_delete(): void
    {
        $admin = $this->adminWithPermissions(['settings.storage.manage', 'media.view', 'media.manage']);

        // Bật Google Drive + auto-sync trước khi upload để kiểm chứng luồng: upload -> storage -> job xóa local.
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/settings/storage', [
                'expected_version' => 1,
                'values'           => [
                    'google_drive_enabled'       => true,
                    'google_drive_auth_mode'     => 'oauth2',
                    'google_drive_folder_id'     => 'root-drive-folder',
                    'google_drive_client_id'     => 'client-1',
                    'google_drive_client_secret' => 'secret-1',
                    'google_drive_refresh_token' => 'refresh-1',
                    'google_drive_sync_media'    => true,
                ],
            ])
            ->assertOk();

        Queue::fake();

        /** @var UploadMediaAssetAction $uploader */
        $uploader = app(UploadMediaAssetAction::class);
        $publicAsset = $uploader->execute($this->makePngUpload('public-offload.png', 15, 25, 35), [
            'folder'     => 'root',
            'visibility' => MediaAsset::VISIBILITY_PUBLIC,
            'created_by' => $admin->id,
        ]);
        $privateAsset = $uploader->execute($this->makePngUpload('private-offload.png', 45, 55, 65), [
            'folder'     => 'root',
            'visibility' => MediaAsset::VISIBILITY_PRIVATE,
            'created_by' => $admin->id,
        ]);

        // Khi mới upload: file phải nằm trong storage local trước, và job sync được đẩy vào queue.
        $this->assertTrue(Storage::disk('media_public')->exists($publicAsset->mediaFile()->getPathRelativeToRoot()));
        $this->assertTrue(Storage::disk('media_private')->exists($privateAsset->mediaFile()->getPathRelativeToRoot()));
        Queue::assertPushed(SyncMediaAssetToGoogleDriveJob::class, 2);

        $fakeBytes = 'FAKE_PNG_BINARY_FROM_DRIVE';
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'offload-token'], 200),
            'https://www.googleapis.com/drive/v3/files?*' => Http::response(['files' => []], 200),
            'https://www.googleapis.com/upload/drive/v3/files*' => Http::sequence()
                ->push(['id' => 'drive-pub-1', 'name' => 'public-offload.png'], 200)
                ->push(['id' => 'drive-priv-1', 'name' => 'private-offload.png'], 200),
            'https://www.googleapis.com/drive/v3/files/drive-pub-1*' => Http::response($fakeBytes, 200, ['Content-Type' => 'image/png']),
            'https://www.googleapis.com/drive/v3/files/drive-priv-1*' => Http::response($fakeBytes, 200, ['Content-Type' => 'image/png']),
        ]);

        // Chạy job sync từng tài sản -> đẩy lên Drive xong phải xóa file trong storage local.
        (new SyncMediaAssetToGoogleDriveJob($publicAsset->id))->handle(app(GoogleDriveStorageService::class));
        (new SyncMediaAssetToGoogleDriveJob($privateAsset->id))->handle(app(GoogleDriveStorageService::class));

        $publicAsset->refresh();
        $privateAsset->refresh();
        $this->assertFalse(Storage::disk('media_public')->exists($publicAsset->mediaFile()->getPathRelativeToRoot()));
        $this->assertFalse(Storage::disk('media_private')->exists($privateAsset->mediaFile()->getPathRelativeToRoot()));

        // DTO trả URL công khai sạch /media/{id}/{file} cho public asset, và null cho private asset.
        $publicDto = MediaItemDto::fromModel($publicAsset);
        $privateDto = MediaItemDto::fromModel($privateAsset);
        $this->assertStringContainsString("/media/{$publicAsset->id}/", (string) $publicDto->url);
        $this->assertStringNotContainsString('/api/v1/', (string) $publicDto->url);
        $this->assertSame([], $publicDto->conversions);
        $this->assertNull($privateDto->url);

        // Route công khai /media/{id}/{file} và alias /api/v1/media/drive/{id}/{file} stream trực tiếp từ Google Drive, chặn 403 với private asset.
        $this->get("/media/{$publicAsset->id}/" . $publicAsset->mediaFile()->file_name)
            ->assertOk()
            ->assertSee($fakeBytes, false);

        $this->get("/media/{$privateAsset->id}/" . $privateAsset->mediaFile()->file_name)
            ->assertStatus(403);

        $this->get("/api/v1/media/drive/{$publicAsset->id}/" . $publicAsset->mediaFile()->file_name)
            ->assertOk()
            ->assertSee($fakeBytes, false);

        $this->get("/api/v1/media/drive/{$privateAsset->id}/" . $privateAsset->mediaFile()->file_name)
            ->assertStatus(403);

        // Route stream admin đọc private asset từ Google Drive khi local đã xóa.
        $this->actingAs($admin, 'sanctum')
            ->get("/api/v1/admin/media/assets/{$privateAsset->id}/stream")
            ->assertOk()
            ->assertSee($fakeBytes, false);

        // MediaUsageService::openReadStream đọc stream từ Google Drive thành công.
        $stream = app(MediaUsageServiceContract::class)->openReadStream($publicAsset->id);
        $this->assertSame($fakeBytes, stream_get_contents($stream));
        fclose($stream);

        // Đổi visibility cho asset đã offload không lỗi.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/media/assets/{$publicAsset->id}", [
                'visibility' => MediaAsset::VISIBILITY_PRIVATE,
            ])
            ->assertOk()
            ->assertJsonPath('data.visibility', MediaAsset::VISIBILITY_PRIVATE);
    }
}
