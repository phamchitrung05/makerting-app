<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel quét mã QR, theo dõi trạng thái phiên & khôi phục/
  ngắt kết nối cho kênh Zalo Cá nhân (`zalo_personal`).
  =====================================================================

  Dùng chung được cả trong `ChannelConnectDialog.vue` lẫn `ZaloPersonalQrDialog.vue`
  để tránh lặp logic polling QR (`2s/lần`, kèm `AbortController` và đếm ngược 90s).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - stateMeta: ánh xạ trạng thái Bridge (`qr_pending`, `qr_scanned`, `connected`, ...) sang chip UI.
  - startPolling() / stopPolling(): quản lý vòng lặp poll `/qr/status` và timer đếm ngược an toàn.
  - handleStartQr() / handleRestoreSession() / handleDisconnectSession(): gọi Pinia store.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `channel` (Object|null), `active` (Boolean), `autoStart` (Boolean).
  - OUTPUT: Emit `channel-updated(channel)` mỗi khi trạng thái kênh thay đổi từ API.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { useOmniInboxStore } from '../stores/omniInbox'

const props = defineProps({
  channel: {
    type: Object,
    default: null,
  },
  active: {
    type: Boolean,
    default: true,
  },
  autoStart: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['channelUpdated'])

const snackbar = useSnackbar()
const store = useOmniInboxStore()

const startingQr = ref(false)
const restoring = ref(false)
const disconnecting = ref(false)
const qrImage = ref('')
const qrState = ref('disconnected')
const qrExpiresAt = ref(null)
const secondsLeft = ref(0)
const totalSeconds = ref(90)
const scannedProfile = ref(null)
const lastError = ref('')
const ownUid = ref('')
const displayName = ref('')
const avatarUrl = ref('')

let pollTimer = null
let countdownTimer = null
let pollController = null
let pollBusy = false

const isChannelSaved = computed(() => Boolean(props.channel?.id))
const isBusy = computed(() => startingQr.value || restoring.value || disconnecting.value)
const isConnected = computed(() => qrState.value === 'connected' || Boolean(props.channel?.qr_ready))
const isPollingState = computed(() => ['qr_starting', 'qr_pending', 'qr_scanned'].includes(qrState.value))

const effectiveUid = computed(() => (
  ownUid.value
  || props.channel?.external_channel_id
  || props.channel?.credentials_masked?.own_uid
  || ''
))

const effectiveAvatar = computed(() => (
  scannedProfile.value?.avatar_url
  || avatarUrl.value
  || props.channel?.avatar_url
  || ''
))

const effectiveName = computed(() => (
  scannedProfile.value?.display_name
  || displayName.value
  || props.channel?.name
  || 'Zalo Cá nhân'
))

const countdownProgress = computed(() => {
  if (!totalSeconds.value || secondsLeft.value <= 0)
    return 0

  return Math.min(100, Math.round((secondsLeft.value / totalSeconds.value) * 100))
})

const stateMeta = computed(() => {
  const map = {
    connected: { label: 'Đã kết nối Zalo', color: 'success', icon: 'tabler-circle-check' },
    qr_starting: { label: 'Đang tạo mã QR...', color: 'info', icon: 'tabler-loader' },
    qr_pending: { label: 'Đang chờ quét mã QR', color: 'primary', icon: 'tabler-qrcode' },
    qr_scanned: { label: 'Đã quét — Chờ bấm Xác nhận trên ĐT', color: 'warning', icon: 'tabler-device-mobile-check' },
    qr_expired: { label: 'Mã QR đã hết hạn', color: 'error', icon: 'tabler-clock-off' },
    qr_declined: { label: 'Đã từ chối trên điện thoại', color: 'error', icon: 'tabler-x' },
    restoring: { label: 'Đang khôi phục phiên...', color: 'info', icon: 'tabler-refresh' },
    disconnected: { label: 'Chưa kết nối phiên', color: 'secondary', icon: 'tabler-plug-off' },
  }

  return map[qrState.value] || map.disconnected
})

/**
 * CHỨC NĂNG: Dọn toàn bộ interval poll QR, đếm ngược và hủy HTTP request đang chờ.
 * INPUT: không. OUTPUT: void.
 */
function stopPolling() {
  if (pollTimer) {
    clearInterval(pollTimer)
    pollTimer = null
  }
  if (countdownTimer) {
    clearInterval(countdownTimer)
    countdownTimer = null
  }
  if (pollController) {
    pollController.abort()
    pollController = null
  }
  pollBusy = false
}

/**
 * CHỨC NĂNG: Đồng bộ lại trạng thái UI ban đầu từ prop `channel`.
 * INPUT: ch (Object|null). OUTPUT: void.
 */
function syncFromChannel(ch) {
  stopPolling()
  qrImage.value = ''
  qrExpiresAt.value = null
  secondsLeft.value = 0
  scannedProfile.value = null
  lastError.value = ''

  if (!ch) {
    qrState.value = 'disconnected'
    ownUid.value = ''
    displayName.value = ''
    avatarUrl.value = ''

    return
  }

  qrState.value = ch.qr_ready ? 'connected' : 'disconnected'
  ownUid.value = ch.external_channel_id || ch.credentials_masked?.own_uid || ''
  displayName.value = ch.name || ''
  avatarUrl.value = ch.avatar_url || ''
}

/**
 * CHỨC NĂNG: Cập nhật bộ đếm ngược giây còn lại của mã QR theo `qrExpiresAt`.
 * INPUT: không. OUTPUT: void.
 */
function refreshCountdown() {
  if (!qrExpiresAt.value) {
    secondsLeft.value = 0

    return
  }

  const diffSec = Math.max(0, Math.ceil((new Date(qrExpiresAt.value).getTime() - Date.now()) / 1000))

  secondsLeft.value = diffSec
  if (diffSec <= 0 && qrState.value === 'qr_pending') {
    qrState.value = 'qr_expired'
    qrImage.value = ''
    stopPolling()
  }
}

/**
 * CHỨC NĂNG: Áp dụng dữ liệu phiên trả về từ `qr/status` hoặc `qr/restore` vào UI.
 * INPUT: session (Object), updatedChannel (Object|null). OUTPUT: void.
 */
function applySessionPayload(session, updatedChannel = null) {
  if (updatedChannel?.id)
    emit('channelUpdated', updatedChannel)

  if (!session || typeof session !== 'object')
    return

  if (session.state)
    qrState.value = session.state
  if (session.own_uid)
    ownUid.value = session.own_uid
  if (session.display_name)
    displayName.value = session.display_name
  if (session.avatar_url)
    avatarUrl.value = session.avatar_url
  if (session.scanned_profile)
    scannedProfile.value = session.scanned_profile
  if (session.last_error)
    lastError.value = session.last_error

  if (session.state === 'connected') {
    qrImage.value = ''
    qrExpiresAt.value = null
    secondsLeft.value = 0
    stopPolling()
    snackbar.success('Đăng nhập Zalo Cá nhân bằng mã QR thành công!')
  } else if (session.state === 'qr_expired' || session.state === 'qr_declined' || session.state === 'disconnected') {
    qrImage.value = ''
    qrExpiresAt.value = null
    secondsLeft.value = 0
    stopPolling()
  }
}

/**
 * CHỨC NĂNG: Gọi 1 lần poll `/qr/status` và bỏ qua an toàn nếu request bị hủy khi đóng dialog.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function pollOnce() {
  if (!props.active || !props.channel?.id || pollBusy || !isPollingState.value)
    return

  pollBusy = true
  pollController = new AbortController()
  try {
    const res = await store.pollChannelQrStatus(props.channel.id, { signal: pollController.signal })

    applySessionPayload(res?.session, res?.channel)
  } catch (err) {
    if (err?.name === 'AbortError' || err?.cause?.name === 'AbortError')
      return

    lastError.value = firstErrorMessage(err) || 'Mất kết nối khi kiểm tra trạng thái QR.'
  } finally {
    pollBusy = false
  }
}

/**
 * CHỨC NĂNG: Bật interval poll 2 giây/lần và timer đếm ngược 1 giây/lần cho mã QR.
 * INPUT: không. OUTPUT: void.
 */
function startPolling() {
  stopPolling()
  if (!props.active || !props.channel?.id)
    return

  refreshCountdown()
  countdownTimer = setInterval(refreshCountdown, 1000)
  pollTimer = setInterval(pollOnce, 2000)
}

/**
 * CHỨC NĂNG: Yêu cầu `zca-bridge` sinh mã QR mới và bắt đầu poll trạng thái.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleStartQr() {
  if (!props.channel?.id || isBusy.value)
    return

  startingQr.value = true
  lastError.value = ''
  scannedProfile.value = null
  try {
    const res = await store.startChannelQr(props.channel.id)
    const qr = res?.qr || {}

    if (res?.channel?.id)
      emit('channelUpdated', res.channel)

    qrImage.value = qr.qr_base64 || ''
    qrState.value = qr.state || 'qr_pending'
    totalSeconds.value = Math.max(15, Number(qr.expires_in || 90))
    qrExpiresAt.value = qr.qr_expires_at || new Date(Date.now() + totalSeconds.value * 1000).toISOString()

    if (qrImage.value)
      startPolling()
    else
      lastError.value = 'Bridge không trả về ảnh mã QR. Vui lòng kiểm tra service zca-bridge.'
  } catch (err) {
    qrState.value = 'disconnected'
    lastError.value = firstErrorMessage(err) || 'Không tạo được mã QR. Hãy chắc chắn dịch vụ zca-bridge đang chạy.'
    snackbar.error(lastError.value)
  } finally {
    startingQr.value = false
  }
}

/**
 * CHỨC NĂNG: Khôi phục phiên Zalo Cá nhân từ credentials đã mã hóa lưu Vault.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleRestoreSession() {
  if (!props.channel?.id || isBusy.value)
    return

  stopPolling()
  qrImage.value = ''
  qrExpiresAt.value = null
  secondsLeft.value = 0
  scannedProfile.value = null
  restoring.value = true
  lastError.value = ''
  try {
    const res = await store.restoreChannelQr(props.channel.id)
    const session = res?.session || {}

    if (res?.channel?.id)
      emit('channelUpdated', res.channel)

    if (session.state)
      qrState.value = session.state
    if (session.own_uid)
      ownUid.value = session.own_uid
    if (session.display_name)
      displayName.value = session.display_name
    if (session.avatar_url)
      avatarUrl.value = session.avatar_url

    snackbar.success('Đã khôi phục phiên Zalo Cá nhân thành công!')
  } catch (err) {
    lastError.value = firstErrorMessage(err) || 'Khôi phục phiên thất bại. Vui lòng quét lại mã QR.'
    snackbar.error(lastError.value)
  } finally {
    restoring.value = false
  }
}

/**
 * CHỨC NĂNG: Ngắt phiên WebSocket hiện tại trên `zca-bridge` và đặt trạng thái `disconnected`.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleDisconnectSession() {
  if (!props.channel?.id || isBusy.value)
    return

  disconnecting.value = true
  lastError.value = ''
  stopPolling()
  try {
    const res = await store.disconnectChannelQr(props.channel.id)

    qrImage.value = ''
    qrExpiresAt.value = null
    secondsLeft.value = 0
    scannedProfile.value = null
    qrState.value = res?.session?.state || 'disconnected'

    if (res?.channel?.id)
      emit('channelUpdated', res.channel)

    snackbar.success('Đã ngắt kết nối phiên Zalo Cá nhân.')
  } catch (err) {
    lastError.value = firstErrorMessage(err) || 'Không thể ngắt phiên Zalo Cá nhân.'
    snackbar.error(lastError.value)
  } finally {
    disconnecting.value = false
  }
}

watch(() => props.channel?.id, (newId, oldId) => {
  if (newId !== oldId)
    syncFromChannel(props.channel)
  else if (props.channel?.qr_ready && qrState.value !== 'connected')
    qrState.value = 'connected'
}, { immediate: true })

watch(() => props.active, active => {
  if (!active) {
    stopPolling()

    return
  }

  if (props.autoStart && isChannelSaved.value && !props.channel?.qr_ready && !qrImage.value)
    handleStartQr()
}, { immediate: true })

onBeforeUnmount(() => {
  stopPolling()
})
</script>

<template>
  <div>
    <VAlert
      v-if="!isChannelSaved"
      type="info"
      variant="tonal"
      density="compact"
      class="mb-4"
    >
      <div class="text-body-2">
        Hãy bấm <strong>Lưu &amp; Tạo kênh QR</strong> bên dưới trước. Sau khi tạo kênh xong, khung quét mã QR sẽ hiện ngay tại đây để bạn đăng nhập bằng <strong>nick Zalo phụ Trợ lý</strong>.
      </div>
    </VAlert>

    <VCard
      v-else
      variant="outlined"
      class="mb-4"
    >
      <VCardText>
        <!-- Header trạng thái phiên QR -->
        <div class="d-flex flex-wrap align-center justify-space-between gap-3 mb-4">
          <div class="d-flex align-center gap-3">
            <VAvatar
              size="44"
              color="primary"
              variant="tonal"
              class="border"
            >
              <VImg
                v-if="effectiveAvatar"
                :src="effectiveAvatar"
                :alt="effectiveName"
                cover
              />
              <VIcon
                v-else
                icon="tabler-message-circle-user"
                size="22"
              />
            </VAvatar>

            <div>
              <div class="font-weight-medium">
                {{ effectiveName }}
              </div>
              <div class="text-caption text-medium-emphasis">
                <span v-if="effectiveUid">UID: {{ effectiveUid }}</span>
                <span v-else>Chưa định danh tài khoản Zalo</span>
              </div>
            </div>
          </div>

          <VChip
            size="small"
            :color="stateMeta.color"
            variant="tonal"
            :prepend-icon="stateMeta.icon"
          >
            {{ stateMeta.label }}
          </VChip>
        </div>

        <!-- Cảnh báo an toàn nick phụ -->
        <VAlert
          type="warning"
          variant="tonal"
          density="compact"
          class="mb-4"
        >
          <div class="text-caption">
            Khuyến nghị đăng nhập bằng <strong>nick Zalo phụ đóng vai Trợ lý CSKH</strong> (không dùng nick Zalo chính của chủ shop).
          </div>
        </VAlert>

        <!-- Lỗi nếu có -->
        <VAlert
          v-if="lastError"
          type="error"
          variant="tonal"
          density="compact"
          class="mb-4"
        >
          {{ lastError }}
        </VAlert>

        <!-- Khung ảnh QR khi đang chờ quét / vừa quét xong -->
        <div
          v-if="qrImage && isPollingState"
          class="d-flex flex-column align-center text-center py-3 mb-4 rounded border bg-var-theme-background"
        >
          <div class="pa-3 rounded bg-white border mb-3">
            <img
              :src="qrImage"
              alt="Mã QR đăng nhập Zalo Cá nhân"
              width="210"
              height="210"
              class="d-block"
            >
          </div>

          <div
            v-if="qrState === 'qr_scanned'"
            class="text-body-2 font-weight-medium text-warning mb-1"
          >
            Đã quét mã{{ scannedProfile?.display_name ? ` (${scannedProfile.display_name})` : '' }}! Hãy bấm <strong>Xác nhận đăng nhập</strong> trên điện thoại.
          </div>
          <div
            v-else
            class="text-body-2 text-medium-emphasis mb-1"
          >
            Mở ứng dụng <strong>Zalo</strong> trên điện thoại &rarr; Biểu tượng quét QR ở góc trên bên phải.
          </div>

          <div
            v-if="secondsLeft > 0"
            class="w-100 px-6 mt-2"
            style="max-width: 320px;"
          >
            <div class="d-flex justify-space-between text-caption text-medium-emphasis mb-1">
              <span>Tự động kiểm tra mỗi 2 giây</span>
              <span>Còn {{ secondsLeft }}s</span>
            </div>
            <VProgressLinear
              :model-value="countdownProgress"
              :color="secondsLeft <= 15 ? 'error' : 'primary'"
              height="6"
              rounded
            />
          </div>
        </div>

        <!-- Nút thao tác QR -->
        <div class="d-flex flex-wrap gap-2">
          <VBtn
            color="primary"
            :variant="isConnected ? 'tonal' : 'flat'"
            prepend-icon="tabler-qrcode"
            :loading="startingQr"
            :disabled="isBusy"
            @click="handleStartQr"
          >
            {{ qrImage ? 'Tạo lại mã QR' : (isConnected ? 'Quét lại mã QR khác' : 'Tạo mã QR đăng nhập') }}
          </VBtn>

          <VBtn
            v-if="channel?.has_qr_session && !isConnected"
            color="info"
            variant="tonal"
            prepend-icon="tabler-plug-connected"
            :loading="restoring"
            :disabled="isBusy"
            @click="handleRestoreSession"
          >
            Khôi phục phiên đã lưu
          </VBtn>

          <VBtn
            v-if="isConnected || isPollingState"
            color="error"
            variant="tonal"
            prepend-icon="tabler-plug-off"
            :loading="disconnecting"
            :disabled="isBusy"
            @click="handleDisconnectSession"
          >
            Ngắt kết nối
          </VBtn>
        </div>
      </VCardText>
    </VCard>
  </div>
</template>
