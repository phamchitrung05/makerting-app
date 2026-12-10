<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang quản lý các kênh kết nối OmniInbox (Facebook
  Messenger, Zalo OA OAuth v4 & sẵn sàng mở rộng Website Widget).
  =====================================================================

  Hiển thị 4 thẻ KPI tổng hợp, bộ lọc tìm kiếm/nền tảng, danh sách kênh
  kèm Webhook URL sao chép nhanh, nút test kết nối API, ủy quyền Zalo OA
  OAuth v4, làm mới token chủ động và dialog thêm/sửa/xóa mềm.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - filteredChannels: lọc danh sách kênh theo từ khóa và nền tảng đã chọn.
  - kpiCards: tính 4 chỉ số tổng kênh, đang hoạt động, kênh Zalo OA, tổng hội thoại.
  - openCreateDialog() / openEditDialog() / openDeleteDialog(): mở dialog tương ứng.
  - copyWebhookUrl(url): sao chép đường dẫn webhook vào clipboard.
  - handleTestConnection(channel): gọi API kiểm tra kết nối trực tiếp với nền tảng.
  - handleOAuthAuthorize(channel): chuyển hướng sang màn hình ủy quyền OAuth v4 Zalo OA.
  - handleRefreshToken(channel): làm mới Access Token ngay qua Refresh Token.
  - confirmDelete(): xác nhận xóa mềm kênh kết nối qua store.
  - statusMeta(status) / aiModeLabel(mode): ánh xạ nhãn & màu hiển thị tiếng Việt.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Dữ liệu từ `useOmniInboxStore` (`options`, `channels`).
  - OUTPUT: UI quản trị kênh kết nối, dialog thêm/sửa/xóa và điều hướng sang Live Chat.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import ChannelConnectDialog from '../components/dialogs/ChannelConnectDialog.vue'
import ZaloPersonalQrDialog from '../components/dialogs/ZaloPersonalQrDialog.vue'
import { useOmniInboxStore } from '../stores/omniInbox'

const route = useRoute()
const router = useRouter()
const snackbar = useSnackbar()
const store = useOmniInboxStore()

const searchQuery = ref('')
const selectedPlatform = ref('')
const dialogOpen = ref(false)
const editingChannel = ref(null)
const qrDialogOpen = ref(false)
const qrChannel = ref(null)
const testingId = ref(null)
const oauthLoadingId = ref(null)
const refreshingId = ref(null)
const restoringId = ref(null)
const disconnectingId = ref(null)

const platformFilterItems = computed(() => {
  const fromApi = store.options?.platforms
  if (Array.isArray(fromApi) && fromApi.length)
    return fromApi.map(item => ({ title: item.label, value: item.value }))

  return [
    { title: 'Facebook Messenger', value: 'facebook_messenger' },
    { title: 'Zalo OA', value: 'zalo_oa' },
    { title: 'Zalo Cá nhân', value: 'zalo_personal' },
    { title: 'Website Chat', value: 'web_widget' },
  ]
})

const deleteDialog = ref(false)
const deletingChannel = ref(null)
const deleting = ref(false)

const filteredChannels = computed(() => {
  const term = searchQuery.value.trim().toLowerCase()

  return store.channels.filter(ch => {
    if (selectedPlatform.value && ch.platform !== selectedPlatform.value)
      return false
    if (!term)
      return true

    return [ch.name, ch.code, ch.external_channel_id]
      .filter(Boolean)
      .some(v => String(v).toLowerCase().includes(term))
  })
})

const kpiCards = computed(() => {
  const total = store.channels.length
  const active = store.channels.filter(c => c.status === 'active').length
  const zaloCount = store.channels.filter(c => c.platform === 'zalo_oa' || c.platform === 'zalo_personal').length
  const convTotal = store.channels.reduce((sum, c) => sum + Number(c.conversations_count || 0), 0)

  return [
    { label: 'Tổng kênh kết nối', value: total, color: 'primary', icon: 'tabler-plug-connected' },
    { label: 'Đang hoạt động', value: active, color: 'success', icon: 'tabler-circle-check' },
    { label: 'Kênh Zalo (OA + Cá nhân)', value: zaloCount, color: 'info', icon: 'tabler-message-circle-2' },
    { label: 'Hội thoại đã tiếp nhận', value: convTotal, color: 'warning', icon: 'tabler-messages' },
  ]
})

/**
 * =====================================================================
 * CHỨC NĂNG: Mở dialog "Kết nối nền tảng" ở chế độ tạo kênh mới.
 * =====================================================================
 *
 * INPUT: không.
 * OUTPUT: void. SIDE EFFECT: đặt `editingChannel = null` và bật `dialogOpen`.
 * =====================================================================
 */
function openCreateDialog() {
  editingChannel.value = null
  dialogOpen.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở dialog "Kết nối nền tảng" ở chế độ chỉnh sửa kênh hiện có.
 * =====================================================================
 *
 * INPUT:
 * - channel (Object): bản ghi kênh được chọn từ danh sách.
 *
 * OUTPUT:
 * - void. SIDE EFFECT: gán `editingChannel = channel` và bật `dialogOpen`.
 * =====================================================================
 */
function openEditDialog(channel) {
  editingChannel.value = channel
  dialogOpen.value = true
}

/**
 * CHỨC NĂNG: Mở hộp thoại quét mã QR nhanh cho kênh Zalo Cá nhân.
 * INPUT: channel (Object). OUTPUT: void.
 */
function openQrDialog(channel) {
  qrChannel.value = channel
  qrDialogOpen.value = true
}

/**
 * CHỨC NĂNG: Khôi phục nhanh phiên Zalo Cá nhân từ credentials đã lưu Vault.
 * INPUT: channel (Object). OUTPUT: Promise<void>.
 */
async function handleRestoreQrSession(channel) {
  if (!channel?.id || restoringId.value)
    return

  restoringId.value = channel.id
  try {
    await store.restoreChannelQr(channel.id)
    snackbar.success(`Đã khôi phục phiên Zalo Cá nhân cho "${channel.name}".`)
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Khôi phục phiên "${channel.name}" thất bại.`)
  } finally {
    restoringId.value = null
  }
}

/**
 * CHỨC NĂNG: Ngắt phiên Zalo Cá nhân đang chạy cho một kênh.
 * INPUT: channel (Object). OUTPUT: Promise<void>.
 */
async function handleDisconnectQrSession(channel) {
  if (!channel?.id || disconnectingId.value)
    return

  disconnectingId.value = channel.id
  try {
    await store.disconnectChannelQr(channel.id)
    snackbar.success(`Đã ngắt phiên Zalo Cá nhân "${channel.name}".`)
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Không thể ngắt phiên "${channel.name}".`)
  } finally {
    disconnectingId.value = null
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở dialog xác nhận trước khi xóa mềm kênh kết nối.
 * =====================================================================
 *
 * INPUT:
 * - channel (Object): kênh dự kiến xóa.
 *
 * OUTPUT:
 * - void. SIDE EFFECT: gán `deletingChannel = channel` và bật `deleteDialog`.
 * =====================================================================
 */
function openDeleteDialog(channel) {
  deletingChannel.value = channel
  deleteDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Sao chép Webhook URL công khai của kênh vào clipboard.
 * =====================================================================
 *
 * INPUT:
 * - url (string): Webhook URL cần sao chép.
 *
 * OUTPUT:
 * - Promise<void>: hiển thị snackbar thông báo thành công hoặc cảnh báo fallback.
 * =====================================================================
 */
async function copyWebhookUrl(url) {
  try {
    await navigator.clipboard.writeText(url)
    snackbar.success('Đã sao chép Webhook URL vào clipboard.')
  } catch {
    snackbar.warning('Không thể tự sao chép, hãy bôi đen và copy thủ công.')
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gọi API kiểm tra kết nối trực tiếp tới nền tảng ngoài cho kênh.
 * =====================================================================
 *
 * INPUT:
 * - channel (Object): kênh cần test (`channel.id`).
 *
 * OUTPUT:
 * - Promise<void>: hiển thị snackbar kết quả hoặc thông báo lỗi từ Graph API.
 *
 * SIDE EFFECT:
 * - Bật/tắt `testingId` và cập nhật lại kênh trong store nếu lấy được profile/avatar.
 * =====================================================================
 */
async function handleTestConnection(channel) {
  if (!channel?.id || testingId.value)
    return

  testingId.value = channel.id
  try {
    const res = await store.testChannel(channel.id)

    snackbar.success(res?.test_result?.message || `Kết nối "${channel.name}" thành công.`)
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Không thể kiểm tra kết nối kênh "${channel.name}".`)
  } finally {
    testingId.value = null
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở luồng ủy quyền OAuth v4 cho kênh (vd Zalo OA) và chuyển hướng trình duyệt.
 * =====================================================================
 *
 * INPUT: channel (Object).
 * OUTPUT: Promise<void>. SIDE EFFECT: điều hướng sang URL OAuth của Zalo OA.
 * =====================================================================
 */
async function handleOAuthAuthorize(channel) {
  if (!channel?.id || oauthLoadingId.value)
    return

  oauthLoadingId.value = channel.id
  try {
    const res = await store.requestChannelOAuthUrl(channel.id)
    if (res?.redirect_url) {
      window.location.href = res.redirect_url

      return
    }
    snackbar.error('Không lấy được liên kết ủy quyền OAuth.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể khởi tạo phiên ủy quyền OAuth.')
  } finally {
    oauthLoadingId.value = null
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gọi API làm mới Access Token ngay lập tức cho kênh OAuth (Zalo OA).
 * =====================================================================
 *
 * INPUT: channel (Object).
 * OUTPUT: Promise<void>. SIDE EFFECT: cập nhật token mới và `token_expires_at` trong store.
 * =====================================================================
 */
async function handleRefreshToken(channel) {
  if (!channel?.id || refreshingId.value)
    return

  refreshingId.value = channel.id
  try {
    await store.refreshChannelToken(channel.id)
    snackbar.success(`Đã làm mới Access Token cho "${channel.name}".`)
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Làm mới token cho "${channel.name}" thất bại.`)
  } finally {
    refreshingId.value = null
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gửi yêu cầu xóa mềm kênh đang chọn và đóng dialog xác nhận.
 * =====================================================================
 *
 * INPUT: không (đọc `deletingChannel.value`).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: gọi `store.deleteChannel()`, bật/tắt `deleting`, hiện snackbar.
 * =====================================================================
 */
async function confirmDelete() {
  if (!deletingChannel.value || deleting.value)
    return

  deleting.value = true
  try {
    await store.deleteChannel(deletingChannel.value.id)
    snackbar.success(`Đã xóa kênh "${deletingChannel.value.name}".`)
    deleteDialog.value = false
    deletingChannel.value = null
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể xóa kênh.')
  } finally {
    deleting.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Ánh xạ trạng thái kênh sang nhãn tiếng Việt và màu Vuetify.
 * =====================================================================
 *
 * INPUT: status (string). OUTPUT: { label: string, color: string }.
 * =====================================================================
 */
function statusMeta(status) {
  return {
    active: { label: 'Hoạt động', color: 'success' },
    paused: { label: 'Tạm dừng', color: 'warning' },
    token_expired: { label: 'Hết hạn Token', color: 'error' },
    disconnected: { label: 'Ngắt kết nối', color: 'secondary' },
  }[status] || { label: status, color: 'secondary' }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Ánh xạ mã chế độ AI mặc định sang nhãn tiếng Việt dễ đọc.
 * =====================================================================
 *
 * INPUT: mode (string). OUTPUT: string.
 * =====================================================================
 */
function aiModeLabel(mode) {
  return {
    ai_auto: 'AI Tự động 24/7',
    ai_draft: 'AI Soạn nháp',
    human_takeover: 'Nhân viên trực tiếp',
  }[mode] || mode
}

onMounted(async () => {
  await Promise.allSettled([
    store.fetchOptions(),
    store.fetchChannels(),
  ])

  if (route.query.oauth_status === 'success') {
    const chName = route.query.channel_name ? ` "${route.query.channel_name}"` : ''

    snackbar.success(`Đã ủy quyền OAuth Zalo OA cho kênh${chName} thành công!`)
    router.replace({ query: {} })
  } else if (route.query.oauth_status === 'error') {
    snackbar.error(String(route.query.oauth_message || 'Ủy quyền OAuth thất bại.'))
    router.replace({ query: {} })
  }
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Kênh kết nối OmniInbox
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý cấu hình Webhook, OAuth, Token &amp; Quét mã QR (Facebook Messenger, Zalo OA, Zalo Cá nhân)
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-messages"
          @click="router.push({ name: 'admin-omni-inbox-chat' })"
        >
          Mở Hộp thư trực tuyến
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="openCreateDialog"
        >
          Kết nối nền tảng
        </VBtn>
      </div>
    </div>

    <!-- KPI Cards -->
    <VRow class="mb-6">
      <VCol
        v-for="kpi in kpiCards"
        :key="kpi.label"
        cols="12"
        sm="6"
        md="3"
      >
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-body-2 text-medium-emphasis mb-1">
                {{ kpi.label }}
              </div>
              <div class="text-h4 font-weight-medium">
                {{ kpi.value }}
              </div>
            </div>
            <VAvatar
              :color="kpi.color"
              variant="tonal"
              size="44"
            >
              <VIcon
                :icon="kpi.icon"
                size="24"
              />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Filter Bar -->
    <VCard class="mb-6">
      <VCardText>
        <VRow align="center">
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm theo tên kênh, mã code hoặc Page ID..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>
          <VCol
            cols="12"
            md="3"
          >
            <AppSelect
              v-model="selectedPlatform"
              placeholder="Tất cả nền tảng"
              clearable
              :items="platformFilterItems"
              item-title="title"
              item-value="value"
            />
          </VCol>
          <VCol
            cols="12"
            md="3"
            class="d-flex justify-end"
          >
            <VBtn
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-refresh"
              :loading="store.channelsLoading"
              @click="store.fetchChannels()"
            >
              Tải lại
            </VBtn>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Channel List -->
    <VCard>
      <VProgressLinear
        v-if="store.channelsLoading"
        indeterminate
        color="primary"
      />

      <VCardText v-if="!store.channelsLoading && !filteredChannels.length">
        <div class="text-center py-10">
          <VAvatar
            color="info"
            variant="tonal"
            size="60"
            class="mb-4"
          >
            <VIcon
              icon="tabler-brand-messenger"
              size="30"
            />
          </VAvatar>
          <div class="text-h6 mb-2">
            Chưa có kênh kết nối nào
          </div>
          <div class="text-body-2 text-medium-emphasis mb-6">
            Hãy kết nối nền tảng đầu tiên để lấy Webhook URL và bắt đầu tiếp nhận tin nhắn thật.
          </div>
          <VBtn
            color="primary"
            prepend-icon="tabler-plus"
            @click="openCreateDialog"
          >
            Kết nối nền tảng
          </VBtn>
        </div>
      </VCardText>

      <VTable v-else>
        <thead>
          <tr>
            <th>Kênh &amp; Nền tảng</th>
            <th>Webhook URL (Meta / Zalo App)</th>
            <th>Chế độ AI</th>
            <th>Trạng thái &amp; Token</th>
            <th>Hội thoại</th>
            <th class="text-end">
              Thao tác
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="ch in filteredChannels"
            :key="ch.id"
          >
            <td class="py-3">
              <div class="d-flex align-center gap-3">
                <VAvatar
                  :color="ch.platform_color || 'info'"
                  variant="tonal"
                  size="40"
                >
                  <VImg
                    v-if="ch.avatar_url"
                    :src="ch.avatar_url"
                  />
                  <VIcon
                    v-else
                    :icon="ch.platform_icon || 'tabler-brand-messenger'"
                  />
                </VAvatar>
                <div>
                  <div class="font-weight-medium">
                    {{ ch.name }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ ch.platform_label }}
                    <span v-if="ch.external_channel_id"> • ID: {{ ch.external_channel_id }}</span>
                  </div>
                </div>
              </div>
            </td>

            <td>
              <div class="d-flex align-center gap-2">
                <code class="text-caption text-truncate webhook-code">{{ ch.webhook_url }}</code>
                <VBtn
                  icon="tabler-copy"
                  size="x-small"
                  variant="text"
                  color="secondary"
                  @click="copyWebhookUrl(ch.webhook_url)"
                />
              </div>
              <div
                v-if="ch.credentials_masked?.verify_token"
                class="text-caption text-medium-emphasis"
              >
                Verify Token: {{ ch.credentials_masked.verify_token }}
              </div>
            </td>

            <td>
              <VChip
                size="small"
                variant="tonal"
                color="primary"
              >
                {{ aiModeLabel(ch.default_ai_mode) }}
              </VChip>
            </td>

            <td>
              <div class="d-flex flex-column align-start gap-1">
                <VChip
                  size="small"
                  :color="statusMeta(ch.status).color"
                  variant="tonal"
                >
                  {{ statusMeta(ch.status).label }}
                </VChip>
                <span
                  v-if="ch.token_expires_at"
                  class="text-caption"
                  :class="ch.is_token_expiring_soon ? 'text-warning' : 'text-medium-emphasis'"
                >
                  Hết hạn: {{ new Date(ch.token_expires_at).toLocaleString('vi-VN') }}
                </span>
                <span
                  v-else-if="ch.qr_capable && ch.qr_ready"
                  class="text-caption text-success"
                >
                  Phiên QR đang kết nối
                </span>
                <span
                  v-else-if="ch.qr_capable && ch.has_qr_session"
                  class="text-caption text-warning"
                >
                  Đã lưu phiên — cần khôi phục hoặc quét lại QR
                </span>
                <span
                  v-else-if="ch.qr_capable"
                  class="text-caption text-medium-emphasis"
                >
                  Chưa đăng nhập mã QR
                </span>
              </div>
            </td>

            <td>
              <span class="font-weight-medium">{{ ch.conversations_count ?? 0 }}</span>
            </td>

            <td class="text-end">
              <div class="d-flex justify-end gap-1 flex-wrap">
                <VBtn
                  v-if="ch.qr_capable"
                  size="small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-qrcode"
                  @click="openQrDialog(ch)"
                >
                  Quét QR
                </VBtn>
                <VBtn
                  v-if="ch.qr_capable && ch.has_qr_session && !ch.qr_ready"
                  icon="tabler-refresh"
                  size="small"
                  variant="text"
                  color="warning"
                  title="Khôi phục phiên Zalo Cá nhân đã lưu"
                  :loading="restoringId === ch.id"
                  @click="handleRestoreQrSession(ch)"
                />
                <VBtn
                  v-if="ch.qr_capable && ch.qr_ready"
                  icon="tabler-plug-off"
                  size="small"
                  variant="text"
                  color="error"
                  title="Ngắt kết nối phiên Zalo Cá nhân"
                  :loading="disconnectingId === ch.id"
                  @click="handleDisconnectQrSession(ch)"
                />
                <VBtn
                  v-if="ch.oauth_capable"
                  size="small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-shield-lock"
                  :loading="oauthLoadingId === ch.id"
                  @click="handleOAuthAuthorize(ch)"
                >
                  Ủy quyền OAuth
                </VBtn>
                <VBtn
                  v-if="ch.oauth_capable && ch.has_refresh_token"
                  icon="tabler-refresh"
                  size="small"
                  variant="text"
                  color="warning"
                  title="Làm mới Access Token"
                  :loading="refreshingId === ch.id"
                  @click="handleRefreshToken(ch)"
                />
                <VBtn
                  size="small"
                  variant="tonal"
                  color="info"
                  prepend-icon="tabler-plug-connected"
                  :loading="testingId === ch.id"
                  @click="handleTestConnection(ch)"
                >
                  Kiểm tra
                </VBtn>
                <VBtn
                  icon="tabler-edit"
                  size="small"
                  variant="text"
                  @click="openEditDialog(ch)"
                />
                <VBtn
                  icon="tabler-trash"
                  size="small"
                  variant="text"
                  color="error"
                  @click="openDeleteDialog(ch)"
                />
              </div>
            </td>
          </tr>
        </tbody>
      </VTable>
    </VCard>

    <ChannelConnectDialog
      v-model="dialogOpen"
      :channel="editingChannel"
      @saved="store.fetchChannels()"
    />

    <ZaloPersonalQrDialog
      v-model="qrDialogOpen"
      :channel="qrChannel"
      @updated="ch => { qrChannel = ch }"
    />

    <!-- Dialog xác nhận xóa -->
    <VDialog
      v-model="deleteDialog"
      max-width="460"
      scrollable
      :persistent="deleting"
      @after-leave="deletingChannel = null"
    >
      <AppDialogLayout
        v-if="deletingChannel"
        title="Xác nhận xóa kênh kết nối"
        :close-disabled="deleting"
        close-label="Đóng hộp thoại xác nhận xóa"
        @close="deleteDialog = false"
      >
        <VCardText>
          <p class="mb-0">
            Bạn có chắc muốn gỡ kênh <strong>{{ deletingChannel.name }}</strong>? Webhook của kênh này sẽ ngừng tiếp nhận tin nhắn mới.
          </p>
        </VCardText>
        <template #footer>
          <VCardActions class="justify-end">
            <VBtn
              variant="tonal"
              color="secondary"
              :disabled="deleting"
              @click="deleteDialog = false"
            >
              Hủy
            </VBtn>
            <VBtn
              variant="flat"
              color="error"
              :loading="deleting"
              @click="confirmDelete"
            >
              Xóa kênh
            </VBtn>
          </VCardActions>
        </template>
      </AppDialogLayout>
    </VDialog>
  </div>
</template>

<style scoped>
.webhook-code {
  max-inline-size: 260px;
}
</style>
