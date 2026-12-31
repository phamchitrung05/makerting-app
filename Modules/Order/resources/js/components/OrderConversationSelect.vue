<!--
  =====================================================================
  CHỨC NĂNG FILE: Ô chọn đoạn chat nhận tin báo của khách hàng (`OrderConversationSelect`).
  =====================================================================

  Gọi API `listCustomerConversations` khi đã có `customerId`, hiển thị danh sách
  đoạn chat (tên + tên kênh) cho phép chọn hoặc bỏ chọn (`clearable`).
  - Không tự động chọn sẵn bất kỳ đoạn chat nào.
  - Ẩn hoàn toàn nếu khách không có đoạn chat và cũng không có đoạn chat `current`.
  - Nếu đoạn chat hiện tại (`current`) không nằm trong danh sách của khách thì
  vẫn ghép vào danh sách để giữ nguyên hiển thị trong ô chọn.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - normalizeConversation(conv): chuẩn hóa cấu trúc item cho `AppSelect`.
  - fetchConversations(): gọi API lấy danh sách và hủy request cũ khi đổi khách.
  - mergedOptions: gộp `items` và `current` (không trùng ID).
  - shouldShow: quyết định có hiển thị ô chọn hay không.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : v-model (`conversation_id`), props `customerId`, `disabled`, `errorMessages`.
  - OUTPUT: Cập nhật `conversation_id` (number|null) trên form đơn hàng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { isAbortError } from '@/utils/api'
import { orderCustomerNoticeApi } from '../services/orderCustomerNoticeApi'

const props = defineProps({
  customerId: {
    type: [Number, String],
    default: null,
  },
  disabled: {
    type: Boolean,
    default: false,
  },
  errorMessages: {
    type: [String, Array],
    default: () => [],
  },
})

const modelValue = defineModel({
  type: [Number, String, null],
  default: null,
})

defineOptions({ name: 'OrderConversationSelect' })

const items = ref([])
const currentConv = ref(null)
const loading = shallowRef(false)

let fetchController = null
let requestSeq = 0

/**
 * =====================================================================
 * CHỨC NĂNG: Chuẩn hóa dữ liệu một đoạn chat để hiển thị trong `AppSelect`.
 * =====================================================================
 * INPUT : conv (Object|null).
 * OUTPUT: Object|null.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function normalizeConversation(conv) {
  if (!conv || conv.id === undefined || conv.id === null)
    return null

  const id = Number(conv.id)
  const label = String(conv.label || '').trim() || `Đoạn chat #${id}`
  const channelName = String(conv.channel_name || '').trim()

  return {
    ...conv,
    id: Number.isFinite(id) ? id : conv.id,
    label,
    channel_name: channelName,
    display_title: channelName ? `${label} — ${channelName}` : label,
  }
}

const mergedOptions = computed(() => {
  const byId = new Map()

  for (const raw of items.value) {
    const normalized = normalizeConversation(raw)
    if (normalized)
      byId.set(String(normalized.id), normalized)
  }

  const normalizedCurrent = normalizeConversation(currentConv.value)
  if (normalizedCurrent && !byId.has(String(normalizedCurrent.id)))
    byId.set(String(normalizedCurrent.id), normalizedCurrent)

  return Array.from(byId.values())
})

const normalizedModelValue = computed({
  get() {
    if (modelValue.value === null || modelValue.value === undefined || modelValue.value === '')
      return null

    const num = Number(modelValue.value)

    return Number.isFinite(num) ? num : modelValue.value
  },
  set(val) {
    if (val === null || val === undefined || val === '') {
      modelValue.value = null

      return
    }

    const num = Number(val)

    modelValue.value = Number.isFinite(num) ? num : val
  },
})

const hasErrorMessages = computed(() => {
  if (Array.isArray(props.errorMessages))
    return props.errorMessages.length > 0

  return Boolean(props.errorMessages)
})

const shouldShow = computed(() => Boolean(props.customerId) && (mergedOptions.value.length > 0 || hasErrorMessages.value))

/**
 * =====================================================================
 * CHỨC NĂNG: Hủy request tra cứu đoạn chat đang chạy dở.
 * =====================================================================
 * INPUT : Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Gọi `abort()` trên `AbortController` hiện tại.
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
 * CHỨC NĂNG: Gọi API lấy danh sách đoạn chat của khách hàng và đoạn chat đang gắn.
 * =====================================================================
 * INPUT : customerId (number|string), conversationId (number|string|null).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Cập nhật `items`, `currentConv` và cờ `loading`.
 * =====================================================================
 */
async function fetchConversations(customerId, conversationId) {
  if (!customerId) {
    abortPendingFetch()
    items.value = []
    currentConv.value = null
    loading.value = false

    return
  }

  abortPendingFetch()

  const controller = new AbortController()
  const seq = ++requestSeq

  fetchController = controller
  loading.value = true

  try {
    const res = await orderCustomerNoticeApi.listCustomerConversations(
      {
        customer_id: customerId,
        conversation_id: conversationId ?? null,
      },
      { signal: controller.signal },
    )

    if (controller.signal.aborted || seq !== requestSeq)
      return

    items.value = Array.isArray(res?.items) ? res.items : []
    currentConv.value = res?.current || null
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error) || seq !== requestSeq)
      return

    items.value = []
    currentConv.value = null
  } finally {
    if (seq === requestSeq) {
      loading.value = false
      if (fetchController === controller)
        fetchController = null
    }
  }
}

watch(
  () => props.customerId,
  nextCustomerId => {
    items.value = []
    currentConv.value = null
    fetchConversations(nextCustomerId, normalizedModelValue.value)
  },
  { immediate: true },
)

watch(
  () => normalizedModelValue.value,
  nextConvId => {
    if (!props.customerId || !nextConvId)
      return

    const exists = mergedOptions.value.some(opt => String(opt.id) === String(nextConvId))
    if (!exists && !loading.value)
      fetchConversations(props.customerId, nextConvId)
  },
)

onBeforeUnmount(() => {
  abortPendingFetch()
})
</script>

<template>
  <div v-if="shouldShow">
    <VLabel
      for="app-select-order-conversation-select"
      class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis"
    >
      Đoạn chat nhận tin báo (không bắt buộc)
    </VLabel>

    <AppSelect
      id="order-conversation-select"
      v-model="normalizedModelValue"
      placeholder="Chọn đoạn chat nhận tin báo"
      :items="mergedOptions"
      item-title="display_title"
      item-value="id"
      :loading="loading"
      clearable
      :disabled="props.disabled"
      :error-messages="props.errorMessages"
    >
      <template #item="{ props: itemProps, item }">
        <VListItem
          v-bind="itemProps"
          :title="item.raw.label"
          :subtitle="item.raw.channel_name || item.raw.platform || ''"
        />
      </template>
    </AppSelect>
  </div>
</template>
