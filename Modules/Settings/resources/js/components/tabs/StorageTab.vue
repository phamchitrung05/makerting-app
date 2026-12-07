<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Lưu trữ & Tài nguyên" trong Cài đặt chung.
  =====================================================================
  - Kết nối API nhóm 'storage' (Modules/Media -> bảng `settings`) qua
  `useSettingsGroup('storage')`.
  - Hỗ trợ cấu hình driver mặc định (Local / Google Drive) và 2 chế độ
  xác thực Google Drive: Service Account (JSON) hoặc OAuth 2.0.
  - Các secret (service_account_json, client_secret, refresh_token) được
  mã hóa ở backend; để trống khi lưu sẽ giữ nguyên giá trị cũ.
  - Có nút "Kiểm tra kết nối Drive" gọi POST /v1/admin/media/storage/google-drive/test.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref } from 'vue'
import GoogleDriveLogo from '@modules/Media/resources/js/components/GoogleDriveLogo.vue'
import { $api, firstErrorMessage } from '@/utils/api'
import { useSettingsGroup } from '../../composables/useSettingsGroup'

const {
  form,
  loading,
  saving,
  conflict,
  errors,
  snack,
  secretConfigured,
  load,
  save,
} = useSettingsGroup('storage')

const jsonFileInput = ref(null)
const testing = ref(false)
const testResult = ref(null)
const jsonUploadError = ref('')
const showClientSecret = ref(false)
const showRefreshToken = ref(false)

const driverItems = [
  { title: 'Lưu trữ nội bộ (Local Disk)', value: 'local' },
  { title: 'Google Drive', value: 'google_drive' },
]

const authModeItems = [
  { title: 'Service Account (JSON Key)', value: 'service_account' },
  { title: 'OAuth 2.0 (Client ID & Refresh Token)', value: 'oauth2' },
]

const isServiceAccount = computed(() => (form.value.google_drive_auth_mode || 'service_account') === 'service_account')

const serviceAccountPlaceholder = computed(() => (
  secretConfigured.value.google_drive_service_account_json
    ? 'Đã lưu JSON key (được mã hóa). Để trống để giữ nguyên, hoặc dán JSON mới để thay thế.'
    : '{"type": "service_account", "project_id": "...", "private_key": "...", "client_email": "..."}'
))

const clientSecretPlaceholder = computed(() => (
  secretConfigured.value.google_drive_client_secret
    ? 'Đã lưu (được mã hóa) — nhập giá trị mới để thay thế'
    : 'Nhập Google OAuth Client Secret'
))

const refreshTokenPlaceholder = computed(() => (
  secretConfigured.value.google_drive_refresh_token
    ? 'Đã lưu (được mã hóa) — nhập giá trị mới để thay thế'
    : 'Nhập Google OAuth Refresh Token'
))

function formatBytes(bytes) {
  const num = Number(bytes)
  if (!Number.isFinite(num) || num <= 0)
    return '0 B'

  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  const idx = Math.min(Math.floor(Math.log(num) / Math.log(1024)), units.length - 1)
  const val = num / (1024 ** idx)

  return `${val.toFixed(idx === 0 ? 0 : 2)} ${units[idx]}`
}

function triggerJsonUpload() {
  jsonUploadError.value = ''
  jsonFileInput.value?.click()
}

function onSelectJsonFile(event) {
  const file = event.target?.files?.[0]
  if (!file)
    return

  jsonUploadError.value = ''

  const reader = new FileReader()

  reader.onload = () => {
    const raw = typeof reader.result === 'string' ? reader.result.trim() : ''
    try {
      const parsed = JSON.parse(raw)
      if (!parsed || typeof parsed !== 'object' || !parsed.client_email || !parsed.private_key) {
        jsonUploadError.value = 'File JSON không có đầy đủ client_email và private_key của Google Service Account.'
        
        return
      }
      form.value.google_drive_service_account_json = raw
    }
    catch {
      jsonUploadError.value = 'File được chọn không phải JSON hợp lệ.'
    }
  }
  reader.readAsText(file)
  event.target.value = ''
}

async function testGoogleDriveConnection() {
  testing.value = true
  testResult.value = null

  try {
    const res = await $api('/v1/admin/media/storage/google-drive/test', {
      method: 'POST',
      body: {
        google_drive_auth_mode: form.value.google_drive_auth_mode || 'service_account',
        google_drive_folder_id: form.value.google_drive_folder_id || null,
        google_drive_shared_drive_id: form.value.google_drive_shared_drive_id || null,
        google_drive_service_account_json: form.value.google_drive_service_account_json || null,
        google_drive_client_id: form.value.google_drive_client_id || null,
        google_drive_client_secret: form.value.google_drive_client_secret || null,
        google_drive_refresh_token: form.value.google_drive_refresh_token || null,
      },
    })

    testResult.value = {
      ok: true,
      message: res?.message || 'Kết nối Google Drive thành công.',
      account: res?.account || null,
      quota: res?.quota || null,
      folder: res?.folder || null,
    }
  }
  catch (error) {
    testResult.value = {
      ok: false,
      message: firstErrorMessage(error) || 'Không thể kết nối Google Drive. Vui lòng kiểm tra lại thông tin xác thực.',
    }
  }
  finally {
    testing.value = false
  }
}

const saveSettings = async () => {
  return await save()
}

const resetDefaults = () => {
  form.value = {
    ...form.value,
    default_storage_driver: 'local',
    google_drive_enabled: false,
    google_drive_auth_mode: 'service_account',
    google_drive_folder_id: null,
    google_drive_shared_drive_id: null,
    google_drive_service_account_json: '',
    google_drive_client_id: null,
    google_drive_client_secret: '',
    google_drive_refresh_token: '',
    google_drive_sync_media: false,
    google_drive_sync_backups: false,
    google_drive_make_public_link: false,
  }
  testResult.value = null
}

onMounted(() => {
  load()
})

defineExpose({ saveSettings, resetDefaults })
</script>

<template>
  <div class="d-flex flex-column gap-6">
    <VAlert
      v-if="conflict"
      type="warning"
      variant="tonal"
      closable
    >
      Cấu hình Lưu trữ vừa được cập nhật từ phiên khác. Bấm tải lại để đồng bộ trước khi lưu.
      <template #append>
        <VBtn
          size="small"
          variant="tonal"
          @click="load"
        >
          Tải lại
        </VBtn>
      </template>
    </VAlert>

    <VCard
      title="Lưu trữ & Tài nguyên"
      subtitle="Chọn nơi lưu trữ tệp mặc định và thiết lập tích hợp kho lưu trữ đám mây."
      :loading="loading"
    >
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              v-model="form.default_storage_driver"
              :items="driverItems"
              label="Driver lưu trữ mặc định"
              :error-messages="errors.default_storage_driver"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
            class="d-flex align-center"
          >
            <VAlert
              v-if="form.default_storage_driver === 'google_drive' && !form.google_drive_enabled"
              type="warning"
              variant="tonal"
              density="compact"
              class="w-100 mb-0"
            >
              Bạn đang chọn Google Drive làm mặc định nhưng chưa bật tích hợp Google Drive bên dưới.
            </VAlert>
            <div
              v-else
              class="text-body-2 text-medium-emphasis"
            >
              Tài nguyên mới tải lên sẽ ưu tiên sử dụng driver mặc định đã chọn.
            </div>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <VCard :loading="loading">
      <VCardItem>
        <template #prepend>
          <VAvatar
            color="#1A73E8"
            variant="tonal"
            rounded
          >
            <GoogleDriveLogo :size="22" />
          </VAvatar>
        </template>

        <VCardTitle class="d-flex align-center flex-wrap gap-2">
          <span>Google Drive</span>
          <VChip
            size="x-small"
            :color="form.google_drive_enabled ? 'success' : 'secondary'"
            variant="tonal"
          >
            {{ form.google_drive_enabled ? 'Đang bật' : 'Đang tắt' }}
          </VChip>
        </VCardTitle>
        <VCardSubtitle>
          Lưu trữ tài nguyên media, bản sao lưu và tệp tải lên trên Google Drive.
        </VCardSubtitle>

        <template #append>
          <VSwitch
            v-model="form.google_drive_enabled"
            color="primary"
            inset
            hide-details
            label="Kích hoạt"
          />
        </template>
      </VCardItem>

      <VDivider />

      <VCardText class="d-flex flex-column gap-6">
        <VRow>
          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              v-model="form.google_drive_auth_mode"
              :items="authModeItems"
              label="Phương thức xác thực"
              :error-messages="errors.google_drive_auth_mode"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="form.google_drive_folder_id"
              label="Google Drive Folder ID"
              placeholder="Ví dụ: 1AbCdeFgHiJkLmNoPqRsTuVwXyZ"
              hint="Bỏ trống nếu muốn lưu tại thư mục gốc (My Drive)"
              persistent-hint
              :error-messages="errors.google_drive_folder_id"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="form.google_drive_shared_drive_id"
              label="Shared Drive ID (tùy chọn)"
              placeholder="Chỉ điền nếu dùng Google Workspace Shared Drive"
              :error-messages="errors.google_drive_shared_drive_id"
            />
          </VCol>
        </VRow>

        <VDivider />

        <div v-if="isServiceAccount">
          <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
            <div class="d-flex align-center gap-2">
              <span class="text-subtitle-2 font-weight-medium">Service Account JSON Key</span>
              <VChip
                size="x-small"
                :color="secretConfigured.google_drive_service_account_json ? 'success' : 'warning'"
                variant="tonal"
              >
                {{ secretConfigured.google_drive_service_account_json ? 'Đã cấu hình (mã hóa)' : 'Chưa cấu hình' }}
              </VChip>
            </div>

            <div>
              <input
                ref="jsonFileInput"
                type="file"
                accept=".json,application/json"
                class="d-none"
                @change="onSelectJsonFile"
              >
              <VBtn
                size="small"
                variant="tonal"
                color="secondary"
                prepend-icon="tabler-file-upload"
                @click="triggerJsonUpload"
              >
                Chọn file .json
              </VBtn>
            </div>
          </div>

          <VAlert
            v-if="jsonUploadError"
            type="error"
            variant="tonal"
            density="compact"
            closable
            class="mb-3"
            @click:close="jsonUploadError = ''"
          >
            {{ jsonUploadError }}
          </VAlert>

          <AppTextarea
            v-model="form.google_drive_service_account_json"
            label="Nội dung JSON Service Account"
            rows="5"
            :placeholder="serviceAccountPlaceholder"
            :error-messages="errors.google_drive_service_account_json"
          />
          <div class="text-caption text-medium-emphasis mt-1">
            Hãy chia sẻ thư mục đích trên Google Drive cho email <code>client_email</code> của Service Account với quyền Editor.
          </div>
        </div>

        <VRow v-else>
          <VCol
            cols="12"
            md="12"
          >
            <AppTextField
              v-model="form.google_drive_client_id"
              label="OAuth Client ID"
              placeholder="1234567890-abc.apps.googleusercontent.com"
              :error-messages="errors.google_drive_client_id"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption text-medium-emphasis">OAuth Client Secret</span>
              <VChip
                size="x-small"
                :color="secretConfigured.google_drive_client_secret ? 'success' : 'warning'"
                variant="tonal"
              >
                {{ secretConfigured.google_drive_client_secret ? 'Đã lưu' : 'Chưa lưu' }}
              </VChip>
            </div>
            <AppTextField
              v-model="form.google_drive_client_secret"
              :type="showClientSecret ? 'text' : 'password'"
              :placeholder="clientSecretPlaceholder"
              :append-inner-icon="showClientSecret ? 'tabler-eye-off' : 'tabler-eye'"
              :error-messages="errors.google_drive_client_secret"
              @click:append-inner="showClientSecret = !showClientSecret"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption text-medium-emphasis">OAuth Refresh Token</span>
              <VChip
                size="x-small"
                :color="secretConfigured.google_drive_refresh_token ? 'success' : 'warning'"
                variant="tonal"
              >
                {{ secretConfigured.google_drive_refresh_token ? 'Đã lưu' : 'Chưa lưu' }}
              </VChip>
            </div>
            <AppTextField
              v-model="form.google_drive_refresh_token"
              :type="showRefreshToken ? 'text' : 'password'"
              :placeholder="refreshTokenPlaceholder"
              :append-inner-icon="showRefreshToken ? 'tabler-eye-off' : 'tabler-eye'"
              :error-messages="errors.google_drive_refresh_token"
              @click:append-inner="showRefreshToken = !showRefreshToken"
            />
          </VCol>
        </VRow>

        <VDivider />

        <div>
          <div class="text-subtitle-2 font-weight-medium mb-3">
            Tùy chọn đồng bộ & chia sẻ
          </div>
          <VRow>
            <VCol
              cols="12"
              md="4"
            >
              <VSwitch
                v-model="form.google_drive_sync_media"
                color="primary"
                label="Đồng bộ Thư viện Media"
                hint="Tự động đẩy tệp media tải lên sang Google Drive"
                persistent-hint
              />
            </VCol>
            <VCol
              cols="12"
              md="4"
            >
              <VSwitch
                v-model="form.google_drive_sync_backups"
                color="primary"
                label="Đồng bộ bản sao lưu"
                hint="Đẩy các bản backup định kỳ lên Google Drive"
                persistent-hint
              />
            </VCol>
            <VCol
              cols="12"
              md="4"
            >
              <VSwitch
                v-model="form.google_drive_make_public_link"
                color="primary"
                label="Tạo liên kết công khai"
                hint="Cấp quyền xem công khai cho tệp chia sẻ từ Drive"
                persistent-hint
              />
            </VCol>
          </VRow>
        </div>

        <VAlert
          v-if="testResult"
          :type="testResult.ok ? 'success' : 'error'"
          variant="tonal"
          closable
          @click:close="testResult = null"
        >
          <div class="font-weight-medium">
            {{ testResult.message }}
          </div>
          <div
            v-if="testResult.ok"
            class="text-body-2 mt-1 d-flex flex-column gap-1"
          >
            <div v-if="testResult.account">
              Tài khoản: <b>{{ testResult.account.name || 'Google Drive' }}</b>
              <span v-if="testResult.account.email"> ({{ testResult.account.email }})</span>
            </div>
            <div v-if="testResult.folder">
              Thư mục đích: <b>{{ testResult.folder.name }}</b> (<code>{{ testResult.folder.id }}</code>)
            </div>
            <div v-if="testResult.quota">
              Dung lượng đã dùng: <b>{{ formatBytes(testResult.quota.usage) }}</b>
              <span v-if="Number(testResult.quota.limit) > 0">
                / {{ formatBytes(testResult.quota.limit) }}
              </span>
            </div>
          </div>
        </VAlert>
      </VCardText>

      <VDivider />

      <VCardActions class="justify-end flex-wrap gap-3 pa-4">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-plug-connected"
          :loading="testing"
          :disabled="loading || saving"
          @click="testGoogleDriveConnection"
        >
          Kiểm tra kết nối Drive
        </VBtn>
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="saving"
          :disabled="loading || testing"
          @click="saveSettings"
        >
          Lưu cấu hình
        </VBtn>
      </VCardActions>
    </VCard>

    <VSnackbar
      v-model="snack.show"
      :color="snack.color"
      location="bottom end"
      timeout="3000"
    >
      {{ snack.text }}
    </VSnackbar>
  </div>
</template>
