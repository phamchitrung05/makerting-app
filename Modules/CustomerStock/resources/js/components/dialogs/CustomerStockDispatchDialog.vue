<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Xuất hàng cho khách theo lô Kho ký gửi (`CustomerStockDispatchDialog`).
  =====================================================================

  Hiển thị thông tin khách hàng & đơn hàng nguồn, 3 KPI tồn kho/giá trị/dịch vụ,
  cùng 3 tab:
  1. Danh sách hàng còn tồn: nhập `Xuất lần này`, xem dự kiến tiền hàng & dịch vụ, tạo đồng thời 1 phiếu giao hàng (`SHIP-DDMMYY-001`) và 1 phiếu thu chờ xác nhận (`PAY-DDMMYY-001`).
  2. Lịch sử phiếu thu và xác nhận: hiển thị từng đợt xuất với chi tiết mở rộng (Tiền sản phẩm, Tiền dịch vụ, Phí giao hàng, Số tiền), nút xác nhận đã thu tiền và in phiếu.
  3. Lịch sử xuất hàng: danh sách các phiếu `SHIP-...` và cập nhật trạng thái giao hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : v-model (`isOpen`), prop `stock` (Object).
  - OUTPUT: Emit `'dispatched'` khi tạo đợt xuất hàng hoặc xác nhận thu/giao thành công.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import { paymentApi } from '@modules/Payment/resources/js/services/paymentApi'
import { shippingApi } from '@modules/Shipping/resources/js/services/shippingApi'
import { formatStockNumber } from '../../data/customerStockStaticData'
import { customerStockApi } from '../../services/customerStockApi'

const props = defineProps({
  stock: { type: Object, default: null },
})

const emit = defineEmits(['dispatched'])

const isOpen = defineModel({ type: Boolean, default: false })

defineOptions({ name: 'CustomerStockDispatchDialog' })

const snackbar = useSnackbar()
const { ensureSiteDateFormat, formatDate } = useSiteDateFormat()

const activeTab = shallowRef('stock')
const loading = shallowRef(false)
const submitting = shallowRef(false)
const busyReceiptId = shallowRef(null)

const contextData = ref(null)
const stockRows = ref([])
const expandedReceiptId = shallowRef(null)

const dispatchMeta = ref({
  shipping_method: 'freight',
  carrier_name: '',
  shipping_fee: 0,
  note: '',
})

let loadController = null

const SHIPPING_METHOD_ITEMS = [
  { title: 'Chành xe / Vận tải', value: 'freight' },
  { title: 'Giao nội thành', value: 'local_courier' },
  { title: 'Chuyển phát nhanh', value: 'express' },
  { title: 'Khách tự đến lấy', value: 'pickup' },
]

const customer = computed(() => contextData.value?.customer || null)
const order = computed(() => contextData.value?.order || null)
const dispatchReceipts = computed(() => contextData.value?.dispatch_receipts || [])
const shipmentHistoryRows = computed(() => [...dispatchReceipts.value].reverse())

const summary = computed(() => contextData.value?.summary || {
  total_remaining_qty: 0,
  total_remaining_product_value: 0,
  total_service_fee: 0,
})

const customerInitials = computed(() => {
  const name = String(customer.value?.name || props.stock?.customer_name || 'KH').trim()
  if (!name)
    return 'KH'

  const parts = name.split(/\s+/).filter(Boolean)
  if (parts.length === 1)
    return parts[0].slice(0, 2).toUpperCase()

  return `${parts[0][0] || ''}${parts[parts.length - 1][0] || ''}`.toUpperCase()
})

const totalDispatchQty = computed(() =>
  stockRows.value.reduce((sum, row) => sum + Math.max(0, Number(row.dispatch_qty) || 0), 0),
)

const estimatedProductAmount = computed(() =>
  stockRows.value.reduce((sum, row) => {
    const qty = Math.max(0, Number(row.dispatch_qty) || 0)

    return sum + (qty * Number(row.unit_price || 0))
  }, 0),
)

const estimatedServiceAmount = computed(() =>
  stockRows.value.reduce((sum, row) => {
    const qty = Math.max(0, Number(row.dispatch_qty) || 0)

    return sum + (qty * Number(row.service_fee_per_unit || 0))
  }, 0),
)

const estimatedSubtotal = computed(() => estimatedProductAmount.value + estimatedServiceAmount.value)

/**
 * CHỨC NĂNG: Định dạng tiền VNĐ dạng `170.000đ` hoặc `170.000 đ`.
 */
function formatMoney(value, withSpace = false) {
  const num = Number(value || 0)
  const formatted = new Intl.NumberFormat('vi-VN').format(Number.isFinite(num) ? Math.round(num) : 0)

  return withSpace ? `${formatted} đ` : `${formatted}đ`
}

/**
 * CHỨC NĂNG: Tách ngày (`DD/MM/YYYY`) và giờ (`HH:mm`) để hiển thị 2 dòng gọn như thiết kế.
 */
function formatDateLines(iso) {
  if (!iso)
    return { date: '', time: '' }

  const d = new Date(iso)
  if (Number.isNaN(d.getTime()))
    return { date: '', time: '' }

  const pad = n => String(n).padStart(2, '0')

  return {
    date: formatDate(iso),
    time: `${pad(d.getHours())}:${pad(d.getMinutes())}`,
  }
}

/**
 * CHỨC NĂNG: Escape HTML an toàn khi dựng mẫu in phiếu thu.
 */
function escapeHtml(text) {
  return String(text ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
}

/**
 * CHỨC NĂNG: Kiểm tra và bật/tắt trạng thái mở rộng chi tiết của 1 dòng phiếu thu.
 */
function isReceiptExpanded(shipmentId) {
  return expandedReceiptId.value === shipmentId
}

function toggleReceiptExpanded(shipmentId) {
  expandedReceiptId.value = expandedReceiptId.value === shipmentId ? null : shipmentId
}

/**
 * CHỨC NĂNG: Giới hạn số lượng xuất lần này trong `[0, remaining_qty]`.
 */
function updateDispatchQty(row, rawValue) {
  const maxQty = Math.max(0, Number(row.remaining_qty || 0))
  const parsed = Math.floor(Number(rawValue || 0))

  row.dispatch_qty = Number.isFinite(parsed) ? Math.min(maxQty, Math.max(0, parsed)) : 0
}

/**
 * CHỨC NĂNG: Đóng dialog nếu không đang xử lý API.
 */
function requestClose() {
  if (!submitting.value)
    isOpen.value = false
}

/**
 * CHỨC NĂNG: Reset state sau khi animation đóng dialog hoàn tất.
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  activeTab.value = 'stock'
  contextData.value = null
  stockRows.value = []
  expandedReceiptId.value = null
}

/**
 * CHỨC NĂNG: Nạp ngữ cảnh kho ký gửi kèm lịch sử xuất hàng & phiếu thu.
 */
async function loadAll({ silent = false } = {}) {
  if (!props.stock?.id)
    return

  if (loadController)
    loadController.abort()

  const controller = new AbortController()

  loadController = controller
  if (!silent && !contextData.value)
    loading.value = true

  try {
    const ctx = await customerStockApi.dispatchContext(props.stock.id, { signal: controller.signal })

    contextData.value = ctx
    stockRows.value = (ctx?.items || []).map(row => ({
      ...row,
      dispatch_qty: 0,
    }))
    dispatchMeta.value.shipping_method = ctx?.order?.shipping_method || 'freight'
    dispatchMeta.value.carrier_name = ''
    dispatchMeta.value.shipping_fee = 0
    dispatchMeta.value.note = ''
  } catch (error) {
    if (!isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  } finally {
    if (loadController === controller)
      loading.value = false
  }
}

/**
 * CHỨC NĂNG: Gửi tạo đợt xuất hàng ký gửi (tạo đồng thời 1 phiếu giao `SHIP-...` và 1 phiếu thu chờ XN `PAY-...`).
 */
async function submitDispatch() {
  if (submitting.value || totalDispatchQty.value <= 0)
    return

  const itemsPayload = stockRows.value
    .filter(row => Number(row.dispatch_qty) > 0)
    .map(row => ({
      customer_stock_id: row.id,
      quantity: Number(row.dispatch_qty),
    }))

  if (!itemsPayload.length)
    return

  const shippingFee = Math.max(0, Number(dispatchMeta.value.shipping_fee || 0))
  const receiptAmount = Math.round((estimatedSubtotal.value + shippingFee) * 100) / 100

  submitting.value = true
  try {
    const createdShipment = await shippingApi.create({
      shipment_type: 'consignment_dispatch',
      customer_id: customer.value?.id || props.stock?.customer_id || undefined,
      order_id: order.value?.id || props.stock?.order_id || undefined,
      shipping_method: dispatchMeta.value.shipping_method || 'freight',
      carrier_name: dispatchMeta.value.carrier_name?.trim() || null,
      shipping_fee: shippingFee,
      status: 'dispatched',
      note: dispatchMeta.value.note?.trim() || null,
      items: itemsPayload,
    })

    let createdPaymentCode = ''
    if (order.value?.id && receiptAmount > 0) {
      try {
        const createdPayment = await paymentApi.create({
          order_id: order.value.id,
          customer_id: customer.value?.id || undefined,
          shipment_id: createdShipment.id,
          transaction_type: 'payment',
          method: order.value?.payment_method || 'bank_transfer',
          amount: receiptAmount,
          status: 'pending',
          note: `Thu tiền đợt xuất kho ${createdShipment.shipment_code}`,
        })

        createdPaymentCode = createdPayment?.payment_code || ''
      } catch {
        // Giữ phiếu xuất kho thành công; người dùng vẫn có thể xác nhận thu tiền ở tab Lịch sử phiếu thu.
      }
    }

    snackbar.success(
      createdPaymentCode
        ? `Đã tạo đợt xuất hàng ${createdShipment.shipment_code} và phiếu thu ${createdPaymentCode}`
        : `Đã tạo đợt xuất hàng ${createdShipment.shipment_code}`,
    )

    await loadAll({ silent: true })
    emit('dispatched', createdShipment)
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    submitting.value = false
  }
}

/**
 * CHỨC NĂNG: Xác nhận lần xuất hàng này đã thu tiền (`confirmed`).
 */
async function confirmDispatchReceipt(row) {
  if (!row?.shipment_id || busyReceiptId.value || row.payment_status === 'confirmed')
    return

  busyReceiptId.value = row.shipment_id
  try {
    if (row.payment_id) {
      await paymentApi.updateStatus(row.payment_id, {
        status: 'confirmed',
        note: `Xác nhận đã thu tiền đợt xuất ${row.shipment_code}`,
      })
      snackbar.success(`Đã xác nhận thu tiền phiếu ${row.payment_code}`)
    } else if (order.value?.id && Number(row.total_amount || 0) > 0) {
      const created = await paymentApi.create({
        order_id: order.value.id,
        customer_id: customer.value?.id || undefined,
        shipment_id: row.shipment_id,
        transaction_type: 'payment',
        method: order.value?.payment_method || 'bank_transfer',
        amount: Number(row.total_amount),
        status: 'confirmed',
        note: `Xác nhận thu tiền đợt xuất ${row.shipment_code}`,
      })

      snackbar.success(`Đã tạo và xác nhận phiếu thu ${created.payment_code}`)
    } else {
      snackbar.error('Lần xuất này chưa có số tiền cần thu (> 0đ) hoặc thiếu đơn hàng nguồn.')

      return
    }

    await loadAll({ silent: true })
    emit('dispatched')
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    busyReceiptId.value = null
  }
}

/**
 * CHỨC NĂNG: Mở cửa sổ in nhanh phiếu thu cho một đợt xuất kho.
 */
function printReceipt(row) {
  const code = row.payment_code || row.shipment_code
  const dateInfo = formatDateLines(row.collected_at)

  const itemsHtml = (row.items || []).map((item, idx) => `
    <tr>
      <td>${idx + 1}</td>
      <td>${escapeHtml(item.product_name)}${item.variant_name ? `<div style="font-size:12px;color:#666">${escapeHtml(item.variant_name)}</div>` : ''}</td>
      <td>${escapeHtml(item.sku || '—')}</td>
      <td>${escapeHtml(item.unit || 'cái')}</td>
      <td style="text-align:right">${formatStockNumber(item.quantity)}</td>
    </tr>
  `).join('')

  const statusText = row.payment_status === 'confirmed' ? 'Đã xác nhận thu tiền' : 'Chưa xác nhận thu tiền'

  const html = `<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="utf-8" />
  <title>Phiếu thu ${escapeHtml(code)}</title>
  <style>
    body { font-family: Arial, sans-serif; color: #111827; padding: 24px; max-width: 780px; margin: 0 auto; }
    h2 { margin: 0 0 4px; }
    .meta { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 24px; margin: 16px 0; font-size: 14px; }
    table { width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 14px; }
    th, td { border: 1px solid #e5e7eb; padding: 8px 10px; text-align: left; }
    th { background: #f9fafb; }
    .totals { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-top: 16px; }
    .card { border: 1px solid #e5e7eb; border-radius: 6px; padding: 10px; }
    .card .label { font-size: 12px; color: #6b7280; margin-bottom: 4px; }
    .card .val { font-size: 16px; font-weight: 700; }
  </style>
</head>
<body>
  <h2>PHIẾU THU & XÁC NHẬN XUẤT KHO</h2>
  <div style="color:#6b7280;font-size:13px">Mã phiếu: <strong>${escapeHtml(code)}</strong> • Đợt xuất: <strong>${escapeHtml(row.shipment_code)}</strong></div>
  <div class="meta">
    <div><strong>Khách hàng:</strong> ${escapeHtml(customer.value?.name || 'Khách lẻ')}</div>
    <div><strong>Mã Order:</strong> ${escapeHtml(order.value?.order_code || '—')}</div>
    <div><strong>Điện thoại:</strong> ${escapeHtml(customer.value?.phone || '—')}</div>
    <div><strong>Ngày:</strong> ${escapeHtml(`${dateInfo.date} ${dateInfo.time}`.trim())}</div>
    <div><strong>Địa chỉ:</strong> ${escapeHtml(customer.value?.address || '—')}</div>
    <div><strong>Trạng thái:</strong> ${escapeHtml(statusText)}</div>
  </div>
  <table>
    <thead>
      <tr><th>STT</th><th>Sản phẩm</th><th>SKU</th><th>ĐVT</th><th style="text-align:right">SL xuất</th></tr>
    </thead>
    <tbody>${itemsHtml}</tbody>
  </table>
  <div class="totals">
    <div class="card"><div class="label">Tiền sản phẩm</div><div class="val">${escapeHtml(formatMoney(row.product_amount))}</div></div>
    <div class="card"><div class="label">Tiền dịch vụ</div><div class="val" style="color:#2563eb">${escapeHtml(formatMoney(row.service_fee))}</div></div>
    <div class="card"><div class="label">Phí giao hàng</div><div class="val">${escapeHtml(formatMoney(row.shipping_fee))}</div></div>
    <div class="card"><div class="label">Tổng số tiền</div><div class="val" style="color:#16a34a">${escapeHtml(formatMoney(row.total_amount))}</div></div>
  </div>
</body>
</html>`

  const win = window.open('', '_blank', 'width=860,height=680')
  if (!win) {
    snackbar.error('Trình duyệt đang chặn cửa sổ bật lên để in phiếu.')

    return
  }

  win.document.write(html)
  win.document.close()
  win.focus()
  win.print()
}

watch(
  () => [isOpen.value, props.stock?.id],
  ([open]) => {
    if (open) {
      ensureSiteDateFormat()
      activeTab.value = 'stock'
      expandedReceiptId.value = null
      loadAll()
    }
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  if (loadController)
    loadController.abort()
})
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
                  class="font-weight-bold text-subtitle-1"
                >
                  {{ customerInitials }}
                </VAvatar>

                <div class="flex-grow-1 min-w-0">
                  <div class="text-h6 font-weight-bold text-high-emphasis mb-2">
                    {{ customer?.name || stock?.customer_name || 'Khách lẻ' }}
                  </div>

                  <VRow dense>
                    <VCol
                      cols="12"
                      md="7"
                    >
                      <div class="text-body-2 mb-1">
                        <span class="text-medium-emphasis">Mã khách hàng:</span>
                        <strong class="ms-2 text-high-emphasis">
                          {{ customer?.id ? `#${customer.id}` : '—' }}
                        </strong>
                      </div>
                      <div class="text-body-2 mb-1">
                        <span class="text-medium-emphasis">Điện thoại:</span>
                        <strong class="ms-2 text-high-emphasis">
                          {{ customer?.phone || '—' }}
                        </strong>
                      </div>
                      <div class="text-body-2">
                        <span class="text-medium-emphasis">Địa chỉ:</span>
                        <strong class="ms-2 text-high-emphasis">
                          {{ customer?.address || '—' }}
                        </strong>
                      </div>
                    </VCol>

                    <VCol
                      cols="12"
                      md="5"
                    >
                      <div class="text-body-2 mb-1">
                        <span class="text-medium-emphasis">Mã Order:</span>
                        <strong class="ms-2 text-high-emphasis">
                          {{ order?.order_code || stock?.order_code || '—' }}
                        </strong>
                      </div>
                      <div class="text-body-2">
                        <span class="text-medium-emphasis">Phí giao hàng toàn Order:</span>
                        <strong class="ms-2 text-high-emphasis">
                          {{ formatMoney(order?.shipping_fee || 0) }}
                        </strong>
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
                  class="pa-4 d-flex align-center gap-3 dispatch-kpi-card dispatch-kpi-card--blue"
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
                    <div class="text-h4 font-weight-bold text-primary">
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
                  class="pa-4 d-flex align-center gap-3 dispatch-kpi-card dispatch-kpi-card--green"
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
                    <div class="text-h4 font-weight-bold text-success">
                      {{ formatMoney(summary.total_remaining_product_value, true) }}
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
                  class="pa-4 d-flex align-center gap-3 dispatch-kpi-card dispatch-kpi-card--purple"
                >
                  <VAvatar
                    color="secondary"
                    variant="tonal"
                    rounded="lg"
                    size="44"
                    style="color: #7c3aed; background-color: rgba(124, 58, 237, 0.12);"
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
                    <div
                      class="text-h4 font-weight-bold"
                      style="color: #7c3aed;"
                    >
                      {{ formatMoney(summary.total_service_fee, true) }}
                    </div>
                  </div>
                </VSheet>
              </VCol>
            </VRow>

            <!-- 3. Tiêu đề + 3 Tabs Thông tin xuất hàng -->
            <div class="d-flex align-center gap-2 mb-2">
              <VIcon
                icon="tabler-cube"
                size="18"
                color="high-emphasis"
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
            <!-- Tab 1: Danh sách hàng còn tồn -->
            <div v-if="activeTab === 'stock'">
              <VSheet
                rounded="lg"
                border
                class="overflow-hidden"
              >
                <VTable class="dispatch-stock-table">
                  <thead>
                    <tr>
                      <th>Sản phẩm</th>
                      <th>SKU</th>
                      <th>ĐVT</th>
                      <th class="text-end">
                        Nhập kho
                      </th>
                      <th class="text-end">
                        Đã xuất
                      </th>
                      <th class="text-end">
                        Còn lại
                      </th>
                      <th>Dịch vụ</th>
                      <th class="text-end">
                        Phí DV còn lại
                      </th>
                      <th style="width: 130px;">
                        Xuất lần này
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr
                      v-for="row in stockRows"
                      :key="row.id"
                    >
                      <td class="py-3">
                        <div class="font-weight-semibold text-high-emphasis">
                          {{ row.product_name }}
                        </div>
                        <div
                          v-if="row.variant_name"
                          class="text-caption text-medium-emphasis"
                        >
                          {{ row.variant_name }}
                        </div>
                      </td>
                      <td class="text-body-2">
                        {{ row.sku || '—' }}
                      </td>
                      <td class="text-body-2">
                        {{ row.unit }}
                      </td>
                      <td class="text-end font-weight-medium">
                        {{ formatStockNumber(row.initial_qty) }}
                      </td>
                      <td class="text-end font-weight-medium">
                        {{ formatStockNumber(row.delivered_qty) }}
                      </td>
                      <td class="text-end font-weight-bold text-high-emphasis">
                        {{ formatStockNumber(row.remaining_qty) }}
                      </td>
                      <td>
                        <template v-if="row.service_fee_per_unit > 0">
                          <div class="text-primary font-weight-medium text-body-2">
                            {{ row.specifications_note || 'Dịch vụ in ly' }}
                          </div>
                          <div class="text-caption text-medium-emphasis">
                            {{ formatStockNumber(row.service_fee_per_unit) }}đ/SP
                          </div>
                        </template>
                        <span
                          v-else
                          class="text-medium-emphasis"
                        >—</span>
                      </td>
                      <td class="text-end font-weight-semibold text-primary">
                        {{ formatMoney(row.remaining_service_fee) }}
                      </td>
                      <td class="py-2">
                        <AppTextField
                          :model-value="row.dispatch_qty"
                          type="number"
                          density="compact"
                          hide-details
                          :min="0"
                          :max="row.remaining_qty"
                          :disabled="row.remaining_qty <= 0 || submitting"
                          @update:model-value="val => updateDispatchQty(row, val)"
                        />
                      </td>
                    </tr>
                  </tbody>
                </VTable>
              </VSheet>

              <!-- Tạm tính tiền sản phẩm & dịch vụ -->
              <VSheet
                rounded="lg"
                border
                class="pa-4 mt-4 dispatch-estimate-bar"
              >
                <VRow>
                  <VCol
                    cols="12"
                    sm="4"
                  >
                    <div class="text-caption text-medium-emphasis mb-1">
                      Tiền sản phẩm dự kiến
                    </div>
                    <div class="text-h6 font-weight-bold text-high-emphasis">
                      {{ formatMoney(estimatedProductAmount) }}
                    </div>
                  </VCol>

                  <VCol
                    cols="12"
                    sm="4"
                  >
                    <div class="text-caption text-medium-emphasis mb-1">
                      Tiền dịch vụ dự kiến
                    </div>
                    <div class="text-h6 font-weight-bold text-primary">
                      {{ formatMoney(estimatedServiceAmount) }}
                    </div>
                  </VCol>

                  <VCol
                    cols="12"
                    sm="4"
                  >
                    <div class="text-caption text-medium-emphasis mb-1">
                      Tạm tính trước phân bổ
                    </div>
                    <div class="text-h6 font-weight-bold text-high-emphasis">
                      {{ formatMoney(estimatedSubtotal) }}
                    </div>
                  </VCol>
                </VRow>
              </VSheet>

              <!-- Tùy chọn vận chuyển gọn khi có nhập số lượng xuất -->
              <VSheet
                v-if="totalDispatchQty > 0"
                rounded="lg"
                border
                class="pa-4 mt-4"
              >
                <div class="text-subtitle-2 font-weight-semibold mb-3">
                  Thông tin chuyến xuất hàng lần này (mặc định tạo 1 phiếu giao + 1 phiếu thu chờ xác nhận)
                </div>
                <VRow dense>
                  <VCol
                    cols="12"
                    sm="3"
                  >
                    <AppSelect
                      v-model="dispatchMeta.shipping_method"
                      label="Hình thức giao"
                      :items="SHIPPING_METHOD_ITEMS"
                      density="compact"
                      :disabled="submitting"
                    />
                  </VCol>
                  <VCol
                    cols="12"
                    sm="3"
                  >
                    <AppTextField
                      v-model="dispatchMeta.carrier_name"
                      label="Đơn vị vận chuyển"
                      placeholder="Chành xe / GHN..."
                      density="compact"
                      :disabled="submitting"
                    />
                  </VCol>
                  <VCol
                    cols="12"
                    sm="2"
                  >
                    <AppTextField
                      v-model.number="dispatchMeta.shipping_fee"
                      label="Cước phí (đ)"
                      type="number"
                      min="0"
                      density="compact"
                      :disabled="submitting"
                    />
                  </VCol>
                  <VCol
                    cols="12"
                    sm="4"
                  >
                    <AppTextField
                      v-model="dispatchMeta.note"
                      label="Ghi chú xuất hàng"
                      placeholder="Ghi chú đợt giao..."
                      density="compact"
                      :disabled="submitting"
                    />
                  </VCol>
                </VRow>
              </VSheet>
            </div>

            <!-- Tab 2: Lịch sử phiếu thu và xác nhận -->
            <div v-else-if="activeTab === 'payments'">
              <VSheet
                rounded="lg"
                border
                class="overflow-hidden"
              >
                <div
                  v-if="!dispatchReceipts.length"
                  class="text-center py-8 text-medium-emphasis"
                >
                  Chưa có đợt xuất hàng / phiếu thu nào cho đơn hàng này.
                </div>

                <VTable
                  v-else
                  class="dispatch-stock-table"
                >
                  <thead>
                    <tr>
                      <th style="width: 44px;" />
                      <th style="width: 56px;">
                        STT
                      </th>
                      <th>Mã phiếu thu</th>
                      <th>Sản phẩm</th>
                      <th>Product SKU</th>
                      <th class="text-end">
                        SL xuất
                      </th>
                      <th>Ngày thu</th>
                      <th>Người thu</th>
                      <th class="text-end">
                        Thao tác
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    <template
                      v-for="row in dispatchReceipts"
                      :key="row.shipment_id"
                    >
                      <tr>
                        <td>
                          <IconBtn
                            size="small"
                            variant="text"
                            @click="toggleReceiptExpanded(row.shipment_id)"
                          >
                            <VIcon
                              icon="tabler-chevron-down"
                              class="dispatch-chevron"
                              :class="{ 'dispatch-chevron--open': isReceiptExpanded(row.shipment_id) }"
                            />
                          </IconBtn>
                        </td>
                        <td class="font-weight-medium">
                          {{ row.stt }}
                        </td>
                        <td>
                          <div class="font-weight-bold text-high-emphasis">
                            {{ row.payment_code || row.shipment_code }}
                          </div>
                          <div
                            v-if="row.payment_code"
                            class="text-caption text-medium-emphasis"
                          >
                            {{ row.shipment_code }}
                          </div>
                        </td>
                        <td class="font-weight-medium">
                          {{ row.product_summary }}
                        </td>
                        <td class="text-body-2">
                          {{ row.sku_summary }}
                        </td>
                        <td class="text-end font-weight-semibold">
                          {{ formatStockNumber(row.total_quantity) }}
                        </td>
                        <td>
                          <template v-if="formatDateLines(row.collected_at).date">
                            <div class="font-weight-medium text-body-2">
                              {{ formatDateLines(row.collected_at).date }}
                            </div>
                            <div
                              v-if="formatDateLines(row.collected_at).time"
                              class="text-caption text-medium-emphasis"
                            >
                              {{ formatDateLines(row.collected_at).time }}
                            </div>
                          </template>
                        </td>
                        <td class="text-body-2">
                          {{ row.collector_name || '' }}
                        </td>
                        <td class="text-end">
                          <div class="d-flex justify-end align-center gap-2">
                            <VBtn
                              v-if="row.payment_status === 'confirmed'"
                              size="small"
                              color="success"
                              variant="tonal"
                              prepend-icon="tabler-circle-check"
                              class="dispatch-receipt-action-btn dispatch-receipt-action-btn--confirmed"
                              tabindex="-1"
                            >
                              Đã thu tiền
                            </VBtn>
                            <VBtn
                              v-else
                              size="small"
                              color="success"
                              variant="flat"
                              prepend-icon="tabler-circle-check"
                              class="dispatch-receipt-action-btn"
                              :loading="busyReceiptId === row.shipment_id"
                              @click="confirmDispatchReceipt(row)"
                            >
                              Xác nhận thu tiền
                            </VBtn>

                            <VBtn
                              icon="tabler-printer"
                              size="small"
                              color="primary"
                              variant="tonal"
                              rounded="md"
                              title="In phiếu thu"
                              @click="printReceipt(row)"
                            />
                          </div>
                        </td>
                      </tr>

                      <tr class="dispatch-receipt-detail-row">
                        <td
                          colspan="9"
                          class="pa-0 dispatch-receipt-detail-cell"
                          :class="{ 'dispatch-receipt-detail-cell--open': isReceiptExpanded(row.shipment_id) }"
                        >
                          <VExpandTransition>
                            <div v-show="isReceiptExpanded(row.shipment_id)">
                              <div class="pa-3">
                                <VRow dense>
                                  <VCol
                                    cols="12"
                                    sm="3"
                                  >
                                    <VSheet
                                      rounded="lg"
                                      border
                                      class="pa-3 dispatch-receipt-box"
                                    >
                                      <div class="text-caption text-medium-emphasis mb-1">
                                        Tiền sản phẩm
                                      </div>
                                      <div class="text-subtitle-1 font-weight-bold text-high-emphasis">
                                        {{ formatMoney(row.product_amount) }}
                                      </div>
                                    </VSheet>
                                  </VCol>

                                  <VCol
                                    cols="12"
                                    sm="3"
                                  >
                                    <VSheet
                                      rounded="lg"
                                      border
                                      class="pa-3 dispatch-receipt-box dispatch-receipt-box--blue"
                                    >
                                      <div class="text-caption text-primary mb-1">
                                        Tiền dịch vụ
                                      </div>
                                      <div class="text-subtitle-1 font-weight-bold text-primary">
                                        {{ formatMoney(row.service_fee) }}
                                      </div>
                                    </VSheet>
                                  </VCol>

                                  <VCol
                                    cols="12"
                                    sm="3"
                                  >
                                    <VSheet
                                      rounded="lg"
                                      border
                                      class="pa-3 dispatch-receipt-box"
                                    >
                                      <div class="text-caption text-medium-emphasis mb-1">
                                        Phí giao hàng
                                      </div>
                                      <div class="text-subtitle-1 font-weight-bold text-high-emphasis">
                                        {{ formatMoney(row.shipping_fee) }}
                                      </div>
                                    </VSheet>
                                  </VCol>

                                  <VCol
                                    cols="12"
                                    sm="3"
                                  >
                                    <VSheet
                                      rounded="lg"
                                      border
                                      class="pa-3 dispatch-receipt-box dispatch-receipt-box--green"
                                    >
                                      <div class="text-caption text-success mb-1">
                                        Số tiền
                                      </div>
                                      <div class="text-subtitle-1 font-weight-bold text-success">
                                        {{ formatMoney(row.total_amount) }}
                                      </div>
                                    </VSheet>
                                  </VCol>
                                </VRow>
                              </div>
                            </div>
                          </VExpandTransition>
                        </td>
                      </tr>
                    </template>
                  </tbody>
                </VTable>
              </VSheet>
            </div>

            <!-- Tab 3: Lịch sử xuất hàng -->
            <div v-else-if="activeTab === 'shipments'">
              <VSheet
                rounded="lg"
                border
                class="overflow-x-auto"
              >
                <div
                  v-if="!shipmentHistoryRows.length"
                  class="text-center py-8 text-medium-emphasis"
                >
                  Chưa có đợt xuất hàng nào.
                </div>
                <VTable
                  v-else
                  class="dispatch-stock-table text-no-wrap"
                >
                  <thead>
                    <tr>
                      <th>Mã phiếu</th>
                      <th>Ngày xuất</th>
                      <th>Sản phẩm</th>
                      <th>SKU</th>
                      <th class="text-end">
                        Số lượng
                      </th>
                      <th class="text-end">
                        Tiền SP
                      </th>
                      <th class="text-end">
                        Tiền DV
                      </th>
                      <th class="text-end">
                        Giảm giá
                      </th>
                      <th class="text-end">
                        Điều chỉnh
                      </th>
                      <th class="text-end">
                        Phí giao hàng
                      </th>
                      <th class="text-end">
                        Tổng phiếu
                      </th>
                      <th>Người xuất</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr
                      v-for="row in shipmentHistoryRows"
                      :key="row.shipment_id"
                    >
                      <td class="font-weight-bold text-high-emphasis">
                        {{ row.shipment_code }}
                      </td>
                      <td>
                        <div class="font-weight-medium text-body-2">
                          {{ formatDateLines(row.dispatched_at).date }}
                        </div>
                        <div
                          v-if="formatDateLines(row.dispatched_at).time"
                          class="text-caption text-medium-emphasis"
                        >
                          {{ formatDateLines(row.dispatched_at).time }}
                        </div>
                      </td>
                      <td class="font-weight-medium">
                        {{ row.product_summary }}
                      </td>
                      <td class="text-body-2">
                        {{ row.sku_summary }}
                      </td>
                      <td class="text-end font-weight-semibold">
                        {{ formatStockNumber(row.total_quantity) }}
                      </td>
                      <td class="text-end font-weight-medium">
                        {{ formatMoney(row.product_amount) }}
                      </td>
                      <td class="text-end font-weight-semibold text-primary">
                        {{ formatMoney(row.service_fee) }}
                      </td>
                      <td class="text-end font-weight-medium text-error">
                        -{{ formatMoney(row.discount_amount || 0) }}
                      </td>
                      <td class="text-end text-medium-emphasis">
                        {{ formatMoney(row.adjustment_amount || 0) }}
                      </td>
                      <td class="text-end font-weight-medium">
                        {{ formatMoney(row.shipping_fee) }}
                      </td>
                      <td class="text-end font-weight-bold text-high-emphasis">
                        {{ formatMoney(row.total_amount) }}
                      </td>
                      <td class="text-body-2">
                        {{ row.dispatcher_name || '—' }}
                      </td>
                    </tr>
                  </tbody>
                </VTable>
              </VSheet>
            </div>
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

.dispatch-kpi-card--purple {
  background-color: rgba(124, 58, 237, 0.04);
}

.dispatch-estimate-bar {
  background-color: rgba(var(--v-theme-on-surface), 0.03);
}

.dispatch-receipt-detail-row {
  background-color: rgba(var(--v-theme-on-surface), 0.015);
}

.dispatch-receipt-detail-cell {
  height: auto !important;
  padding: 0 !important;
  border-bottom: none !important;
}

.dispatch-receipt-detail-cell--open {
  border-bottom: thin solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.dispatch-chevron {
  transition: transform 0.2s ease;
}

.dispatch-chevron--open {
  transform: rotate(180deg);
}

.dispatch-receipt-action-btn {
  min-inline-size: 160px;
}

.dispatch-receipt-action-btn--confirmed {
  pointer-events: none;
}

.dispatch-receipt-box {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.dispatch-receipt-box--blue {
  background-color: rgba(var(--v-theme-primary), 0.05);
  border-color: rgba(var(--v-theme-primary), 0.16) !important;
}

.dispatch-receipt-box--green {
  background-color: rgba(var(--v-theme-success), 0.06);
  border-color: rgba(var(--v-theme-success), 0.2) !important;
}

.dispatch-stock-table thead th {
  font-size: 0.78rem;
  font-weight: 600;
  white-space: nowrap;
}
</style>
