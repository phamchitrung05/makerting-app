<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại Xem nhanh chi tiết đơn hàng (`OrderQuickViewDialog`).
  =====================================================================

  Điều phối tổng quan đơn hàng dạng 2 tầng + 8 tab chi tiết mà không cần rời
  màn danh sách đơn hàng. Nội dung khối tiến trình và 8 tab đã được tách sang
  `OrderQuickViewProgressStrip` và `components/tabs/OrderQuickView*Tab.vue`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadFullDetails(targetOrder): nạp song song chi tiết đơn, thanh toán và phiếu giao.
  - handleNoticesLoaded(count): cập nhật số tin báo khách đang chờ gửi để hiện trên tab.
  - handleCopy(): sao chép tóm tắt đơn hàng vào clipboard.
  - handlePrint(): mở cửa sổ in tóm tắt đơn hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen`, prop `order`.
  - OUTPUT: Hiển thị tức thì dữ liệu dòng và nạp bổ sung chi tiết từ API.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { gsap } from 'gsap'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { orderApi } from '../../services/orderApi'
import {
  buildOrderCopyText,
  buildOrderTimelineEvents,
  printOrderSummary,
} from '../../utils/orderQuickViewHelpers'
import OrderQuickViewProgressStrip from '../OrderQuickViewProgressStrip.vue'
import OrderStatusChip from '../OrderStatusChip.vue'
import OrderQuickViewAttachmentsTab from '../tabs/OrderQuickViewAttachmentsTab.vue'
import OrderQuickViewGeneralTab from '../tabs/OrderQuickViewGeneralTab.vue'
import OrderQuickViewHistoryTab from '../tabs/OrderQuickViewHistoryTab.vue'
import OrderQuickViewItemsTab from '../tabs/OrderQuickViewItemsTab.vue'
import OrderQuickViewNotesTab from '../tabs/OrderQuickViewNotesTab.vue'
import OrderQuickViewNoticesTab from '../tabs/OrderQuickViewNoticesTab.vue'
import OrderQuickViewPaymentsTab from '../tabs/OrderQuickViewPaymentsTab.vue'
import OrderQuickViewShipmentsTab from '../tabs/OrderQuickViewShipmentsTab.vue'

defineOptions({ name: 'OrderQuickViewDialog' })

const props = defineProps({
  order: { type: Object, default: null },
})

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const { formatDate, formatDateTime } = useSiteDateFormat()

const activeTab = shallowRef('general')
const detailOrder = ref(null)
const payments = ref([])
const shipments = ref([])
const pendingNoticesCount = shallowRef(0)
const loadingExtra = shallowRef(false)
const urgentBadgeRef = ref(null)
let activeController = null
let urgentBadgeTween = null

/**
 * CHỨC NĂNG: Hủy các request nạp chi tiết đang chạy dở khi đóng hoặc đổi đơn.
 * INPUT: không. OUTPUT: void.
 */
function abortPendingRequests() {
  if (activeController) {
    activeController.abort()
    activeController = null
  }
}

onBeforeUnmount(() => {
  urgentBadgeTween?.kill()
  abortPendingRequests()
})

/**
 * CHỨC NĂNG: Nạp song song chi tiết đơn hàng, lịch sử thanh toán và lịch sử giao hàng.
 * INPUT: targetOrder (Object). OUTPUT: Promise<void>.
 */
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
      urgentBadgeTween?.kill()
      abortPendingRequests()
      pendingNoticesCount.value = 0

      return
    }

    activeTab.value = 'general'
    detailOrder.value = nextOrder ? { ...nextOrder } : null
    payments.value = []
    shipments.value = []
    pendingNoticesCount.value = 0
    loadFullDetails(nextOrder)

    if (nextOrder?.is_urgent && nextOrder?.status !== 'cancelled' && nextOrder?.status !== 'completed') {
      nextTick(() => {
        if (!urgentBadgeRef.value || window.matchMedia('(prefers-reduced-motion: reduce)').matches)
          return

        urgentBadgeTween?.kill()
        urgentBadgeTween = gsap.timeline()
          .fromTo(urgentBadgeRef.value, { scale: 0.78 }, { scale: 1, duration: 0.5, ease: 'back.out(2.6)' })
          .fromTo(
            urgentBadgeRef.value,
            { boxShadow: '0 0 0 0px rgba(231, 34, 64, 0.42)' },
            { boxShadow: '0 0 0 9px rgba(231, 34, 64, 0)', duration: 1.1, repeat: -1, repeatDelay: 0.32, ease: 'power2.out' },
            0.25,
          )
      })
    }
  },
  { immediate: true },
)

const activeOrder = computed(() => detailOrder.value || props.order)
const isCancelled = computed(() => activeOrder.value?.status === 'cancelled')
const isUrgent = computed(() => Boolean(activeOrder.value?.is_urgent))
const isConsignment = computed(() => activeOrder.value?.order_type === 'consignment')
const items = computed(() => (Array.isArray(activeOrder.value?.items) ? activeOrder.value.items : []))
const attachments = computed(() => (Array.isArray(activeOrder.value?.attachments) ? activeOrder.value.attachments : []))
const totalNotesCount = computed(() => {
  const order = activeOrder.value
  const orderNotes = (order?.note?.trim() ? 1 : 0)
    + (order?.internal_note?.trim() ? 1 : 0)
    + (order?.cancel_reason?.trim() ? 1 : 0)
  const itemNotes = items.value.filter(item => String(item?.note || '').trim().length > 0).length

  return orderNotes + itemNotes
})
const totalAttachmentsCount = computed(() => {
  const itemFiles = items.value.reduce(
    (sum, item) => sum + (Array.isArray(item?.attachments) ? item.attachments.length : 0),
    0,
  )

  return attachments.value.length + itemFiles
})
const timelineEvents = computed(() => buildOrderTimelineEvents(activeOrder.value, payments.value, shipments.value))

/**
 * CHỨC NĂNG: Cập nhật số lượng tin báo khách chờ gửi từ tab Tin báo khách.
 * INPUT: count (number). OUTPUT: void.
 */
function handleNoticesLoaded(count) {
  pendingNoticesCount.value = Math.max(0, Number(count) || 0)
}

/**
 * CHỨC NĂNG: Sao chép thông tin tóm tắt đơn hàng vào clipboard.
 * INPUT: không. OUTPUT: Promise<void>.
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
 * INPUT: không. OUTPUT: void.
 */
function handlePrint() {
  const ok = printOrderSummary(activeOrder.value, formatDateTime)
  if (!ok)
    snackbar.error('Trình duyệt đang chặn cửa sổ bật lên để in.')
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
              <OrderStatusChip
                :color="activeOrder.status_color || 'primary'"
                :muted="isCancelled"
                size="small"
                dot
                :label="activeOrder.status_label"
              />
              <span
                v-if="isUrgent"
                ref="urgentBadgeRef"
                class="order-qv-urgent-badge"
                :class="{ 'order-qv-urgent-badge--muted': isCancelled || activeOrder?.status === 'completed' }"
              >
                <VIcon
                  icon="tabler-bolt"
                  size="13"
                />
                Gấp
              </span>
              <OrderStatusChip
                v-if="isConsignment"
                color="primary"
                :muted="isCancelled"
                size="small"
                icon="tabler-packages"
                :label="activeOrder.order_type_label"
              />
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
        <OrderQuickViewProgressStrip :order="activeOrder" />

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
          <VTab value="notices">
            <VIcon
              icon="tabler-message-circle"
              size="17"
              class="me-2"
            />
            Tin báo khách
            <VChip
              v-if="pendingNoticesCount > 0"
              size="x-small"
              color="warning"
              variant="tonal"
              class="ms-2"
            >
              {{ pendingNoticesCount }}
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
            <VChip
              v-if="totalNotesCount"
              size="x-small"
              color="info"
              variant="tonal"
              class="ms-2"
            >
              {{ totalNotesCount }}
            </VChip>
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
              {{ totalAttachmentsCount }}
            </VChip>
          </VTab>
        </VTabs>

        <VWindow
          v-model="activeTab"
          class="disable-tab-transition order-qv-window"
        >
          <VWindowItem value="general">
            <OrderQuickViewGeneralTab :order="activeOrder" />
          </VWindowItem>

          <VWindowItem value="items">
            <OrderQuickViewItemsTab :items="items" />
          </VWindowItem>

          <VWindowItem value="payments">
            <OrderQuickViewPaymentsTab
              :order="activeOrder"
              :payments="payments"
              :loading="loadingExtra"
            />
          </VWindowItem>

          <VWindowItem value="shipments">
            <OrderQuickViewShipmentsTab
              :order="activeOrder"
              :shipments="shipments"
              :loading="loadingExtra"
            />
          </VWindowItem>

          <VWindowItem
            value="notices"
            eager
          >
            <OrderQuickViewNoticesTab
              v-if="isOpen && activeOrder?.id"
              :order="activeOrder"
              @loaded="handleNoticesLoaded"
            />
          </VWindowItem>

          <VWindowItem value="history">
            <OrderQuickViewHistoryTab :events="timelineEvents" />
          </VWindowItem>

          <VWindowItem value="notes">
            <OrderQuickViewNotesTab
              :order="activeOrder"
              :items="items"
            />
          </VWindowItem>

          <VWindowItem value="attachments">
            <OrderQuickViewAttachmentsTab
              :attachments="attachments"
              :items="items"
            />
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

.order-qv-body :deep(.order-qv-box) {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
}

.order-qv-body :deep(.order-qv-card--primary) {
  border-block-start: 3px solid rgb(var(--v-theme-primary));
  background: linear-gradient(180deg, rgba(var(--v-theme-primary), 0.035) 0%, rgb(var(--v-theme-surface)) 42%);
}

.order-qv-body :deep(.order-qv-card--info) {
  border-block-start: 3px solid rgb(var(--v-theme-info));
  background: linear-gradient(180deg, rgba(var(--v-theme-info), 0.035) 0%, rgb(var(--v-theme-surface)) 42%);
}

.order-qv-body :deep(.order-qv-card--warning) {
  border-block-start: 3px solid rgb(var(--v-theme-warning));
  background: linear-gradient(180deg, rgba(var(--v-theme-warning), 0.04) 0%, rgb(var(--v-theme-surface)) 42%);
}

.order-qv-tabs {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  border-radius: 8px 8px 0 0;
  padding-inline: 8px;
}

.order-qv-urgent-badge {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding-block: 4px;
  padding-inline: 6px 8px;
  border-radius: 5px;
  background-color: #e72240;
  color: #fff;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.4px;
  line-height: 1;
  text-transform: uppercase;
}

.order-qv-urgent-badge--muted {
  background-color: rgba(var(--v-theme-on-surface), 0.28);
  color: #fff;
}
</style>
