<!--
  =====================================================================
  CHỨC NĂNG FILE: Bảng điều phối danh sách tin báo khách (`OrderCustomerNoticePanel`).
  =====================================================================

  Dùng chung cho hai màn hình:
  - Chế độ `orderId` (Xem nhanh đơn hàng): hiển thị toàn bộ tin báo của đơn,
  khi rỗng hiện câu trung tính "Đơn này chưa có tin báo khách.".
  - Chế độ `conversationId` (Màn hình chat OmniInbox): hiển thị gọn phía trên
  khung soạn tin, bấm mũi tên để thu gọn; không có tin hoặc lỗi 403 thì không hiển thị gì.

  Tự động tải khi ID hoặc `refreshKey` đổi, hủy request cũ khi đổi ID để không
  lẫn dữ liệu giữa các đoạn chat, tải lại sau mỗi thao tác kể cả khi lỗi 422.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - isPendingNotice(notice): xác định tin đang ở trạng thái chờ gửi/chờ xử lý.
  - isForbiddenError(error): kiểm tra lỗi HTTP 403 từ `$api`.
  - loadNotices(options): tải danh sách tin báo và hủy request trước đó nếu còn chạy.
  - handleSend(notice): gọi API gửi/gửi lại tin báo (không cần hộp xác nhận).
  - handleCancel(notice): gọi API hủy tin báo.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `orderId`, `conversationId`, `refreshKey`, `compact`.
  - OUTPUT: emit `'loaded'` kèm số tin chờ gửi.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import { orderCustomerNoticeApi } from '../services/orderCustomerNoticeApi'
import OrderCustomerNoticeCard from './OrderCustomerNoticeCard.vue'

const props = defineProps({
  orderId: {
    type: [Number, String],
    default: null,
  },
  conversationId: {
    type: [Number, String],
    default: null,
  },
  refreshKey: {
    type: [Number, String],
    default: 0,
  },
  compact: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['loaded'])

defineOptions({ name: 'OrderCustomerNoticePanel' })

const snackbar = useSnackbar()

const notices = ref([])
const loading = shallowRef(false)
const forbidden = shallowRef(false)
const loadError = shallowRef('')
const busyMap = ref({})
const collapsed = shallowRef(false)

let fetchController = null
let requestSeq = 0

const isOrderMode = computed(() => Boolean(props.orderId))
const isConversationMode = computed(() => !props.orderId && Boolean(props.conversationId))

const activeTargetKey = computed(() => {
  if (props.orderId)
    return `order:${props.orderId}`
  if (props.conversationId)
    return `conversation:${props.conversationId}`

  return ''
})

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra một tin báo có đang ở trạng thái chờ gửi/chờ xử lý hay không.
 * =====================================================================
 * INPUT : notice (Object|null).
 * OUTPUT: boolean.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function isPendingNotice(notice) {
  if (!notice)
    return false

  return Boolean(notice.can_send)
    || Boolean(notice.can_resend)
    || notice.status === 'scheduled'
}

const pendingCount = computed(() => notices.value.filter(isPendingNotice).length)

const shouldRenderPanel = computed(() => {
  if (!activeTargetKey.value)
    return false

  if (isConversationMode.value)
    return !forbidden.value && notices.value.length > 0

  return true
})

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra lỗi API trả về có phải mã 403 (không có quyền) hay không.
 * =====================================================================
 * INPUT : error (any).
 * OUTPUT: boolean.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function isForbiddenError(error) {
  const status = Number(error?.status ?? error?.statusCode ?? error?.response?.status ?? 0)

  return status === 403
}

/**
 * =====================================================================
 * CHỨC NĂNG: Hủy request tải danh sách đang chạy dở.
 * =====================================================================
 * INPUT : Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Gọi `abort()` trên `AbortController` hiện hành.
 * =====================================================================
 */
function abortPendingFetch() {
  if (fetchController) {
    fetchController.abort()
    fetchController = null
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đánh dấu trạng thái đang xử lý theo từng ID tin báo.
 * =====================================================================
 * INPUT : noticeId (number|string), active (boolean).
 * OUTPUT: void.
 * SIDE EFFECT: Cập nhật `busyMap`.
 * =====================================================================
 */
function setNoticeBusy(noticeId, active) {
  const next = { ...busyMap.value }
  if (active)
    next[noticeId] = true
  else
    delete next[noticeId]

  busyMap.value = next
}

/**
 * =====================================================================
 * CHỨC NĂNG: Tải danh sách tin báo khách theo `orderId` hoặc `conversationId`.
 * =====================================================================
 * INPUT : options ({ silent?: boolean }).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi API, cập nhật danh sách `notices` và emit `'loaded'`.
 * =====================================================================
 */
async function loadNotices({ silent = false } = {}) {
  if (!activeTargetKey.value) {
    notices.value = []
    forbidden.value = false
    loadError.value = ''
    emit('loaded', 0)

    return
  }

  abortPendingFetch()

  const controller = new AbortController()
  const seq = ++requestSeq

  fetchController = controller
  if (!silent)
    loading.value = true

  try {
    const res = isOrderMode.value
      ? await orderCustomerNoticeApi.listByOrder(props.orderId, { signal: controller.signal })
      : await orderCustomerNoticeApi.listByConversation(props.conversationId, { signal: controller.signal })

    if (controller.signal.aborted || seq !== requestSeq)
      return

    notices.value = Array.isArray(res?.items) ? res.items : []
    forbidden.value = false
    loadError.value = ''
    emit('loaded', pendingCount.value)
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error) || seq !== requestSeq)
      return

    if (isForbiddenError(error)) {
      forbidden.value = true
      notices.value = []
      loadError.value = isOrderMode.value
        ? (firstErrorMessage(error) || 'Bạn không có quyền xem tin báo khách.')
        : ''
      emit('loaded', 0)

      return
    }

    if (isOrderMode.value) {
      loadError.value = firstErrorMessage(error) || 'Không tải được danh sách tin báo khách.'
    } else if (!notices.value.length) {
      emit('loaded', 0)
    }
  } finally {
    if (seq === requestSeq) {
      loading.value = false
      if (fetchController === controller)
        fetchController = null
    }
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gửi hoặc gửi lại tin báo khách và tải lại danh sách sau thao tác.
 * =====================================================================
 * INPUT : notice (Object).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi POST `/send`, hiện thông báo kết quả/lỗi 422 và tải lại danh sách.
 * =====================================================================
 */
async function handleSend(notice) {
  if (!notice?.id || busyMap.value[notice.id])
    return

  const targetKeyAtStart = activeTargetKey.value
  const isResend = !notice.can_send && Boolean(notice.can_resend)

  setNoticeBusy(notice.id, true)
  try {
    await orderCustomerNoticeApi.send(notice.id)
    snackbar.success(isResend ? 'Đã gửi lại tin báo khách.' : 'Đã gửi tin báo khách.')
  } catch (error) {
    snackbar.error(firstErrorMessage(error) || 'Không thể gửi tin báo khách.')
  } finally {
    if (targetKeyAtStart === activeTargetKey.value)
      await loadNotices({ silent: true })

    setNoticeBusy(notice.id, false)
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Hủy tin báo khách và tải lại danh sách sau thao tác.
 * =====================================================================
 * INPUT : notice (Object).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi POST `/cancel`, hiện thông báo kết quả/lỗi 422 và tải lại danh sách.
 * =====================================================================
 */
async function handleCancel(notice) {
  if (!notice?.id || busyMap.value[notice.id])
    return

  const targetKeyAtStart = activeTargetKey.value

  setNoticeBusy(notice.id, true)
  try {
    await orderCustomerNoticeApi.cancel(notice.id)
    snackbar.success('Đã hủy tin báo khách.')
  } catch (error) {
    snackbar.error(firstErrorMessage(error) || 'Không thể hủy tin báo khách.')
  } finally {
    if (targetKeyAtStart === activeTargetKey.value)
      await loadNotices({ silent: true })

    setNoticeBusy(notice.id, false)
  }
}

watch(
  activeTargetKey,
  () => {
    abortPendingFetch()
    notices.value = []
    forbidden.value = false
    loadError.value = ''
    busyMap.value = {}
    collapsed.value = false
    emit('loaded', 0)

    if (activeTargetKey.value)
      loadNotices({ silent: false })
  },
  { immediate: true },
)

watch(
  () => props.refreshKey,
  (nextVal, prevVal) => {
    if (nextVal === prevVal || !activeTargetKey.value)
      return

    loadNotices({ silent: true })
  },
)

onBeforeUnmount(() => {
  abortPendingFetch()
})
</script>

<template>
  <div
    v-if="shouldRenderPanel"
    class="order-notice-panel"
    :class="{
      'order-notice-panel--compact pa-3': props.compact,
    }"
  >
    <!-- Tiêu đề gọn trong chế độ hội thoại -->
    <div
      v-if="isConversationMode"
      class="d-flex flex-wrap align-center justify-space-between gap-2"
      :class="{ 'mb-2': !collapsed }"
    >
      <div class="d-flex align-center gap-2 min-w-0">
        <VIcon
          icon="tabler-message-circle"
          size="16"
          color="primary"
          class="flex-shrink-0"
        />
        <span class="text-caption font-weight-semibold text-high-emphasis">
          Tin báo đơn hàng
        </span>
      </div>

      <div class="d-flex align-center gap-1">
        <VChip
          v-if="pendingCount > 0"
          size="x-small"
          color="warning"
          variant="tonal"
        >
          {{ pendingCount }} chờ gửi
        </VChip>

        <VBtn
          icon
          size="x-small"
          variant="text"
          color="secondary"
          :aria-label="collapsed ? 'Mở tin báo đơn hàng' : 'Thu gọn tin báo đơn hàng'"
          :aria-expanded="!collapsed"
          @click="collapsed = !collapsed"
        >
          <VIcon :icon="collapsed ? 'tabler-chevron-up' : 'tabler-chevron-down'" />
        </VBtn>
      </div>
    </div>

    <!-- Trạng thái đang tải ở chế độ đơn hàng -->
    <div
      v-if="isOrderMode && loading && !notices.length"
      class="d-flex align-center gap-2 py-2 text-body-2 text-medium-emphasis"
    >
      <VProgressCircular
        indeterminate
        size="18"
        width="2"
        color="primary"
      />
      <span>Đang tải tin báo khách...</span>
    </div>

    <!-- Trạng thái lỗi tải ở chế độ đơn hàng -->
    <VAlert
      v-else-if="isOrderMode && loadError && !notices.length"
      type="error"
      variant="tonal"
      density="compact"
    >
      <div class="d-flex flex-wrap align-center justify-space-between gap-2">
        <span>{{ loadError }}</span>
        <VBtn
          v-if="!forbidden"
          size="x-small"
          variant="tonal"
          color="error"
          prepend-icon="tabler-refresh"
          @click="loadNotices({ silent: false })"
        >
          Thử lại
        </VBtn>
      </div>
    </VAlert>

    <!-- Trạng thái rỗng ở chế độ đơn hàng (trung tính, không hiện cảnh báo) -->
    <div
      v-else-if="isOrderMode && !notices.length"
      class="text-body-2 text-medium-emphasis py-2"
    >
      Đơn này chưa có tin báo khách.
    </div>

    <!-- Danh sách thẻ tin báo -->
    <div
      v-else-if="!collapsed"
      class="d-flex flex-column"
      :class="props.compact ? 'gap-2' : 'gap-3'"
    >
      <OrderCustomerNoticeCard
        v-for="notice in notices"
        :key="notice.id"
        :notice="notice"
        :busy="Boolean(busyMap[notice.id])"
        :compact="props.compact"
        @send="handleSend"
        @cancel="handleCancel"
      />
    </div>
  </div>
</template>

<style scoped lang="scss">
.order-notice-panel {
  min-inline-size: 0;
}

.order-notice-panel--compact {
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
