<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại Xem nhanh chi tiết đơn hàng (`OrderQuickViewDialog`).
  =====================================================================

  Hiển thị tổng quan đơn hàng dạng 2 tầng + 7 tab chi tiết mà không cần rời
  màn danh sách đơn hàng:
  - Header: Mã đơn, badge trạng thái, ngày tạo/cập nhật, nút In & Sao chép.
  - Khối trên: Tiến trình xử lý 3 bước (kèm hiệu ứng phát sáng theo công đoạn)
  và thẻ tóm tắt Giao hàng & Thanh toán.
  - 7 Tab: Thông tin chung (3 cột Khách hàng / Đơn hàng / Tổng tiền), Sản phẩm,
  Thanh toán, Giao hàng, Lịch sử, Ghi chú, Tệp đính kèm.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen`, prop `order`.
  - OUTPUT: Cập nhật xem tức thì từ dữ liệu row và tự nạp chi tiết đầy đủ từ API.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { orderApi } from '../../services/orderApi'
import {
  buildOrderCopyText,
  buildOrderTimelineEvents,
  formatCompactMoney,
  getCustomerInitials,
  printOrderSummary,
  resolveShippingMethodLabel,
} from '../../utils/orderQuickViewHelpers'

const props = defineProps({
  order: { type: Object, default: null },
})

defineOptions({ name: 'OrderQuickViewDialog' })

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const { formatDate, formatDateTime } = useSiteDateFormat()

const activeTab = shallowRef('general')
const detailOrder = ref(null)
const payments = ref([])
const shipments = ref([])
const loadingExtra = shallowRef(false)
let activeController = null

const PRODUCTION_STEPS = [
  {
    key: 'pending',
    label: 'Đơn mới',
    rgb: '255, 159, 67',
    prevRgb: '255, 159, 67',
    textClass: 'text-warning font-weight-semibold',
  },
  {
    key: 'processing',
    label: 'Đang xử lý',
    rgb: '59, 130, 246',
    prevRgb: '255, 159, 67',
    textClass: 'order-qv-step__label--blue font-weight-semibold',
  },
  {
    key: 'completed',
    label: 'Hoàn thành',
    rgb: '40, 199, 111',
    prevRgb: '59, 130, 246',
    textClass: 'text-success font-weight-semibold',
  },
]

function abortPendingRequests() {
  if (activeController) {
    activeController.abort()
    activeController = null
  }
}

onBeforeUnmount(abortPendingRequests)

async function loadFullDetails(targetOrder) {
  if (!targetOrder?.id)
    return

  abortPendingRequests()

  const controller = new AbortController()

  activeController = controller
  loadingExtra.value = true

  try {
    const [orderRes, paymentRes, shipmentRes] = await Promise.allSettled([
      orderApi.show(targetOrder.id, { signal: controller.signal }),
      orderApi.listOrderPayments(targetOrder.id, { signal: controller.signal }),
      orderApi.listOrderShipments(targetOrder.id, { signal: controller.signal }),
    ])

    if (controller.signal.aborted)
      return

    if (orderRes.status === 'fulfilled' && orderRes.value)
      detailOrder.value = orderRes.value

    if (paymentRes.status === 'fulfilled')
      payments.value = Array.isArray(paymentRes.value?.items) ? paymentRes.value.items : []

    if (shipmentRes.status === 'fulfilled')
      shipments.value = Array.isArray(shipmentRes.value?.items) ? shipmentRes.value.items : []
  } finally {
    if (activeController === controller) {
      loadingExtra.value = false
      activeController = null
    }
  }
}

watch(
  () => [isOpen.value, props.order],
  ([open, nextOrder]) => {
    if (!open) {
      abortPendingRequests()

      return
    }

    activeTab.value = 'general'
    detailOrder.value = nextOrder ? { ...nextOrder } : null
    payments.value = []
    shipments.value = []
    loadFullDetails(nextOrder)
  },
  { immediate: true },
)

const activeOrder = computed(() => detailOrder.value || props.order)
const isCompleted = computed(() => activeOrder.value?.status === 'completed')
const isCancelled = computed(() => activeOrder.value?.status === 'cancelled')
const isConsignment = computed(() => activeOrder.value?.order_type === 'consignment')
const isDelivered = computed(() => activeOrder.value?.delivery_status === 'delivered')
const isPaid = computed(() => activeOrder.value?.payment_status === 'paid')
const items = computed(() => (Array.isArray(activeOrder.value?.items) ? activeOrder.value.items : []))
const attachments = computed(() => (Array.isArray(activeOrder.value?.attachments) ? activeOrder.value.attachments : []))

const currentStepIndex = computed(() => {
  const st = activeOrder.value?.status
  if (st === 'completed')
    return 2
  if (st === 'processing')
    return 1
  if (st === 'pending')
    return 0

  return -1
})

const customerInfo = computed(() => {
  const ord = activeOrder.value
  const cust = ord?.customer || {}

  return {
    name: cust.name || ord?.customer_name || 'Khách lẻ',
    phone: cust.phone || ord?.customer_phone || 'Chưa có số điện thoại',
    address: cust.address || ord?.customer_address || 'Chưa có địa chỉ',
    isActive: cust.is_active !== false,
  }
})

const deliveryTextClass = computed(() => {
  const color = activeOrder.value?.delivery_status_color || 'warning'
  if (color === 'secondary')
    return 'text-warning font-weight-semibold'

  return `text-${color} font-weight-semibold`
})

const paymentTextClass = computed(() => {
  const st = activeOrder.value?.payment_status
  if (st === 'paid')
    return 'text-success font-weight-semibold'
  if (st === 'partial')
    return 'text-warning font-weight-semibold'

  return 'text-error font-weight-semibold'
})

const timelineEvents = computed(() => buildOrderTimelineEvents(activeOrder.value, payments.value, shipments.value))

/**
 * CHỨC NĂNG: Trả về mô tả trạng thái phụ dưới từng bước stepper (`Đang thực hiện`, `Đã hoàn thành`, `Chưa thực hiện`).
 */
function stepSubLabel(idx) {
  if (isCancelled.value)
    return 'Đã hủy'
  if (currentStepIndex.value > idx || (idx === 2 && isCompleted.value))
    return 'Đã hoàn thành'
  if (currentStepIndex.value === idx)
    return 'Đang thực hiện'

  return 'Chưa thực hiện'
}

/**
 * CHỨC NĂNG: Sao chép thông tin tóm tắt đơn hàng vào clipboard.
 */
async function handleCopy() {
  const text = buildOrderCopyText(activeOrder.value, formatDateTime)
  if (!text)
    return

  try {
    await navigator.clipboard.writeText(text)
    snackbar.success(`Đã sao chép thông tin đơn #${activeOrder.value.order_code}`)
  } catch {
    snackbar.error('Không thể truy cập bộ nhớ tạm trình duyệt.')
  }
}

/**
 * CHỨC NĂNG: Mở cửa sổ in phiếu đơn hàng.
 */
function handlePrint() {
  const ok = printOrderSummary(activeOrder.value, formatDateTime)
  if (!ok)
    snackbar.error('Trình duyệt đang chặn cửa sổ bật lên để in.')
}

/**
 * CHỨC NĂNG: Định dạng dung lượng tệp dễ đọc (KB / MB).
 */
function formatFileSize(bytes) {
  const num = Number(bytes || 0)
  if (!num)
    return ''
  if (num < 1024)
    return `${num} B`
  if (num < 1024 * 1024)
    return `${(num / 1024).toFixed(1)} KB`

  return `${(num / (1024 * 1024)).toFixed(1)} MB`
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    width="min(1320px, 94vw)"
    max-width="1320"
    height="min(760px, 88dvh)"
    max-height="88dvh"
  >
    <AppDialogLayout
      :body-scroll="false"
      close-label="Đóng xem nhanh đơn hàng"
      height="100%"
      hide-footer
      @close="isOpen = false"
    >
      <template #header>
        <div
          v-if="activeOrder"
          class="order-qv-header d-flex flex-wrap justify-space-between align-center gap-3 px-6 py-4"
        >
          <div>
            <div class="d-flex align-center flex-wrap gap-2">
              <span class="text-h6 font-weight-bold text-high-emphasis">
                Chi tiết đơn hàng #{{ activeOrder.order_code }}
              </span>
              <VChip
                :color="activeOrder.status_color || 'primary'"
                variant="flat"
                size="small"
                class="font-weight-semibold"
              >
                <span class="me-1">•</span>
                {{ activeOrder.status_label }}
              </VChip>
              <VChip
                v-if="isConsignment"
                color="primary"
                variant="tonal"
                size="small"
                label
              >
                {{ activeOrder.order_type_label }}
              </VChip>
            </div>
            <div class="text-body-2 text-medium-emphasis mt-1">
              Tạo ngày {{ formatDate(activeOrder.created_at) || '-' }} • Cập nhật lần cuối {{ formatDate(activeOrder.updated_at) || '-' }}
            </div>
          </div>

          <div class="d-flex align-center gap-2 flex-wrap">
            <VBtn
              variant="tonal"
              color="primary"
              size="small"
              prepend-icon="tabler-printer"
              @click="handlePrint"
            >
              In đơn hàng
            </VBtn>
            <VBtn
              variant="tonal"
              color="info"
              size="small"
              prepend-icon="tabler-copy"
              @click="handleCopy"
            >
              Sao chép
            </VBtn>
          </div>
        </div>
      </template>

      <VCardText
        v-if="activeOrder"
        class="order-qv-body pa-6"
      >
        <!-- Khối trên: Tiến trình xử lý & Tóm tắt giao hàng / thanh toán -->
        <VRow class="mb-5 flex-grow-0 flex-shrink-0">
          <VCol
            cols="12"
            md="7"
          >
            <div class="order-qv-box order-qv-card--primary pa-5 rounded-lg h-100">
              <div class="d-flex justify-space-between align-center gap-2 mb-4">
                <div class="d-flex align-center gap-2">
                  <VAvatar
                    color="primary"
                    variant="tonal"
                    size="30"
                    rounded="md"
                  >
                    <VIcon
                      icon="tabler-list-check"
                      size="18"
                    />
                  </VAvatar>
                  <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
                    Tiến trình xử lý đơn hàng
                  </span>
                </div>

                <VChip
                  v-if="isCancelled"
                  color="error"
                  variant="tonal"
                  size="small"
                  label
                >
                  Đã hủy
                </VChip>
                <VChip
                  v-else-if="isConsignment && isCompleted"
                  color="primary"
                  variant="tonal"
                  size="small"
                  label
                >
                  Đã nhập kho ký gửi
                </VChip>
              </div>

              <div class="order-qv-stepper">
                <div
                  v-for="(step, idx) in PRODUCTION_STEPS"
                  :key="step.key"
                  class="order-qv-step"
                  :style="{
                    '--qv-orb-rgb': step.rgb,
                    '--qv-prev-rgb': step.prevRgb,
                  }"
                >
                  <div
                    v-if="idx > 0"
                    class="order-qv-step__line"
                    :class="{ 'order-qv-step__line--lit': currentStepIndex >= idx }"
                  />

                  <div class="order-qv-step__node">
                    <div
                      class="order-qv-step__circle"
                      :class="{
                        'order-qv-step__circle--lit': currentStepIndex >= idx,
                        'order-qv-step__circle--pulse': (currentStepIndex === idx && !isCompleted) || (idx === 2 && isCompleted),
                      }"
                    >
                      <VIcon
                        v-if="currentStepIndex >= idx"
                        icon="tabler-check"
                        size="16"
                      />
                      <span
                        v-else
                        class="order-qv-step__dot"
                      />
                    </div>
                    <div
                      class="text-body-2 mt-2 text-center"
                      :class="currentStepIndex >= idx ? step.textClass : 'text-medium-emphasis font-weight-medium'"
                    >
                      {{ step.label }}
                    </div>
                    <div class="text-caption text-disabled text-center">
                      {{ stepSubLabel(idx) }}
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </VCol>

          <VCol
            cols="12"
            md="5"
          >
            <div class="order-qv-delivery-box pa-5 rounded-lg h-100 d-flex flex-column justify-space-between">
              <div class="d-flex align-center gap-2 mb-3">
                <VAvatar
                  color="success"
                  variant="tonal"
                  size="30"
                  rounded="md"
                >
                  <VIcon
                    icon="tabler-wallet"
                    size="18"
                  />
                </VAvatar>
                <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
                  Giao hàng và thanh toán
                </span>
              </div>

              <VRow class="align-center my-auto">
                <VCol cols="6">
                  <div class="d-flex align-center gap-3">
                    <div
                      class="order-qv-status-orb"
                      :class="{ 'order-qv-status-orb--lit': isDelivered }"
                      style="--qv-orb-rgb: 0, 186, 209;"
                    >
                      <VAvatar
                        :color="isDelivered ? 'info' : 'secondary'"
                        :variant="isDelivered ? 'flat' : 'tonal'"
                        size="44"
                      >
                        <VIcon
                          icon="tabler-truck"
                          size="22"
                        />
                      </VAvatar>
                    </div>
                    <div>
                      <div class="text-body-1 font-weight-semibold text-high-emphasis">
                        Giao hàng
                      </div>
                      <div
                        class="text-body-2 font-weight-medium"
                        :class="isDelivered ? 'text-info font-weight-semibold' : deliveryTextClass"
                      >
                        {{ activeOrder.delivery_status_label || 'Chưa giao' }}
                      </div>
                    </div>
                  </div>
                </VCol>

                <VCol cols="6">
                  <div class="d-flex align-center gap-3">
                    <div
                      class="order-qv-status-orb"
                      :class="{ 'order-qv-status-orb--lit': isPaid }"
                      style="--qv-orb-rgb: 115, 103, 240;"
                    >
                      <VAvatar
                        :color="isPaid ? 'primary' : (activeOrder.payment_status === 'partial' ? 'warning' : 'error')"
                        :variant="isPaid ? 'flat' : 'tonal'"
                        size="44"
                      >
                        <VIcon
                          icon="tabler-credit-card"
                          size="22"
                        />
                      </VAvatar>
                    </div>
                    <div>
                      <div class="text-body-1 font-weight-semibold text-high-emphasis">
                        Thanh toán
                      </div>
                      <div
                        class="text-body-2 font-weight-medium"
                        :class="isPaid ? 'text-primary font-weight-semibold' : paymentTextClass"
                      >
                        {{ activeOrder.payment_status_label || 'Chưa thanh toán' }}
                      </div>
                    </div>
                  </div>
                </VCol>
              </VRow>
            </div>
          </VCol>
        </VRow>

        <!-- Thanh Tab điều hướng chi tiết -->
        <VTabs
          v-model="activeTab"
          color="primary"
          class="order-qv-tabs mb-5 flex-shrink-0"
        >
          <VTab value="general">
            <VIcon
              icon="tabler-layout-grid"
              size="17"
              class="me-2"
            />
            Thông tin chung
          </VTab>
          <VTab value="items">
            <VIcon
              icon="tabler-package"
              size="17"
              class="me-2"
            />
            Sản phẩm
            <VChip
              size="x-small"
              color="primary"
              variant="tonal"
              class="ms-2"
            >
              {{ items.length }}
            </VChip>
          </VTab>
          <VTab value="payments">
            <VIcon
              icon="tabler-cash"
              size="17"
              class="me-2"
            />
            Thanh toán
            <VChip
              size="x-small"
              color="success"
              variant="tonal"
              class="ms-2"
            >
              {{ payments.length }}
            </VChip>
          </VTab>
          <VTab value="shipments">
            <VIcon
              icon="tabler-truck-delivery"
              size="17"
              class="me-2"
            />
            Giao hàng
            <VChip
              v-if="shipments.length"
              size="x-small"
              color="info"
              variant="tonal"
              class="ms-2"
            >
              {{ shipments.length }}
            </VChip>
          </VTab>
          <VTab value="history">
            <VIcon
              icon="tabler-history"
              size="17"
              class="me-2"
            />
            Lịch sử
          </VTab>
          <VTab value="notes">
            <VIcon
              icon="tabler-notes"
              size="17"
              class="me-2"
            />
            Ghi chú
          </VTab>
          <VTab value="attachments">
            <VIcon
              icon="tabler-paperclip"
              size="17"
              class="me-2"
            />
            Tệp đính kèm
            <VChip
              size="x-small"
              color="warning"
              variant="tonal"
              class="ms-2"
            >
              {{ attachments.length }}
            </VChip>
          </VTab>
        </VTabs>

        <VWindow
          v-model="activeTab"
          class="disable-tab-transition order-qv-window"
        >
          <!-- Tab 1: Thông tin chung -->
          <VWindowItem value="general">
            <VRow>
              <!-- Card 1: Thông tin khách hàng -->
              <VCol
                cols="12"
                md="4"
              >
                <div class="order-qv-box order-qv-card--primary pa-5 rounded-lg h-100">
                  <div class="d-flex align-center gap-2 mb-4">
                    <VAvatar
                      color="primary"
                      variant="tonal"
                      size="30"
                      rounded="md"
                    >
                      <VIcon
                        icon="tabler-user"
                        size="17"
                      />
                    </VAvatar>
                    <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
                      Thông tin khách hàng
                    </span>
                  </div>

                  <div class="d-flex align-center gap-3 mb-4">
                    <VAvatar
                      color="primary"
                      variant="tonal"
                      size="46"
                    >
                      <span class="font-weight-bold text-body-1">
                        {{ getCustomerInitials(customerInfo.name) }}
                      </span>
                    </VAvatar>
                    <div>
                      <div class="text-body-1 font-weight-semibold text-high-emphasis">
                        {{ customerInfo.name }}
                      </div>
                      <VChip
                        :color="customerInfo.isActive ? 'success' : 'secondary'"
                        variant="tonal"
                        size="x-small"
                        label
                        class="mt-1"
                      >
                        {{ customerInfo.isActive ? 'Đang hoạt động' : 'Ngừng hoạt động' }}
                      </VChip>
                    </div>
                  </div>

                  <div class="d-flex align-center gap-2 text-body-2 text-medium-emphasis mb-3">
                    <VAvatar
                      color="primary"
                      variant="tonal"
                      size="24"
                      rounded="sm"
                    >
                      <VIcon
                        icon="tabler-phone"
                        size="14"
                      />
                    </VAvatar>
                    <span class="font-weight-medium text-high-emphasis">{{ customerInfo.phone }}</span>
                  </div>
                  <div class="d-flex align-start gap-2 text-body-2 text-medium-emphasis">
                    <VAvatar
                      color="info"
                      variant="tonal"
                      size="24"
                      rounded="sm"
                      class="flex-shrink-0"
                    >
                      <VIcon
                        icon="tabler-map-pin"
                        size="14"
                      />
                    </VAvatar>
                    <span>{{ customerInfo.address }}</span>
                  </div>
                </div>
              </VCol>

              <!-- Card 2: Thông tin đơn hàng -->
              <VCol
                cols="12"
                md="4"
              >
                <div class="order-qv-box order-qv-card--info pa-5 rounded-lg h-100">
                  <div class="d-flex align-center gap-2 mb-4">
                    <VAvatar
                      color="info"
                      variant="tonal"
                      size="30"
                      rounded="md"
                    >
                      <VIcon
                        icon="tabler-file-description"
                        size="17"
                      />
                    </VAvatar>
                    <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
                      Thông tin đơn hàng
                    </span>
                  </div>

                  <div class="order-qv-kv-list text-body-2">
                    <div class="order-qv-kv">
                      <span class="text-medium-emphasis">Mã đơn hàng</span>
                      <span class="font-weight-bold text-primary">#{{ activeOrder.order_code }}</span>
                    </div>
                    <div class="order-qv-kv">
                      <span class="text-medium-emphasis">Ngày tạo</span>
                      <span class="font-weight-semibold text-high-emphasis">{{ formatDateTime(activeOrder.created_at) || '-' }}</span>
                    </div>
                    <div class="order-qv-kv">
                      <span class="text-medium-emphasis">Trạng thái</span>
                      <VChip
                        :color="activeOrder.status_color || 'primary'"
                        variant="tonal"
                        size="x-small"
                        label
                      >
                        {{ activeOrder.status_label }}
                      </VChip>
                    </div>
                    <div class="order-qv-kv">
                      <span class="text-medium-emphasis">Giao hàng</span>
                      <VChip
                        :color="activeOrder.delivery_status === 'delivered' ? 'success' : (activeOrder.delivery_status_color === 'secondary' ? 'warning' : (activeOrder.delivery_status_color || 'warning'))"
                        variant="tonal"
                        size="x-small"
                        label
                      >
                        {{ activeOrder.delivery_status_label || 'Chưa giao' }}
                      </VChip>
                    </div>
                    <div class="order-qv-kv">
                      <span class="text-medium-emphasis">Thanh toán</span>
                      <VChip
                        :color="activeOrder.payment_status === 'paid' ? 'success' : (activeOrder.payment_status === 'partial' ? 'warning' : 'error')"
                        variant="tonal"
                        size="x-small"
                        label
                      >
                        {{ activeOrder.payment_status_label }}
                      </VChip>
                    </div>
                  </div>
                </div>
              </VCol>

              <!-- Card 3: Tổng tiền -->
              <VCol
                cols="12"
                md="4"
              >
                <div class="order-qv-box order-qv-card--warning pa-5 rounded-lg h-100 d-flex flex-column justify-space-between">
                  <div>
                    <div class="d-flex align-center gap-2 mb-4">
                      <VAvatar
                        color="warning"
                        variant="tonal"
                        size="30"
                        rounded="md"
                      >
                        <VIcon
                          icon="tabler-coin"
                          size="17"
                        />
                      </VAvatar>
                      <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
                        Tổng tiền
                      </span>
                    </div>

                    <div class="order-qv-kv-list text-body-2">
                      <div class="order-qv-kv">
                        <span class="text-medium-emphasis">Tiền sản phẩm</span>
                        <span class="font-weight-semibold text-high-emphasis">{{ formatCompactMoney(activeOrder.subtotal) }}</span>
                      </div>
                      <div class="order-qv-kv">
                        <span class="text-medium-emphasis">Tiền dịch vụ</span>
                        <span class="font-weight-semibold text-info">{{ formatCompactMoney(activeOrder.service_fee) }}</span>
                      </div>
                      <div class="order-qv-kv">
                        <span class="text-medium-emphasis">Giảm giá</span>
                        <span
                          class="font-weight-semibold"
                          :class="Number(activeOrder.discount_amount || 0) > 0 ? 'text-success' : 'text-high-emphasis'"
                        >
                          {{ formatCompactMoney(activeOrder.discount_amount) }}
                        </span>
                      </div>
                      <div class="order-qv-kv">
                        <span class="text-medium-emphasis">Phí vận chuyển</span>
                        <span class="font-weight-semibold text-high-emphasis">{{ formatCompactMoney(activeOrder.shipping_fee) }}</span>
                      </div>
                    </div>
                  </div>

                  <div>
                    <VDivider class="my-3" />
                    <div class="order-qv-total-pill d-flex justify-space-between align-center pa-3 rounded-lg">
                      <span class="text-body-1 font-weight-bold text-high-emphasis">Tổng cộng</span>
                      <span class="text-h6 font-weight-bold text-primary">{{ formatCompactMoney(activeOrder.total_amount) }}</span>
                    </div>
                  </div>
                </div>
              </VCol>
            </VRow>
          </VWindowItem>

          <!-- Tab 2: Sản phẩm -->
          <VWindowItem value="items">
            <div class="order-qv-box rounded-lg overflow-hidden">
              <VTable density="comfortable">
                <thead>
                  <tr>
                    <th>#</th>
                    <th>Sản phẩm / Quy cách</th>
                    <th>SKU</th>
                    <th class="text-end">
                      Số lượng
                    </th>
                    <th class="text-end">
                      Đơn giá
                    </th>
                    <th class="text-end">
                      Thành tiền
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="(item, idx) in items"
                    :key="item.id || idx"
                  >
                    <td>{{ idx + 1 }}</td>
                    <td>
                      <div class="font-weight-medium text-high-emphasis">
                        {{ item.product_name }}
                      </div>
                      <div
                        v-if="item.variant_name"
                        class="text-caption text-medium-emphasis"
                      >
                        Biến thể: {{ item.variant_name }}
                      </div>
                      <div
                        v-if="item.service_name"
                        class="text-caption text-info"
                      >
                        Dịch vụ: {{ item.service_name }} ({{ formatCompactMoney(item.service_unit_price) }} × {{ item.quantity }})
                      </div>
                      <div
                        v-if="item.specifications_note"
                        class="text-caption text-primary"
                      >
                        Quy cách: {{ item.specifications_note }}
                      </div>
                    </td>
                    <td class="text-caption">
                      {{ item.sku || '-' }}
                    </td>
                    <td class="text-end">
                      {{ item.quantity }} {{ item.unit || 'cái' }}
                    </td>
                    <td class="text-end">
                      {{ formatCompactMoney(item.unit_price) }}
                    </td>
                    <td class="text-end font-weight-semibold">
                      {{ formatCompactMoney(item.line_total) }}
                    </td>
                  </tr>
                  <tr v-if="!items.length">
                    <td
                      colspan="6"
                      class="text-center py-6 text-medium-emphasis"
                    >
                      Chưa có sản phẩm trong đơn hàng.
                    </td>
                  </tr>
                </tbody>
              </VTable>
            </div>
          </VWindowItem>

          <!-- Tab 3: Thanh toán -->
          <VWindowItem value="payments">
            <div class="d-flex flex-wrap gap-4 mb-4">
              <div class="order-qv-box px-4 py-3 rounded-lg flex-grow-1">
                <div class="text-caption text-medium-emphasis">
                  Tổng tiền đơn
                </div>
                <div class="text-subtitle-1 font-weight-bold text-high-emphasis">
                  {{ formatCompactMoney(activeOrder.total_amount) }}
                </div>
              </div>
              <div class="order-qv-box px-4 py-3 rounded-lg flex-grow-1">
                <div class="text-caption text-medium-emphasis">
                  Đã thanh toán
                </div>
                <div class="text-subtitle-1 font-weight-bold text-success">
                  {{ formatCompactMoney(activeOrder.paid_amount) }}
                </div>
              </div>
              <div class="order-qv-box px-4 py-3 rounded-lg flex-grow-1">
                <div class="text-caption text-medium-emphasis">
                  Còn lại
                </div>
                <div class="text-subtitle-1 font-weight-bold text-error">
                  {{ formatCompactMoney(activeOrder.remaining_amount) }}
                </div>
              </div>
            </div>

            <div class="order-qv-box rounded-lg overflow-hidden">
              <VProgressLinear
                v-if="loadingExtra"
                indeterminate
                height="2"
                color="primary"
              />
              <VTable density="comfortable">
                <thead>
                  <tr>
                    <th>Mã giao dịch</th>
                    <th>Loại</th>
                    <th>Phương thức</th>
                    <th>Trạng thái</th>
                    <th class="text-end">
                      Số tiền
                    </th>
                    <th>Thời gian</th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="p in payments"
                    :key="p.id"
                  >
                    <td class="font-weight-semibold">
                      {{ p.payment_code }}
                    </td>
                    <td>
                      <VChip
                        :color="p.transaction_type_color || 'primary'"
                        variant="tonal"
                        size="x-small"
                        label
                      >
                        {{ p.transaction_type_label }}
                      </VChip>
                    </td>
                    <td>{{ p.method_label }}</td>
                    <td>
                      <VChip
                        :color="p.status_color || 'secondary'"
                        variant="tonal"
                        size="x-small"
                        label
                      >
                        {{ p.status_label }}
                      </VChip>
                    </td>
                    <td class="text-end font-weight-semibold">
                      {{ formatCompactMoney(p.amount) }}
                    </td>
                    <td class="text-caption">
                      {{ formatDateTime(p.paid_at || p.created_at) }}
                    </td>
                  </tr>
                  <tr v-if="!payments.length">
                    <td
                      colspan="6"
                      class="text-center py-6 text-medium-emphasis"
                    >
                      Chưa phát sinh giao dịch thanh toán cho đơn hàng này.
                    </td>
                  </tr>
                </tbody>
              </VTable>
            </div>
          </VWindowItem>

          <!-- Tab 4: Giao hàng -->
          <VWindowItem value="shipments">
            <div class="order-qv-box pa-4 rounded-lg mb-4">
              <VRow class="text-body-2">
                <VCol
                  cols="12"
                  sm="3"
                >
                  <div class="text-caption text-medium-emphasis">
                    Phương thức vận chuyển
                  </div>
                  <div class="font-weight-semibold text-high-emphasis">
                    {{ activeOrder.shipping_method_name || resolveShippingMethodLabel(activeOrder.shipping_method) }}
                  </div>
                </VCol>
                <VCol
                  cols="12"
                  sm="3"
                >
                  <div class="text-caption text-medium-emphasis">
                    Tài xế / Nhà xe
                  </div>
                  <div class="font-weight-semibold text-high-emphasis">
                    {{ activeOrder.driver_name || 'Chưa gán tài xế' }}
                  </div>
                  <div
                    v-if="activeOrder.driver_phone"
                    class="text-caption text-medium-emphasis"
                  >
                    {{ activeOrder.driver_phone }}
                  </div>
                </VCol>
                <VCol
                  cols="12"
                  sm="3"
                >
                  <div class="text-caption text-medium-emphasis">
                    Ngày dự kiến giao
                  </div>
                  <div class="font-weight-semibold text-high-emphasis">
                    {{ formatDate(activeOrder.expected_delivery_at) || 'Chưa hẹn ngày' }}
                  </div>
                </VCol>
                <VCol
                  cols="12"
                  sm="3"
                >
                  <div class="text-caption text-medium-emphasis">
                    Mã vận đơn / Theo dõi
                  </div>
                  <div class="font-weight-semibold text-high-emphasis">
                    {{ activeOrder.shipping_tracking_code || 'Chưa có mã vận đơn' }}
                  </div>
                </VCol>
              </VRow>
            </div>

            <div class="order-qv-box rounded-lg overflow-hidden">
              <VProgressLinear
                v-if="loadingExtra"
                indeterminate
                height="2"
                color="primary"
              />
              <VTable density="comfortable">
                <thead>
                  <tr>
                    <th>Mã phiếu giao</th>
                    <th>Loại giao</th>
                    <th>Vận chuyển</th>
                    <th class="text-end">
                      Tổng SL
                    </th>
                    <th>Trạng thái</th>
                    <th>Ngày tạo</th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="s in shipments"
                    :key="s.id"
                  >
                    <td class="font-weight-semibold">
                      {{ s.shipment_code }}
                    </td>
                    <td>
                      <VChip
                        :color="s.shipment_type_color || 'primary'"
                        variant="tonal"
                        size="x-small"
                        label
                      >
                        {{ s.shipment_type_label }}
                      </VChip>
                    </td>
                    <td>
                      <div class="font-weight-medium">
                        {{ s.shipping_method_label }}
                      </div>
                      <div
                        v-if="s.driver_name || s.driver_phone"
                        class="text-caption text-medium-emphasis"
                      >
                        {{ [s.driver_name, s.driver_phone].filter(Boolean).join(' • ') }}
                      </div>
                    </td>
                    <td class="text-end">
                      {{ s.total_quantity }}
                    </td>
                    <td>
                      <VChip
                        :color="s.status_color || 'secondary'"
                        variant="tonal"
                        size="x-small"
                        label
                      >
                        {{ s.status_label }}
                      </VChip>
                    </td>
                    <td class="text-caption">
                      {{ formatDateTime(s.delivered_at || s.dispatched_at || s.created_at) }}
                    </td>
                  </tr>
                  <tr v-if="!shipments.length">
                    <td
                      colspan="6"
                      class="text-center py-6 text-medium-emphasis"
                    >
                      {{ isConsignment ? 'Đơn ký gửi xuất kho theo từng đợt trong module Giao hàng / Kho ký gửi.' : 'Chưa có phiếu giao hàng nào được tạo.' }}
                    </td>
                  </tr>
                </tbody>
              </VTable>
            </div>
          </VWindowItem>

          <!-- Tab 5: Lịch sử -->
          <VWindowItem value="history">
            <div class="order-qv-box pa-4 rounded-lg">
              <VTimeline
                v-if="timelineEvents.length"
                side="end"
                density="compact"
                align="start"
              >
                <VTimelineItem
                  v-for="ev in timelineEvents"
                  :key="ev.id"
                  :dot-color="ev.color"
                  size="small"
                >
                  <div class="d-flex justify-space-between align-start flex-wrap gap-2">
                    <div>
                      <div class="font-weight-semibold text-high-emphasis">
                        {{ ev.title }}
                      </div>
                      <div class="text-body-2 text-medium-emphasis">
                        {{ ev.description }}
                      </div>
                    </div>
                    <span class="text-caption text-disabled">
                      {{ formatDateTime(ev.timestamp) }}
                    </span>
                  </div>
                </VTimelineItem>
              </VTimeline>
              <div
                v-else
                class="text-center py-6 text-medium-emphasis"
              >
                Chưa có nhật ký thay đổi cho đơn hàng này.
              </div>
            </div>
          </VWindowItem>

          <!-- Tab 6: Ghi chú -->
          <VWindowItem value="notes">
            <VRow>
              <VCol
                cols="12"
                md="6"
              >
                <div class="order-qv-box pa-4 rounded-lg h-100">
                  <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-2">
                    Ghi chú đơn hàng
                  </div>
                  <div class="text-body-2 text-medium-emphasis">
                    {{ activeOrder.note || 'Không có ghi chú đơn hàng.' }}
                  </div>
                </div>
              </VCol>
              <VCol
                cols="12"
                md="6"
              >
                <div class="order-qv-box pa-4 rounded-lg h-100">
                  <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-2">
                    Ghi chú nội bộ
                  </div>
                  <div class="text-body-2 text-medium-emphasis">
                    {{ activeOrder.internal_note || 'Không có ghi chú nội bộ.' }}
                  </div>
                </div>
              </VCol>
              <VCol
                v-if="activeOrder.cancel_reason"
                cols="12"
              >
                <div class="order-qv-box pa-4 rounded-lg">
                  <div class="text-subtitle-2 font-weight-semibold text-error mb-1">
                    Lý do hủy đơn hàng
                  </div>
                  <div class="text-body-2 text-medium-emphasis">
                    {{ activeOrder.cancel_reason }}
                  </div>
                </div>
              </VCol>
            </VRow>
          </VWindowItem>

          <!-- Tab 7: Tệp đính kèm -->
          <VWindowItem value="attachments">
            <VRow v-if="attachments.length">
              <VCol
                v-for="file in attachments"
                :key="file.id"
                cols="12"
                sm="6"
                md="4"
              >
                <div class="order-qv-box pa-3 rounded-lg d-flex align-center gap-3">
                  <VAvatar
                    color="primary"
                    variant="tonal"
                    size="48"
                    rounded="md"
                  >
                    <VImg
                      v-if="file.thumb_url && file.kind === 'image'"
                      :src="file.thumb_url"
                      cover
                    />
                    <VIcon
                      v-else
                      icon="tabler-file"
                      size="22"
                    />
                  </VAvatar>
                  <div class="flex-grow-1 overflow-hidden">
                    <div class="text-body-2 font-weight-medium text-truncate text-high-emphasis">
                      {{ file.title || `Tệp #${file.id}` }}
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      {{ formatFileSize(file.size) || file.mime || '-' }}
                    </div>
                  </div>
                  <VBtn
                    v-if="file.url"
                    :href="file.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    icon="tabler-external-link"
                    size="small"
                    variant="text"
                    color="primary"
                  />
                </div>
              </VCol>
            </VRow>
            <div
              v-else
              class="order-qv-box text-center py-8 text-medium-emphasis rounded-lg"
            >
              Chưa có tệp đính kèm nào cho đơn hàng này.
            </div>
          </VWindowItem>
        </VWindow>
      </VCardText>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped lang="scss">
.order-qv-header {
  inline-size: 100%;
  padding-inline-end: 2.5rem;
  background: linear-gradient(135deg, rgba(var(--v-theme-primary), 0.08) 0%, rgba(var(--v-theme-info), 0.04) 100%);
}

.order-qv-body {
  display: flex;
  flex-direction: column;
  block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
  background: rgba(var(--v-theme-on-surface), 0.018);
}

.order-qv-window,
.order-qv-window :deep(.v-window__container) {
  display: flex;
  flex: 1 1 0%;
  flex-direction: column;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.order-qv-window :deep(.v-window-item--active) {
  flex: 1 1 0%;
  min-block-size: 0;
  overflow: hidden auto;
  scrollbar-gutter: stable;
  padding-block-end: 4px;
}

@media (max-width: 959px) {
  .order-qv-body {
    overflow: hidden auto;
  }

  .order-qv-window,
  .order-qv-window :deep(.v-window__container),
  .order-qv-window :deep(.v-window-item--active) {
    flex: 0 0 auto;
    block-size: auto;
    max-block-size: none;
    overflow: visible;
  }
}

.order-qv-box {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
}

.order-qv-card--primary {
  border-block-start: 3px solid rgb(var(--v-theme-primary));
  background: linear-gradient(180deg, rgba(var(--v-theme-primary), 0.035) 0%, rgb(var(--v-theme-surface)) 42%);
}

.order-qv-card--info {
  border-block-start: 3px solid rgb(var(--v-theme-info));
  background: linear-gradient(180deg, rgba(var(--v-theme-info), 0.035) 0%, rgb(var(--v-theme-surface)) 42%);
}

.order-qv-card--warning {
  border-block-start: 3px solid rgb(var(--v-theme-warning));
  background: linear-gradient(180deg, rgba(var(--v-theme-warning), 0.04) 0%, rgb(var(--v-theme-surface)) 42%);
}

.order-qv-delivery-box {
  border: 1px solid rgba(var(--v-theme-success), 0.45);
  border-block-start: 3px solid rgb(var(--v-theme-success));
  background: linear-gradient(180deg, rgba(var(--v-theme-success), 0.055) 0%, rgb(var(--v-theme-surface)) 55%);
  box-shadow: 0 2px 10px rgba(var(--v-theme-success), 0.06);
}

.order-qv-total-pill {
  background: rgba(var(--v-theme-primary), 0.08);
  border: 1px solid rgba(var(--v-theme-primary), 0.18);
}

.order-qv-tabs {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  border-radius: 8px 8px 0 0;
  padding-inline: 8px;
}

.order-qv-kv-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.order-qv-kv {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.order-qv-stepper {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
}

.order-qv-step {
  position: relative;
  display: flex;
  flex: 1 1 0;
  flex-direction: column;
  align-items: center;
}

.order-qv-step__line {
  position: absolute;
  inset-block-start: 17px;
  inset-inline-start: -50%;
  inline-size: 100%;
  block-size: 3px;
  border-radius: 999px;
  background: rgba(var(--v-border-color), var(--v-border-opacity));
  overflow: hidden;

  &::after {
    content: "";
    position: absolute;
    inset: 0;
    border-radius: inherit;
    background: linear-gradient(90deg, rgb(var(--qv-prev-rgb)), rgb(var(--qv-orb-rgb)));
    transform: scaleX(0);
    transform-origin: left center;
    transition: transform 0.45s cubic-bezier(0.22, 1, 0.36, 1);
  }

  &--lit {
    box-shadow: 0 0 10px rgba(var(--qv-orb-rgb), 0.35);

    &::after {
      transform: scaleX(1);
    }
  }
}

.order-qv-step__node {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
}

.order-qv-step__label--blue {
  color: rgb(59, 130, 246);
}

.order-qv-step__circle {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  inline-size: 36px;
  block-size: 36px;
  border-radius: 50%;
  border: 2px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  color: rgba(var(--v-theme-on-surface), var(--v-disabled-opacity));
  transition: transform 0.35s ease, background-color 0.3s ease, border-color 0.3s ease, box-shadow 0.35s ease;

  &--lit {
    border-color: rgb(var(--qv-orb-rgb));
    background: rgb(var(--qv-orb-rgb));
    color: #fff;
    box-shadow:
      0 0 0 4px rgba(var(--qv-orb-rgb), 0.16),
      0 0 12px rgba(var(--qv-orb-rgb), 0.4);
  }

  &--pulse {
    transform: scale(1.08);
    animation: order-qv-glow-orb 2.2s ease-in-out infinite;

    &::after {
      content: "";
      position: absolute;
      inset: -5px;
      border-radius: 50%;
      border: 2px solid rgba(var(--qv-orb-rgb), 0.6);
      pointer-events: none;
      animation: order-qv-pulse-ring 2.2s cubic-bezier(0.24, 0, 0.38, 1) infinite;
    }
  }
}

.order-qv-step__dot {
  inline-size: 8px;
  block-size: 8px;
  border-radius: 50%;
  background: currentColor;
}

.order-qv-status-orb {
  position: relative;
  display: inline-flex;
  flex-shrink: 0;
  border-radius: 50%;
  transition: transform 0.3s ease, box-shadow 0.35s ease;

  &--lit {
    transform: scale(1.06);
    animation: order-qv-glow-orb 2.4s ease-in-out infinite;

    &::after {
      content: "";
      position: absolute;
      inset: -5px;
      border-radius: 50%;
      border: 2px solid rgba(var(--qv-orb-rgb), 0.58);
      pointer-events: none;
      animation: order-qv-pulse-ring 2.4s cubic-bezier(0.24, 0, 0.38, 1) infinite;
    }
  }
}

@keyframes order-qv-pulse-ring {
  0% {
    opacity: 0.85;
    transform: scale(0.92);
  }

  70%,
  100% {
    opacity: 0;
    transform: scale(1.38);
  }
}

@keyframes order-qv-glow-orb {
  0%,
  100% {
    box-shadow:
      0 0 0 4px rgba(var(--qv-orb-rgb), 0.22),
      0 0 14px rgba(var(--qv-orb-rgb), 0.45);
  }

  50% {
    box-shadow:
      0 0 0 6px rgba(var(--qv-orb-rgb), 0.32),
      0 0 22px rgba(var(--qv-orb-rgb), 0.72);
  }
}

@media (prefers-reduced-motion: reduce) {
  .order-qv-step__line::after,
  .order-qv-step__circle {
    transition: none;
  }

  .order-qv-step__circle--pulse,
  .order-qv-step__circle--pulse::after,
  .order-qv-status-orb--lit,
  .order-qv-status-orb--lit::after {
    animation: none;
  }
}
</style>
