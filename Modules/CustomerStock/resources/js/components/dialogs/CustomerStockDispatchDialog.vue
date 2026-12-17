<!--
  =====================================================================
  CHỨC NĂNG FILE: Vỏ Dialog Xuất hàng cho khách theo lô Kho ký gửi (`CustomerStockDispatchDialog`).
  =====================================================================

  Tuân thủ chuẩn Dialog 3 vùng (`AppDialogLayout`), tách toàn bộ state/API vào
  `useCustomerStockDispatch`, tách pure helpers vào `customerStockDispatchHelpers.js`
  và tách 3 tab sang `components/tabs/CustomerStockDispatch*Tab.vue`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen`, prop `stock` (Object).
  - OUTPUT: Emit `'dispatched'` khi tạo đợt xuất hàng hoặc xác nhận thu tiền thành công.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { useCustomerStockDispatch } from '../../composables/useCustomerStockDispatch'
import { formatStockNumber } from '../../data/customerStockStaticData'
import { formatStockMoney, printStockDispatchReceipt } from '../../utils/customerStockDispatchHelpers'
import CustomerStockDispatchPaymentsTab from '../tabs/CustomerStockDispatchPaymentsTab.vue'
import CustomerStockDispatchShipmentsTab from '../tabs/CustomerStockDispatchShipmentsTab.vue'
import CustomerStockDispatchStockTab from '../tabs/CustomerStockDispatchStockTab.vue'

const props = defineProps({
  stock: { type: Object, default: null },
})

const emit = defineEmits(['dispatched'])

const isOpen = defineModel({ type: Boolean, default: false })

defineOptions({ name: 'CustomerStockDispatchDialog' })

const snackbar = useSnackbar()
const { ensureSiteDateFormat, formatDate } = useSiteDateFormat()

const activeTab = shallowRef('stock')

const {
  loading,
  submitting,
  busyReceiptId,
  contextData,
  stockRows,
  customer,
  order,
  dispatchReceipts,
  shipmentHistoryRows,
  summary,
  customerInitials,
  totalDispatchQty,
  estimatedProductAmount,
  estimatedServiceAmount,
  estimatedSubtotal,
  updateDispatchQty,
  loadAll,
  submitDispatch,
  confirmDispatchReceipt,
  resetState,
} = useCustomerStockDispatch({
  stock: () => props.stock,
  onDispatched: payload => emit('dispatched', payload),
})

/**
 * CHỨC NĂNG: Đóng dialog nếu không đang xử lý API.
 */
function requestClose() {
  if (!submitting.value)
    isOpen.value = false
}

/**
 * CHỨC NĂNG: Đặt lại state sau khi animation đóng dialog hoàn tất.
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  activeTab.value = 'stock'
  resetState()
}

/**
 * CHỨC NĂNG: Mở cửa sổ in nhanh phiếu thu cho một đợt xuất kho.
 */
function handlePrintReceipt(row) {
  const ok = printStockDispatchReceipt(row, customer.value, order.value, formatDate)
  if (!ok)
    snackbar.error('Trình duyệt đang chặn cửa sổ bật lên để in phiếu.')
}

watch(
  () => [isOpen.value, props.stock?.id],
  ([open]) => {
    if (open) {
      ensureSiteDateFormat()
      activeTab.value = 'stock'
      loadAll()
    }
  },
  { immediate: true },
)
</script>

<template>
  <VDialog
    v-model="isOpen"
    width="1280"
    max-width="95vw"
    height="86dvh"
    max-height="86dvh"
    :persistent="submitting"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      height="100%"
      :body-scroll="false"
      close-label="Đóng hộp thoại xuất hàng"
      :close-disabled="submitting"
      @close="requestClose"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              rounded="lg"
              size="40"
            >
              <VIcon
                icon="tabler-truck-delivery"
                size="22"
              />
            </VAvatar>
          </template>
          <VCardTitle class="text-h5 font-weight-semibold">
            Xuất hàng cho khách
          </VCardTitle>
          <VCardSubtitle>
            Xem thông tin khách hàng và danh sách hàng còn tồn.
          </VCardSubtitle>
        </VCardItem>
      </template>

      <div class="dispatch-dialog-body pa-6">
        <div
          v-if="loading && !contextData"
          class="d-flex align-center justify-center flex-grow-1"
        >
          <VProgressCircular
            indeterminate
            color="primary"
            size="40"
          />
        </div>

        <template v-else>
          <div class="flex-shrink-0">
            <!-- 1. Thông tin khách hàng & đơn hàng nguồn -->
            <VSheet
              rounded="lg"
              border
              class="pa-4 mb-4 dispatch-customer-banner"
            >
              <div class="d-flex align-start gap-4 flex-wrap flex-sm-nowrap">
                <VAvatar
                  color="primary"
                  variant="tonal"
                  size="48"
                  class="font-weight-semibold text-subtitle-1"
                >
                  {{ customerInitials }}
                </VAvatar>

                <div class="flex-grow-1 min-w-0">
                  <div class="text-h6 font-weight-semibold text-high-emphasis mb-2">
                    {{ customer?.name || stock?.customer_name || 'Khách lẻ' }}
                  </div>

                  <VRow dense>
                    <VCol
                      cols="12"
                      md="7"
                    >
                      <div class="text-body-2 mb-1">
                        <span class="text-medium-emphasis">Mã khách hàng:</span>
                        <span class="ms-2 font-weight-semibold text-high-emphasis">
                          {{ customer?.id ? `#${customer.id}` : '—' }}
                        </span>
                      </div>
                      <div class="text-body-2 mb-1">
                        <span class="text-medium-emphasis">Điện thoại:</span>
                        <span class="ms-2 font-weight-semibold text-high-emphasis">
                          {{ customer?.phone || '—' }}
                        </span>
                      </div>
                      <div class="text-body-2">
                        <span class="text-medium-emphasis">Địa chỉ:</span>
                        <span class="ms-2 font-weight-semibold text-high-emphasis">
                          {{ customer?.address || '—' }}
                        </span>
                      </div>
                    </VCol>

                    <VCol
                      cols="12"
                      md="5"
                    >
                      <div class="text-body-2 mb-1">
                        <span class="text-medium-emphasis">Mã Order:</span>
                        <span class="ms-2 font-weight-semibold text-high-emphasis">
                          {{ order?.order_code || stock?.order_code || '—' }}
                        </span>
                      </div>
                      <div class="text-body-2">
                        <span class="text-medium-emphasis">Phí giao hàng toàn Order:</span>
                        <span class="ms-2 font-weight-semibold text-high-emphasis">
                          {{ formatStockMoney(order?.shipping_fee || 0) }}
                        </span>
                      </div>
                    </VCol>
                  </VRow>
                </div>
              </div>
            </VSheet>

            <!-- 2. Ba KPI tổng quan -->
            <VRow class="mb-5">
              <VCol
                cols="12"
                md="4"
              >
                <VSheet
                  rounded="lg"
                  border
                  class="pa-4 d-flex align-center gap-3 dispatch-kpi-card--blue"
                >
                  <VAvatar
                    color="primary"
                    variant="tonal"
                    rounded="lg"
                    size="44"
                  >
                    <VIcon
                      icon="tabler-box"
                      size="24"
                    />
                  </VAvatar>
                  <div>
                    <div class="text-body-2 text-medium-emphasis">
                      Tổng số lượng tồn
                    </div>
                    <div class="text-h4 font-weight-semibold text-primary">
                      {{ formatStockNumber(summary.total_remaining_qty) }} sản phẩm
                    </div>
                  </div>
                </VSheet>
              </VCol>

              <VCol
                cols="12"
                md="4"
              >
                <VSheet
                  rounded="lg"
                  border
                  class="pa-4 d-flex align-center gap-3 dispatch-kpi-card--green"
                >
                  <VAvatar
                    color="success"
                    variant="tonal"
                    rounded="lg"
                    size="44"
                  >
                    <VIcon
                      icon="tabler-cash"
                      size="24"
                    />
                  </VAvatar>
                  <div>
                    <div class="text-body-2 text-medium-emphasis">
                      Giá trị sản phẩm tồn
                    </div>
                    <div class="text-h4 font-weight-semibold text-success">
                      {{ formatStockMoney(summary.total_remaining_product_value, true) }}
                    </div>
                  </div>
                </VSheet>
              </VCol>

              <VCol
                cols="12"
                md="4"
              >
                <VSheet
                  rounded="lg"
                  border
                  class="pa-4 d-flex align-center gap-3 dispatch-kpi-card--info"
                >
                  <VAvatar
                    color="info"
                    variant="tonal"
                    rounded="lg"
                    size="44"
                  >
                    <VIcon
                      icon="tabler-tools"
                      size="24"
                    />
                  </VAvatar>
                  <div>
                    <div class="text-body-2 text-medium-emphasis">
                      Tổng tiền dịch vụ
                    </div>
                    <div class="text-h4 font-weight-semibold text-info">
                      {{ formatStockMoney(summary.total_service_fee, true) }}
                    </div>
                  </div>
                </VSheet>
              </VCol>
            </VRow>

            <!-- 3. Thanh điều hướng 3 Tabs -->
            <div class="d-flex align-center gap-2 mb-2">
              <VIcon
                icon="tabler-cube"
                size="18"
              />
              <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
                Thông tin xuất hàng
              </span>
            </div>

            <VTabs
              v-model="activeTab"
              color="primary"
              class="mb-4 border-b"
            >
              <VTab value="stock">
                Danh sách hàng còn tồn
              </VTab>
              <VTab value="payments">
                Lịch sử phiếu thu và xác nhận
                <VChip
                  v-if="dispatchReceipts.length"
                  size="x-small"
                  color="primary"
                  variant="tonal"
                  class="ms-2"
                >
                  {{ dispatchReceipts.length }}
                </VChip>
              </VTab>
              <VTab value="shipments">
                Lịch sử xuất hàng
                <VChip
                  v-if="shipmentHistoryRows.length"
                  size="x-small"
                  color="primary"
                  variant="tonal"
                  class="ms-2"
                >
                  {{ shipmentHistoryRows.length }}
                </VChip>
              </VTab>
            </VTabs>
          </div>

          <div class="dispatch-tab-content">
            <CustomerStockDispatchStockTab
              v-if="activeTab === 'stock'"
              :stock-rows="stockRows"
              :total-dispatch-qty="totalDispatchQty"
              :estimated-product-amount="estimatedProductAmount"
              :estimated-service-amount="estimatedServiceAmount"
              :estimated-subtotal="estimatedSubtotal"
              :submitting="submitting"
              @update-qty="updateDispatchQty"
            />

            <CustomerStockDispatchPaymentsTab
              v-else-if="activeTab === 'payments'"
              :dispatch-receipts="dispatchReceipts"
              :busy-receipt-id="busyReceiptId"
              @confirm-receipt="confirmDispatchReceipt"
              @print-receipt="handlePrintReceipt"
            />

            <CustomerStockDispatchShipmentsTab
              v-else-if="activeTab === 'shipments'"
              :shipment-history-rows="shipmentHistoryRows"
            />
          </div>
        </template>
      </div>

      <template #footer>
        <VCardActions class="justify-end pa-4">
          <VBtn
            color="primary"
            variant="flat"
            prepend-icon="tabler-truck-delivery"
            :loading="submitting"
            :disabled="activeTab !== 'stock' || totalDispatchQty <= 0 || submitting || loading"
            @click="submitDispatch"
          >
            Tạo đợt xuất hàng
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.dispatch-dialog-body {
  display: flex;
  flex-direction: column;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.dispatch-tab-content {
  flex: 1 1 0%;
  min-block-size: 0;
  overflow-y: auto;
  overflow-x: hidden;
  padding-inline-end: 2px;
}

.dispatch-customer-banner {
  background-color: rgba(var(--v-theme-primary), 0.04);
  border-color: rgba(var(--v-theme-primary), 0.14) !important;
}

.dispatch-kpi-card--blue {
  background-color: rgba(var(--v-theme-primary), 0.04);
}

.dispatch-kpi-card--green {
  background-color: rgba(var(--v-theme-success), 0.04);
}

.dispatch-kpi-card--info {
  background-color: rgba(var(--v-theme-info), 0.05);
}
</style>
