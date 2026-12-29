<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Pinterest & Chất liệu" trong Cài đặt hệ thống.
  =====================================================================
  - Kết nối nhóm cài đặt 'pinterest' (`Modules/VisualStyle` -> bảng `settings`)
    qua `useSettingsGroup('pinterest')`, đồng bộ chuẩn với `StorageTab.vue`
    của Google Drive.
  - Hỗ trợ 2 chế độ xác thực:
    1) OAuth 2.0 (App ID + App Secret mã hóa + nút Ủy quyền 1 chạm).
    2) Personal Access Token trực tiếp (mã hóa DB).
  - Có nút sao chép nhanh Redirect URI, nút "Kiểm tra kết nối Pinterest"
    (`POST /v1/admin/visual-style/pinterest/test`) và thẻ quản lý tài khoản.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref, shallowRef } from 'vue'
import { useSettingsGroup } from '@modules/Settings/resources/js/composables/useSettingsGroup'
import { $api, firstErrorMessage } from '@/utils/api'
import PinterestAccountStatusCard from '../PinterestAccountStatusCard.vue'
import PinterestSerperSearchCard from '../PinterestSerperSearchCard.vue'

const route = useRoute()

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
  notify,
} = useSettingsGroup('pinterest')

const statusData = ref(null)
const testResult = ref(null)
const oauthBanner = ref(null)

const showAppSecret = shallowRef(false)
const showAccessToken = shallowRef(false)
const testing = shallowRef(false)
const connecting = shallowRef(false)
const disconnecting = shallowRef(false)
const syncingBoards = shallowRef(false)

const authModeItems = [
  { title: 'OAuth 2.0 (App ID & App Secret — khuyên dùng, tự gia hạn token)', value: 'oauth2' },
  { title: 'Personal Access Token (Dán trực tiếp từ Pinterest Developer Portal)', value: 'access_token' },
]

const isOAuthMode = computed(() => (form.value.pinterest_auth_mode || 'oauth2') === 'oauth2')

const defaultCallbackUri = computed(() => {
  if (statusData.value?.redirect_uri)
    return statusData.value.redirect_uri
  if (typeof window !== 'undefined' && window.location?.origin)
    return `${window.location.origin}/api/v1/admin/visual-style/pinterest/callback`

  return '/api/v1/admin/visual-style/pinterest/callback'
})

const appSecretPlaceholder = computed(() => (
  secretConfigured.value.pinterest_app_secret
    ? 'Đã lưu (được mã hóa) — để trống để giữ nguyên hoặc nhập mới để thay thế'
    : 'Nhập Pinterest App Secret từ developers.pinterest.com'
))

const accessTokenPlaceholder = computed(() => (
  secretConfigured.value.pinterest_access_token
    ? 'Đã lưu (được mã hóa) — để trống để giữ nguyên hoặc dán token mới'
    : 'pina_...'
))

async function loadConnectionStatus() {
  try {
    const res = await $api('/v1/admin/visual-style/pinterest/status')
    statusData.value = res?.data ?? res ?? null
  }
  catch {
    statusData.value = null
  }
}

async function copyRedirectUri() {
  const targetUri = (form.value.pinterest_redirect_uri || '').trim() || defaultCallbackUri.value
  try {
    if (typeof navigator !== 'undefined' && navigator.clipboard) {
      await navigator.clipboard.writeText(targetUri)
      notify('Đã sao chép Redirect URI vào khay nhớ tạm.')
    }
  }
  catch {
    notify('Không thể sao chép tự động, vui lòng bôi đen URL để chép.', 'warning')
  }
}

async function testPinterestConnection(connectToken = false) {
  testing.value = !connectToken
  connecting.value = connectToken
  testResult.value = null

  try {
    if (connectToken) {
      const savedOk = await save()
      if (!savedOk)
        return
    }

    const res = await $api('/v1/admin/visual-style/pinterest/test', {
      method: 'POST',
      body: {
        pinterest_auth_mode: form.value.pinterest_auth_mode || 'oauth2',
        pinterest_app_id: form.value.pinterest_app_id || null,
        pinterest_app_secret: form.value.pinterest_app_secret || null,
        pinterest_redirect_uri: form.value.pinterest_redirect_uri || null,
        pinterest_access_token: form.value.pinterest_access_token || null,
        pinterest_scopes: form.value.pinterest_scopes || null,
        pinterest_include_secret_boards: Boolean(form.value.pinterest_include_secret_boards ?? true),
        connect_token: connectToken,
      },
    })

    const payload = res?.data ?? res ?? {}
    testResult.value = {
      ok: true,
      message: res?.message || payload?.message || 'Kiểm tra kết nối Pinterest thành công.',
      account: payload?.account || null,
      boards_count: payload?.boards_count ?? null,
    }

    if (connectToken)
      await loadConnectionStatus()
  }
  catch (error) {
    testResult.value = {
      ok: false,
      message: firstErrorMessage(error) || 'Không thể kết nối Pinterest API v5. Vui lòng kiểm tra lại khóa cấu hình.',
    }
  }
  finally {
    testing.value = false
    connecting.value = false
  }
}

async function startOAuthConnect() {
  connecting.value = true
  try {
    const savedOk = await save()
    if (!savedOk)
      return

    const returnPath = '/admin/settings/general?tab=pinterest'
    const res = await $api(`/v1/admin/visual-style/pinterest/authorize-url?return_path=${encodeURIComponent(returnPath)}`)
    const authorizeUrl = res?.data?.authorize_url || res?.authorize_url
    if (authorizeUrl && typeof window !== 'undefined') {
      window.location.href = authorizeUrl

      return
    }
    notify('Không nhận được URL ủy quyền Pinterest.', 'error')
  }
  catch (error) {
    notify(firstErrorMessage(error) || 'Không thể khởi tạo kết nối OAuth Pinterest.', 'error')
  }
  finally {
    connecting.value = false
  }
}

async function handleRefreshBoards() {
  syncingBoards.value = true
  try {
    await $api('/v1/admin/visual-style/pinterest/boards/refresh', { method: 'POST' })
    await loadConnectionStatus()
    notify('Đã cập nhật danh sách Board cá nhân từ Pinterest.')
  }
  catch (error) {
    notify(firstErrorMessage(error) || 'Làm mới danh sách Board thất bại.', 'error')
  }
  finally {
    syncingBoards.value = false
  }
}

async function handleDisconnect() {
  disconnecting.value = true
  try {
    await $api('/v1/admin/visual-style/pinterest/disconnect', { method: 'POST' })
    await loadConnectionStatus()
    testResult.value = null
    notify('Đã ngắt kết nối tài khoản Pinterest.')
  }
  catch (error) {
    notify(firstErrorMessage(error) || 'Ngắt kết nối thất bại.', 'error')
  }
  finally {
    disconnecting.value = false
  }
}

async function saveSettings() {
  const maxPins = Number(form.value.pinterest_sync_max_pins)
  form.value.pinterest_sync_max_pins = Number.isFinite(maxPins)
    ? Math.max(10, Math.min(300, Math.trunc(maxPins)))
    : 120

  const ok = await save()
  if (ok)
    await loadConnectionStatus()

  return ok
}

function resetDefaults() {
  form.value = {
    ...form.value,
    pinterest_enabled: false,
    pinterest_auth_mode: 'oauth2',
    pinterest_app_id: null,
    pinterest_app_secret: '',
    pinterest_redirect_uri: null,
    pinterest_access_token: '',
    pinterest_scopes: 'user_accounts:read,boards:read,boards:read_secret,pins:read,pins:read_secret',
    pinterest_sync_max_pins: 120,
    pinterest_include_secret_boards: true,
  }
  testResult.value = null
}

onMounted(async () => {
  if (route.query.pinterest_connected === '1') {
    oauthBanner.value = {
      type: 'success',
      text: 'Đã kết nối tài khoản Pinterest cá nhân và đồng bộ danh sách Board thành công!',
    }
  }
  else if (typeof route.query.pinterest_error === 'string' && route.query.pinterest_error) {
    oauthBanner.value = {
      type: 'error',
      text: `Kết nối Pinterest thất bại: ${route.query.pinterest_error}`,
    }
  }

  await Promise.all([load(), loadConnectionStatus()])
})

defineExpose({ saveSettings, resetDefaults })
</script>

<template>
  <form
    class="d-flex flex-column gap-6"
    aria-label="Cấu hình Pinterest API v5"
    @submit.prevent="saveSettings"
  >
    <VAlert
      v-if="conflict"
      type="warning"
      variant="tonal"
      closable
    >
      Cấu hình Pinterest vừa được cập nhật từ phiên khác. Bấm tải lại để đồng bộ trước khi lưu.
      <template #append>
        <VBtn
          type="button"
          size="small"
          variant="tonal"
          @click="load"
        >
          Tải lại
        </VBtn>
      </template>
    </VAlert>

    <VAlert
      v-if="oauthBanner"
      :type="oauthBanner.type"
      variant="tonal"
      closable
      role="status"
      @click:close="oauthBanner = null"
    >
      {{ oauthBanner.text }}
    </VAlert>

    <VCard :loading="loading">
      <VCardItem>
        <template #prepend>
          <VAvatar
            color="error"
            variant="tonal"
            rounded
          >
            <VIcon
              icon="tabler-brand-pinterest"
              size="22"
            />
          </VAvatar>
        </template>

        <VCardTitle class="d-flex align-center flex-wrap gap-2">
          <span>Pinterest API v5 &amp; Kho Chất liệu Thiết kế</span>
          <VChip
            size="x-small"
            :color="form.pinterest_enabled ? 'success' : 'secondary'"
            variant="tonal"
          >
            {{ form.pinterest_enabled ? 'Đang bật' : 'Đang tắt' }}
          </VChip>
        </VCardTitle>
        <VCardSubtitle>
          Kết nối tài khoản Pinterest cá nhân của xưởng để đọc toàn bộ Board (kể cả Secret Board) vào 5 ngăn chất liệu với chi phí 0đ LLM.
        </VCardSubtitle>

        <template #append>
          <VSwitch
            v-model="form.pinterest_enabled"
            color="primary"
            inset
            hide-details
            label="Kích hoạt"
          />
        </template>
      </VCardItem>

      <VDivider />

      <VCardText class="d-flex flex-column gap-6">
        <PinterestAccountStatusCard
          :status-data="statusData"
          :auth-mode="form.pinterest_auth_mode || 'oauth2'"
          :connecting="connecting"
          :disconnecting="disconnecting"
          :syncing-boards="syncingBoards"
          @connect-oauth="startOAuthConnect"
          @connect-token="testPinterestConnection(true)"
          @refresh-boards="handleRefreshBoards"
          @disconnect="handleDisconnect"
        />

        <VRow>
          <VCol
            cols="12"
            md="7"
          >
            <AppSelect
              v-model="form.pinterest_auth_mode"
              :items="authModeItems"
              label="Phương thức xác thực"
              :error-messages="errors.pinterest_auth_mode"
            />
          </VCol>
          <VCol
            cols="12"
            md="5"
          >
            <AppTextField
              v-model.number="form.pinterest_sync_max_pins"
              type="number"
              min="10"
              max="300"
              label="Số Pin tối đa / lượt đồng bộ Board"
              hint="Mặc định 120 Pin mới mỗi lần bấm Đồng bộ (0đ LLM)"
              persistent-hint
              :error-messages="errors.pinterest_sync_max_pins"
            />
          </VCol>
        </VRow>

        <VDivider />

        <VRow v-if="isOAuthMode">
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="form.pinterest_app_id"
              name="pinterest_app_id"
              label="Pinterest App ID"
              placeholder="Ví dụ: 1502345"
              autocorrect="off"
              autocapitalize="none"
              spellcheck="false"
              :error-messages="errors.pinterest_app_id"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption text-medium-emphasis">Pinterest App Secret</span>
              <VChip
                size="x-small"
                :color="secretConfigured.pinterest_app_secret ? 'success' : 'warning'"
                variant="tonal"
              >
                {{ secretConfigured.pinterest_app_secret ? 'Đã lưu (mã hóa)' : 'Chưa lưu' }}
              </VChip>
            </div>
            <AppTextField
              v-model="form.pinterest_app_secret"
              name="pinterest_app_secret"
              :type="showAppSecret ? 'text' : 'password'"
              :placeholder="appSecretPlaceholder"
              autocomplete="off"
              autocorrect="off"
              autocapitalize="none"
              spellcheck="false"
              :append-inner-icon="showAppSecret ? 'tabler-eye-off' : 'tabler-eye'"
              :error-messages="errors.pinterest_app_secret"
              @click:append-inner="showAppSecret = !showAppSecret"
            />
          </VCol>

          <VCol cols="12">
            <AppTextField
              v-model="form.pinterest_redirect_uri"
              name="pinterest_redirect_uri"
              label="OAuth Redirect URI (khai báo trong Pinterest Developer App)"
              :placeholder="defaultCallbackUri"
              hint="Để trống để hệ thống tự dùng URL mặc định phía trên. Bấm biểu tượng sao chép để dán vào mục Redirect URIs trên developers.pinterest.com."
              persistent-hint
              autocorrect="off"
              autocapitalize="none"
              spellcheck="false"
              append-inner-icon="tabler-copy"
              :error-messages="errors.pinterest_redirect_uri"
              @click:append-inner="copyRedirectUri"
            />
          </VCol>

          <VCol cols="12">
            <AppTextField
              v-model="form.pinterest_scopes"
              name="pinterest_scopes"
              label="Quyền OAuth (Scopes)"
              autocorrect="off"
              autocapitalize="none"
              spellcheck="false"
              hint="Cần giữ boards:read_secret và pins:read_secret để đọc được các Board bí mật của bạn."
              persistent-hint
              :error-messages="errors.pinterest_scopes"
            />
          </VCol>
        </VRow>

        <div v-else>
          <div class="d-flex align-center justify-space-between mb-1">
            <span class="text-subtitle-2 font-weight-medium">Pinterest Personal Access Token</span>
            <VChip
              size="x-small"
              :color="secretConfigured.pinterest_access_token ? 'success' : 'warning'"
              variant="tonal"
            >
              {{ secretConfigured.pinterest_access_token ? 'Đã lưu (mã hóa)' : 'Chưa lưu' }}
            </VChip>
          </div>
          <AppTextField
            v-model="form.pinterest_access_token"
            name="pinterest_access_token"
            :type="showAccessToken ? 'text' : 'password'"
            :placeholder="accessTokenPlaceholder"
            autocomplete="off"
            autocorrect="off"
            autocapitalize="none"
            spellcheck="false"
            hint="Tạo trực tiếp trong mục Generate Access Token tại developers.pinterest.com với quyền user_accounts:read, boards:read, pins:read."
            persistent-hint
            :append-inner-icon="showAccessToken ? 'tabler-eye-off' : 'tabler-eye'"
            :error-messages="errors.pinterest_access_token"
            @click:append-inner="showAccessToken = !showAccessToken"
          />
        </div>

        <VDivider />

        <VRow>
          <VCol
            cols="12"
            md="6"
          >
            <VSwitch
              v-model="form.pinterest_include_secret_boards"
              color="primary"
              label="Đồng bộ cả Board bí mật (Secret Boards)"
              hint="Tự động hiển thị các Board riêng tư trong mục Pinterest của tôi"
              persistent-hint
            />
          </VCol>
        </VRow>

        <VAlert
          v-if="testResult"
          :type="testResult.ok ? 'success' : 'error'"
          variant="tonal"
          closable
          role="status"
          aria-live="polite"
          @click:close="testResult = null"
        >
          <div class="font-weight-medium">
            {{ testResult.message }}
          </div>
          <div
            v-if="testResult.ok && testResult.account"
            class="text-body-2 mt-1"
          >
            Tài khoản: <b>{{ testResult.account.account_name || testResult.account.username }}</b>
            <span v-if="testResult.account.username"> (@{{ testResult.account.username }})</span>
            <span v-if="testResult.boards_count !== null"> · Phát hiện <b>{{ testResult.boards_count }}</b> Board</span>
          </div>
        </VAlert>
      </VCardText>

      <VDivider />

      <VCardActions class="justify-end flex-wrap gap-3 pa-4">
        <VBtn
          type="button"
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-plug-connected"
          :loading="testing"
          :disabled="loading || saving"
          @click="testPinterestConnection(false)"
        >
          Kiểm tra kết nối Pinterest
        </VBtn>
        <VBtn
          type="submit"
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="saving"
          :disabled="loading || testing"
        >
          Lưu cấu hình
        </VBtn>
      </VCardActions>
    </VCard>

    <PinterestSerperSearchCard
      @saved="msg => notify(msg, 'success')"
      @error="msg => notify(msg, 'error')"
    />

    <VSnackbar
      v-model="snack.show"
      :color="snack.color"
      location="bottom end"
      timeout="3000"
    >
      {{ snack.text }}
    </VSnackbar>
  </form>
</template>
