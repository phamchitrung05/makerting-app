/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable điều phối state & thao tác API cho `CustomerStockDispatchDialog`.
 * =====================================================================
 *
 * Tách logic nạp ngữ cảnh xuất kho, tính toán tạm tính tiền hàng/dịch vụ,
 * tạo đồng thời phiếu giao (`Shipping`) + phiếu thu chờ XN (`Payment`) và
 * xác nhận thu tiền khỏi Vue template theo chuẩn `composables/`.
 *
 * CÁC HÀM EXPORT:
 * - useCustomerStockDispatch({ stock, onDispatched }): trả về state reactive và actions.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Ref/getter `stock` và callback `onDispatched`.
 * - OUTPUT: State loading/submitting/rows/summary + `loadAll`, `submitDispatch`, `confirmDispatchReceipt`, `resetState`.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, ref, shallowRef, toValue } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import { paymentApi } from '@modules/Payment/resources/js/services/paymentApi'
import { shippingApi } from '@modules/Shipping/resources/js/services/shippingApi'
import { customerStockApi } from '../services/customerStockApi'
import { getDispatchCustomerInitials } from '../utils/customerStockDispatchHelpers'

/**
 * CHỨC NĂNG: Khởi tạo stateful composable phục vụ hộp thoại Xuất hàng ký gửi cho khách.
 * INPUT: { stock: Ref|Function, onDispatched: Function }.
 * OUTPUT: Object chứa reactive state, computed totals và actions gọi API.
 */
export function useCustomerStockDispatch({ stock, onDispatched }) {
  const snackbar = useSnackbar()

  const loading = shallowRef(false)
  const submitting = shallowRef(false)
  const busyReceiptId = shallowRef(null)

  const contextData = ref(null)
  const stockRows = ref([])

  let loadController = null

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
    const targetStock = toValue(stock)

    return getDispatchCustomerInitials(customer.value?.name || targetStock?.customer_name)
  })

  const totalDispatchQty = computed(() =>
    stockRows.value.reduce((sum, row) => sum + Math.max(0, Number(row.dispatch_qty) || 0), 0),
  )

  const estimatedProductAmount = computed(() =>
    stockRows.value.reduce((sum, row) => sum + (Math.max(0, Number(row.dispatch_qty) || 0) * Number(row.unit_price || 0)), 0),
  )

  const estimatedServiceAmount = computed(() =>
    stockRows.value.reduce((sum, row) => sum + (Math.max(0, Number(row.dispatch_qty) || 0) * Number(row.service_fee_per_unit || 0)), 0),
  )

  const estimatedSubtotal = computed(() => estimatedProductAmount.value + estimatedServiceAmount.value)

  /**
   * CHỨC NĂNG: Giới hạn số lượng xuất lần này của một dòng lô trong `[0, remaining_qty]`.
   */
  function updateDispatchQty(row, rawValue) {
    const maxQty = Math.max(0, Number(row.remaining_qty || 0))
    const parsed = Math.floor(Number(rawValue || 0))

    row.dispatch_qty = Number.isFinite(parsed) ? Math.min(maxQty, Math.max(0, parsed)) : 0
  }

  /**
   * CHỨC NĂNG: Nạp ngữ cảnh kho ký gửi, đơn nguồn và danh sách đợt xuất/phiếu thu.
   */
  async function loadAll({ silent = false } = {}) {
    const targetStock = toValue(stock)
    if (!targetStock?.id)
      return

    if (loadController)
      loadController.abort()

    const controller = new AbortController()

    loadController = controller
    if (!silent && !contextData.value)
      loading.value = true

    try {
      const ctx = await customerStockApi.dispatchContext(targetStock.id, { signal: controller.signal })

      contextData.value = ctx
      stockRows.value = (ctx?.items || []).map(row => ({
        ...row,
        dispatch_qty: 0,
      }))
    } catch (error) {
      if (!isAbortError(error))
        snackbar.error(firstErrorMessage(error))
    } finally {
      if (loadController === controller)
        loading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tạo đợt xuất hàng (`Shipping`) và tự động tạo phiếu thu chờ xác nhận (`Payment`).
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

    const targetStock = toValue(stock)
    const receiptAmount = Math.round(estimatedSubtotal.value * 100) / 100

    submitting.value = true
    try {
      const createdShipment = await shippingApi.create({
        shipment_type: 'consignment_dispatch',
        customer_id: customer.value?.id || targetStock?.customer_id || undefined,
        order_id: order.value?.id || targetStock?.order_id || undefined,
        shipping_method: order.value?.shipping_method || undefined,
        shipping_method_id: order.value?.shipping_method_id || undefined,
        shipping_driver_id: order.value?.shipping_driver_id || undefined,
        driver_name: order.value?.driver_name || undefined,
        driver_phone: order.value?.driver_phone || undefined,
        driver_vehicle_plate: order.value?.driver_vehicle_plate || undefined,
        carrier_name: null,
        shipping_fee: 0,
        status: 'dispatched',
        note: null,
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
          // Giữ phiếu xuất kho thành công; nhân viên vẫn có thể xác nhận ở tab Phiếu thu.
        }
      }

      snackbar.success(
        createdPaymentCode
          ? `Đã tạo đợt xuất hàng ${createdShipment.shipment_code} và phiếu thu ${createdPaymentCode}`
          : `Đã tạo đợt xuất hàng ${createdShipment.shipment_code}`,
      )

      await loadAll({ silent: true })
      onDispatched?.(createdShipment)
    } catch (error) {
      snackbar.error(firstErrorMessage(error))
    } finally {
      submitting.value = false
    }
  }

  /**
   * CHỨC NĂNG: Xác nhận lần xuất hàng đã thu tiền (`confirmed`).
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
      onDispatched?.()
    } catch (error) {
      snackbar.error(firstErrorMessage(error))
    } finally {
      busyReceiptId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Đặt lại state khi đóng dialog.
   */
  function resetState() {
    contextData.value = null
    stockRows.value = []
  }

  onBeforeUnmount(() => {
    if (loadController)
      loadController.abort()
  })

  return {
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
  }
}
