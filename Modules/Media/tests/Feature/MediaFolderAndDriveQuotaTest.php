<?php

namespace Modules\Media\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Models\User;
use Modules\Media\Actions\UploadMediaAssetAction;
use Modules\Media\Jobs\SyncMediaAssetToGoogleDriveJob;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Media\Models\MediaFolder;
use Modules\Media\Services\GoogleDriveStorageService;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature tests cho quản lý thư mục Media (`media_folders`),
 * đồng bộ Google Drive theo từng thư mục (mặc định & Folder ID riêng),
 * xóa thư mục an toàn và API đọc dung lượng Google Drive (Quota Bar).
 * =====================================================================
 */
class MediaFolderAndDriveQuotaTest extends TestCase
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

    protected function makePngUpload(string $name = 'sample.png', int $r = 10, int $g = 120, int $b = 200): UploadedFile
    {
        $img = imagecreatetruecolor(12, 12);
        imagefill($img, 0, 0, imagecolorallocate($img, $r, $g, $b));
        $tmp = tempnam(sys_get_temp_dir(), 'mf_test_') . '.png';
        imagepng($img, $tmp);
        imagedestroy($img);

        return new UploadedFile($tmp, $name, 'image/png', null, true);
    }

    protected function adminWithPermissions(array $perms): User
    {
        static $seq = 0;
        $seq++;

        $user = User::create([
            'name'     => "Media Folder Admin {$seq}",
            'email'    => "media-folder-admin-{$seq}@test.local",
            'password' => Hash::make('secret'),
        ]);

        foreach ($perms as $p) {
            $perm = Permission::findOrCreate($p, 'admin');
            $user->givePermissionTo($perm);
        }

        return $user;
    }

    protected function enableGoogleDrive(User $admin, string $rootFolderId = 'default-root-drive-id'): void
    {
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/settings/storage', [
                'expected_version' => 1,
                'values'           => [
                    'google_drive_enabled'       => true,
                    'google_drive_auth_mode'     => 'oauth2',
                    'google_drive_folder_id'     => $rootFolderId,
                    'google_drive_client_id'     => 'client-1',
                    'google_drive_client_secret' => 'secret-1',
                    'google_drive_refresh_token' => 'refresh-1',
                    'google_drive_sync_media'    => true,
                ],
            ])
            ->assertOk();
    }

    public function test_create_folder_without_custom_id_auto_creates_folder_inside_default_drive_and_shows_empty_folder(): void
    {
        $admin = $this->adminWithPermissions(['settings.storage.manage', 'media.view', 'media.manage']);
        $this->enableGoogleDrive($admin, 'default-root-drive-id');

        $createdDriveFolders = [];
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok-1'], 200),
            'https://www.googleapis.com/drive/v3/files?*' => function ($request) use (&$createdDriveFolders) {
                if ($request->method() === 'POST') {
                    $payload = $request->data();
                    $createdDriveFolders[] = $payload;

                    return Http::response([
                        'id'   => 'auto-drive-id-' . count($createdDriveFolders),
                        'name' => $payload['name'] ?? 'folder',
                    ], 200);
                }

                return Http::response(['files' => []], 200);
            },
        ]);

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/media/folders', [
                'path' => 'hop-giay',
            ])
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.folder.path', 'hop-giay')
            ->assertJsonPath('data.folder.google_drive_folder_id', 'auto-drive-id-1')
            ->assertJsonPath('data.folder.is_custom_drive_folder', false);

        // Kiểm tra request tạo folder trên Google Drive nằm đúng trong folder mặc định.
        $this->assertCount(1, $createdDriveFolders);
        $this->assertSame('hop-giay', $createdDriveFolders[0]['name']);
        $this->assertSame(['default-root-drive-id'], $createdDriveFolders[0]['parents']);

        // Thư mục trống vẫn xuất hiện trong GET /assets/folders với count = 0 và kèm metadata Google Drive.
        $foldersRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/media/assets/folders')
            ->assertOk();

        $found = collect($foldersRes->json('data'))->firstWhere('name', 'hop-giay');
        $this->assertNotNull($found);
        $this->assertSame(0, $found['count']);
        $this->assertSame('auto-drive-id-1', $found['google_drive_folder_id']);
        $this->assertFalse($found['is_custom_drive_folder']);
    }

    public function test_create_folder_with_custom_drive_url_routes_uploads_to_custom_drive_folder(): void
    {
        $admin = $this->adminWithPermissions(['settings.storage.manage', 'media.view', 'media.manage']);
        $this->enableGoogleDrive($admin, 'default-root-drive-id');

        $uploadParents = [];
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok-custom'], 200),
            'https://www.googleapis.com/drive/v3/files/1AbCdEfGhIjKlMnOpQr*' => Http::response([
                'id'       => '1AbCdEfGhIjKlMnOpQr',
                'name'     => 'Khach Hang VIP',
                'mimeType' => 'application/vnd.google-apps.folder',
            ], 200),
            'https://www.googleapis.com/drive/v3/files?*' => function ($request) {
                if ($request->method() === 'POST') {
                    return Http::response([
                        'id'   => 'drive-sub-default-id',
                        'name' => $request->data()['name'] ?? 'sub',
                    ], 200);
                }

                return Http::response(['files' => []], 200);
            },
            'https://www.googleapis.com/upload/drive/v3/files*' => function ($request) use (&$uploadParents) {
                // Parse multipart body để lấy mảng parents của metadata JSON.
                if (preg_match('/"parents":\["([^"]+)"\]/', (string) $request->body(), $m)) {
                    $uploadParents[] = $m[1];
                }

                return Http::response([
                    'id'          => 'drive-uploaded-' . count($uploadParents),
                    'name'        => 'file.png',
                    'webViewLink' => 'https://drive.google.com/file/d/drive-uploaded/view',
                ], 200);
            },
        ]);

        // Dán full link Google Drive folder -> tự trích xuất Folder ID.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/media/folders', [
                'path'                   => 'khach-vip',
                'google_drive_folder_id' => 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOpQr?usp=sharing',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.folder.google_drive_folder_id', '1AbCdEfGhIjKlMnOpQr')
            ->assertJsonPath('data.folder.google_drive_folder_name', 'Khach Hang VIP')
            ->assertJsonPath('data.folder.is_custom_drive_folder', true);

        Queue::fake();

        /** @var UploadMediaAssetAction $uploader */
        $uploader = app(UploadMediaAssetAction::class);
        $vipAsset = $uploader->execute($this->makePngUpload('vip.png', 10, 20, 30), [
            'folder'     => 'khach-vip',
            'created_by' => $admin->id,
        ]);
        $normalAsset = $uploader->execute($this->makePngUpload('normal.png', 40, 50, 60), [
            'folder'     => 'mac-dinh',
            'created_by' => $admin->id,
        ]);

        $driveService = app(GoogleDriveStorageService::class);
        $driveService->syncMediaAsset($vipAsset);
        $driveService->syncMediaAsset($normalAsset);

        $vipAsset->refresh();
        $normalAsset->refresh();

        // Tệp trong 'khach-vip' phải đi thẳng vào Folder ID riêng; tệp trong 'mac-dinh' vào nhánh mặc định.
        $this->assertSame('1AbCdEfGhIjKlMnOpQr', $vipAsset->mediaFile()?->getCustomProperty('google_drive.folder_id'));
        $this->assertSame('1AbCdEfGhIjKlMnOpQr', $vipAsset->mediaFile()?->getCustomProperty('google_drive.root_folder_id'));
        $this->assertSame('drive-sub-default-id', $normalAsset->mediaFile()?->getCustomProperty('google_drive.folder_id'));
        $this->assertSame('default-root-drive-id', $normalAsset->mediaFile()?->getCustomProperty('google_drive.root_folder_id'));
        $this->assertSame(['1AbCdEfGhIjKlMnOpQr', 'drive-sub-default-id'], $uploadParents);
    }

    public function test_changing_folder_drive_id_moves_already_offloaded_asset_directly_on_drive(): void
    {
        $admin = $this->adminWithPermissions(['settings.storage.manage', 'media.view', 'media.manage']);
        $this->enableGoogleDrive($admin, 'default-root-drive-id');

        Queue::fake();

        /** @var UploadMediaAssetAction $uploader */
        $uploader = app(UploadMediaAssetAction::class);
        $asset = $uploader->execute($this->makePngUpload('offloaded.png', 70, 80, 90), [
            'folder'     => 'omni-inbox',
            'created_by' => $admin->id,
        ]);

        $patchCalls = [];
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok-move'], 200),
            'https://www.googleapis.com/drive/v3/files/new-custom-drive-id*' => Http::response([
                'id'       => 'new-custom-drive-id',
                'name'     => 'Inbox Rieng',
                'mimeType' => 'application/vnd.google-apps.folder',
            ], 200),
            'https://www.googleapis.com/drive/v3/files/drive-file-move-1*' => function ($request) use (&$patchCalls) {
                if ($request->method() === 'PATCH') {
                    $patchCalls[] = $request->url();

                    return Http::response([
                        'id'      => 'drive-file-move-1',
                        'name'    => 'offloaded.png',
                        'parents' => ['new-custom-drive-id'],
                    ], 200);
                }

                return Http::response(['id' => 'drive-file-move-1', 'parents' => ['drive-omni-default']], 200);
            },
            'https://www.googleapis.com/drive/v3/files?*' => function ($request) {
                if ($request->method() === 'POST') {
                    return Http::response(['id' => 'drive-omni-default', 'name' => 'omni-inbox'], 200);
                }

                return Http::response(['files' => []], 200);
            },
            'https://www.googleapis.com/upload/drive/v3/files*' => Http::response([
                'id'          => 'drive-file-move-1',
                'name'        => 'offloaded.png',
                'webViewLink' => 'https://drive.google.com/file/d/drive-file-move-1/view',
            ], 200),
        ]);

        // Bước 1: Sync lần đầu lên thư mục mặc định -> xóa file local (offloaded).
        $driveService = app(GoogleDriveStorageService::class);
        $driveService->syncMediaAsset($asset);
        $asset->refresh();
        $this->assertTrue((bool) $asset->mediaFile()?->getCustomProperty('google_drive.local_deleted'));
        $this->assertFalse(Storage::disk('media_public')->exists($asset->mediaFile()->getPathRelativeToRoot()));

        // Bước 2: Gắn Google Drive Folder ID riêng cho thư mục `omni-inbox` -> enqueue SyncMediaAssetToGoogleDriveJob.
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/media/folders', [
                'path'                   => 'omni-inbox',
                'google_drive_folder_id' => 'new-custom-drive-id',
            ])
            ->assertOk()
            ->assertJsonPath('data.folder.google_drive_folder_id', 'new-custom-drive-id')
            ->assertJsonPath('data.queued_sync_count', 1);

        Queue::assertPushed(SyncMediaAssetToGoogleDriveJob::class, function (SyncMediaAssetToGoogleDriveJob $job) use ($asset): bool {
            return $job->mediaAssetId === $asset->id;
        });

        // Bước 3: Chạy job di chuyển file trên Drive dù file local đã bị xóa.
        (new SyncMediaAssetToGoogleDriveJob($asset->id))->handle($driveService);
        $asset->refresh();

        $this->assertCount(1, $patchCalls);
        $this->assertStringContainsString('addParents=new-custom-drive-id', $patchCalls[0]);
        $this->assertStringContainsString('removeParents=drive-omni-default', $patchCalls[0]);
        $this->assertSame('new-custom-drive-id', $asset->mediaFile()?->getCustomProperty('google_drive.folder_id'));
        $this->assertSame('new-custom-drive-id', $asset->mediaFile()?->getCustomProperty('google_drive.root_folder_id'));
    }

    public function test_delete_folder_move_to_parent_and_trash_assets_blocks_in_use_assets(): void
    {
        $admin = $this->adminWithPermissions(['media.view', 'media.manage']);

        /** @var UploadMediaAssetAction $uploader */
        $uploader = app(UploadMediaAssetAction::class);

        MediaFolder::create(['path' => 'du-an', 'name' => 'du-an', 'created_by' => $admin->id]);
        MediaFolder::create(['path' => 'du-an/tet', 'name' => 'tet', 'created_by' => $admin->id]);
        MediaFolder::create(['path' => 'tam-thoi', 'name' => 'tam-thoi', 'created_by' => $admin->id]);

        $assetChild = $uploader->execute($this->makePngUpload('tet.png', 200, 10, 10), [
            'folder'     => 'du-an/tet',
            'created_by' => $admin->id,
        ]);

        // Chế độ move_to_parent: xóa `du-an/tet` -> chuyển tệp về `du-an`.
        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/v1/admin/media/folders', [
                'path' => 'du-an/tet',
                'mode' => 'move_to_parent',
            ])
            ->assertOk()
            ->assertJsonPath('data.summary.moved_assets', 1)
            ->assertJsonPath('data.summary.destination_folder', 'du-an');

        $assetChild->refresh();
        $this->assertSame('du-an', $assetChild->folder);
        $this->assertDatabaseMissing('media_folders', ['path' => 'du-an/tet']);

        // Chế độ trash_assets khi tệp đang có usage -> chặn 422.
        $usedAsset = $uploader->execute($this->makePngUpload('used.png', 10, 200, 10), [
            'folder'     => 'tam-thoi',
            'created_by' => $admin->id,
        ]);
        MediaAssetUsage::create([
            'media_asset_id' => $usedAsset->id,
            'linkable_type'  => User::class,
            'linkable_id'    => $admin->id,
            'slot'           => 'avatar',
            'sort_order'     => 0,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/v1/admin/media/folders', [
                'path' => 'tam-thoi',
                'mode' => 'trash_assets',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // Gỡ usage -> xóa chế độ trash_assets thành công (soft-delete asset).
        MediaAssetUsage::query()->where('media_asset_id', $usedAsset->id)->delete();

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/v1/admin/media/folders', [
                'path' => 'tam-thoi',
                'mode' => 'trash_assets',
            ])
            ->assertOk()
            ->assertJsonPath('data.summary.trashed_assets', 1);

        $this->assertSoftDeleted('media_assets', ['id' => $usedAsset->id]);
        $this->assertDatabaseMissing('media_folders', ['path' => 'tam-thoi']);
    }

    public function test_google_drive_quota_endpoint_returns_cached_and_refreshed_storage_metrics(): void
    {
        $admin = $this->adminWithPermissions(['settings.storage.manage', 'media.view']);

        // Khi chưa bật Google Drive -> trả enabled = false.
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/media/storage/google-drive/quota')
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.connected', false);

        $this->enableGoogleDrive($admin, 'default-root-drive-id');

        $aboutCalls = 0;
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok-quota'], 200),
            'https://www.googleapis.com/drive/v3/about*' => function () use (&$aboutCalls) {
                $aboutCalls++;

                return Http::response([
                    'user' => [
                        'displayName'  => 'Malibu Drive',
                        'emailAddress' => 'storage@malibu.vn',
                    ],
                    'storageQuota' => [
                        'limit' => '10000000000',
                        'usage' => $aboutCalls === 1 ? '2500000000' : '5000000000',
                    ],
                ], 200);
            },
        ]);

        // Gọi lần 1 -> 25% đã dùng, còn lại 7.5 GB.
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/media/storage/google-drive/quota')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.usage_bytes', 2500000000)
            ->assertJsonPath('data.limit_bytes', 10000000000)
            ->assertJsonPath('data.remaining_bytes', 7500000000)
            ->assertJsonPath('data.percent_used', 25)
            ->assertJsonPath('data.account_email', 'storage@malibu.vn');

        // Gọi lần 2 (không refresh) -> lấy từ cache, không gọi lại Google API.
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/media/storage/google-drive/quota')
            ->assertOk()
            ->assertJsonPath('data.percent_used', 25);
        $this->assertSame(1, $aboutCalls);

        // Gọi lần 3 với ?refresh=1 -> làm mới dữ liệu thật (50%).
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/media/storage/google-drive/quota?refresh=1')
            ->assertOk()
            ->assertJsonPath('data.usage_bytes', 5000000000)
            ->assertJsonPath('data.remaining_bytes', 5000000000)
            ->assertJsonPath('data.percent_used', 50);
        $this->assertSame(2, $aboutCalls);
    }
}
