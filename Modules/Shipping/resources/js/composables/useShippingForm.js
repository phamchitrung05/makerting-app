/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable quản lý state, gợi ý & submit cho `ShippingForm`.
 * =====================================================================
 *
 * Tách toàn bộ logic gọi API lookup khách/đơn/lô ký gửi, nạp prefill, khóa
 * bảo vệ khi `is_stock_deducted = true`, thêm/sửa/xóa dòng hàng và build payload
 * ra khỏi component `ShippingForm.vue`.
 *
 * CÁC HÀM/COMPUTED TRONG FILE:
 * - loadCustomerSuggestions() / loadOrderSuggestions() / refreshAvailableStocks().
 * - handleCustomerChange() / copyCustomerToRecipient() / handleOrderSelect().
 * - addStockRow() / addAllAvailableStocks() / addManualItem() / updateItem() / removeItem().
 * - updateFormField() / syncFormState() / submit().
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : `props` của `ShippingForm` và hàm `emit`.
 * - OUTPUT: State reactive, computed và các handler chuẩn hóa.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { toShipmentDateTimeLocal } from '../data/shippingStaticData'
import { shippingApi } from '../services/shippingApi'

function createInitialFormState() {
  return {
    shipment_code: '',
    shipment_type: 'consignment_dispatch',
    customer_id: null,
    order_id: null,
    shipping_method: 'local_courier',
    shipping_method_id: null,
    shipping_driver_id: null,
    driver_name: '',
    driver_phone: '',
    driver_vehicle_plate: '',
    carrier_name: '',
    tracking_code: '',
    recipient_name: '',
    recipient_phone: '',
    shipping_address: '',
    shipping_fee: 0,
    status: 'dispatched',
    expected_at: '',
    note: '',
    proof_media_ids: [],
    items: [],
  }
}

export function useShippingForm(props, emit) {
  const formRef = ref(null)
  const form = ref(createInitialFormState())

  const customerOptions = ref([])
  const customerSearch = shallowRef('')
  const loadingCustomers = shallowRef(false)
  const selectedCustomer = ref(null)

  const orderOptions = ref([])
  const orderSearch = shallowRef('')
  const loadingOrders = shallowRef(false)

  const availableStocks = ref([])
  const loadingStocks = shallowRef(false)
  const pickStockId = shallowRef(null)

  let customerDebounce = null
  let orderDebounce = null
  let hydrating = false

  const isEdit = computed(() => props.mode === 'edit')
  const isStockLocked = computed(() => Boolean(props.initialData?.is_stock_deducted))
  const isConsignment = computed(() => form.value.shipment_type === 'consignment_dispatch')

  const totalQty = computed(() =>
    form.value.items.reduce((sum, row) => sum + Math.max(0, Number(row.quantity) || 0), 0),
  )

  const createStatuses = computed(() =>
    (props.statusOptions || []).filter(opt => !['returned', 'cancelled'].includes(opt.value)),
  )

  const selectableStatuses = computed(() => {
    if (!isEdit.value)
      return createStatuses.value

    if (isStockLocked.value)
      return (props.statusOptions || []).filter(opt => opt.value !== 'pending')

    return props.statusOptions || []
  })

  const unusedStocks = computed(() => {
    const usedIds = new Set(form.value.items.map(r => Number(r.customer_stock_id)).filter(Boolean))

    return availableStocks.value.filter(s => !usedIds.has(Number(s.id)))
  })

  function updateFormField(field, value) {
    form.value[field] = value
  }

  function updateItem(idx, patch) {
    if (!form.value.items[idx])
      return

    form.value.items[idx] = { ...form.value.items[idx], ...patch }
  }

  async function loadCustomerSuggestions(q = '') {
    loadingCustomers.value = true
    try {
      const res = await shippingApi.lookupCustomers({ q })
      const rows = Array.isArray(res?.items) ? res.items : []

      if (selectedCustomer.value && !rows.some(c => Number(c.id) === Number(selectedCustomer.value.id)))
        rows.unshift(selectedCustomer.value)

      customerOptions.value = rows
    } catch {
      // Giữ nguyên danh sách hiện tại nếu mạng chập chờn.
    } finally {
      loadingCustomers.value = false
    }
  }

  async function loadOrderSuggestions(q = '') {
    loadingOrders.value = true
    try {
      const res = await shippingApi.lookupOrders({
        q,
        customer_id: form.value.customer_id || undefined,
      })

      orderOptions.value = Array.isArray(res?.items) ? res.items : []
    } catch {
      // Giữ nguyên danh sách đơn hiện có.
    } finally {
      loadingOrders.value = false
    }
  }

  async function refreshAvailableStocks() {
    if (!form.value.customer_id) {
      availableStocks.value = []

      return
    }

    loadingStocks.value = true
    try {
      const res = await shippingApi.lookupContext({
        customer_id: form.value.customer_id,
      })

      availableStocks.value = Array.isArray(res?.available_stocks) ? res.available_stocks : []
    } catch {
      availableStocks.value = []
    } finally {
      loadingStocks.value = false
    }
  }

  async function handleCustomerChange(customerId) {
    if (hydrating)
      return

    const found = customerOptions.value.find(c => Number(c.id) === Number(customerId)) || null

    selectedCustomer.value = found
    if (found) {
      if (!form.value.recipient_name)
        form.value.recipient_name = found.name || ''
      if (!form.value.recipient_phone)
        form.value.recipient_phone = found.phone || ''
      if (!form.value.shipping_address)
        form.value.shipping_address = found.address || ''
    }

    if (isConsignment.value && !isStockLocked.value)
      form.value.items = []

    await Promise.all([refreshAvailableStocks(), loadOrderSuggestions()])
  }

  function copyCustomerToRecipient() {
    if (!selectedCustomer.value)
      return

    form.value.recipient_name = selectedCustomer.value.name || ''
    form.value.recipient_phone = selectedCustomer.value.phone || ''
    form.value.shipping_address = selectedCustomer.value.address || ''
  }

  function addStockRow(stock) {
    if (!stock?.id)
      return

    const exists = form.value.items.some(row => Number(row.customer_stock_id) === Number(stock.id))
    if (exists)
      return

    form.value.items.push({
      customer_stock_id: stock.id,
      stock_remaining_qty: Number(stock.remaining_qty || 0),
      order_id: stock.order_id,
      order_code: stock.order_code,
      order_item_id: stock.order_item_id,
      product_name: stock.product_name,
      variant_name: stock.variant_name || '',
      sku: stock.sku || '',
      unit: stock.unit || 'cái',
      quantity: Math.max(1, Number(stock.remaining_qty || 1)),
      note: '',
    })

    pickStockId.value = null
  }

  function pickStockById(stockId) {
    const target = unusedStocks.value.find(s => Number(s.id) === Number(stockId))

    addStockRow(target)
  }

  function addAllAvailableStocks() {
    unusedStocks.value.forEach(stock => addStockRow(stock))
  }

  function addManualItem() {
    form.value.items.push({
      customer_stock_id: null,
      order_id: form.value.order_id || null,
      order_item_id: null,
      product_name: '',
      variant_name: '',
      sku: '',
      unit: 'cái',
      quantity: 1,
      note: '',
    })
  }

  function mapOrderItemRow(item, orderId) {
    return {
      customer_stock_id: null,
      order_id: orderId,
      order_item_id: item.order_item_id,
      product_name: item.product_name,
      variant_name: item.variant_name || '',
      sku: item.sku || '',
      unit: item.unit || 'cái',
      quantity: Math.max(1, Number(item.quantity || 1)),
      note: '',
    }
  }

  function handleOrderSelect(orderId) {
    if (hydrating || !orderId)
      return

    const order = orderOptions.value.find(o => Number(o.id) === Number(orderId))
    if (!order)
      return

    if (!form.value.customer_id && order.customer) {
      selectedCustomer.value = order.customer
      if (!customerOptions.value.some(c => Number(c.id) === Number(order.customer.id)))
        customerOptions.value.unshift(order.customer)

      form.value.customer_id = order.customer.id
      copyCustomerToRecipient()
    }

    if (!isConsignment.value && !isStockLocked.value && Array.isArray(order.items) && order.items.length)
      form.value.items = order.items.map(item => mapOrderItemRow(item, order.id))

    if (order.shipping_method)
      form.value.shipping_method = order.shipping_method
    if (order.shipping_method_id)
      form.value.shipping_method_id = order.shipping_method_id
    if (order.shipping_driver_id) {
      form.value.shipping_driver_id = order.shipping_driver_id
      form.value.driver_name = order.driver_name || ''
      form.value.driver_phone = order.driver_phone || ''
      form.value.driver_vehicle_plate = order.driver_vehicle_plate || ''
    }
  }

  function removeItem(idx) {
    if (isStockLocked.value)
      return

    form.value.items.splice(idx, 1)
  }

  function syncEditState(d) {
    if (d.customer_id) {
      selectedCustomer.value = {
        id: d.customer_id,
        name: d.customer_name || `Khách #${d.customer_id}`,
        phone: d.customer_phone || '',
        address: d.shipping_address || '',
      }
      if (!customerOptions.value.some(c => Number(c.id) === Number(d.customer_id)))
        customerOptions.value.unshift(selectedCustomer.value)
    }

    form.value = {
      shipment_code: d.shipment_code || '',
      shipment_type: d.shipment_type || 'consignment_dispatch',
      customer_id: d.customer_id || null,
      order_id: d.order_id || null,
      shipping_method: d.shipping_method || 'local_courier',
      shipping_method_id: d.shipping_method_id || null,
      shipping_driver_id: d.shipping_driver_id || null,
      driver_name: d.driver_name || '',
      driver_phone: d.driver_phone || '',
      driver_vehicle_plate: d.driver_vehicle_plate || '',
      carrier_name: d.carrier_name || '',
      tracking_code: d.tracking_code || '',
      recipient_name: d.recipient_name || '',
      recipient_phone: d.recipient_phone || '',
      shipping_address: d.shipping_address || '',
      shipping_fee: Number(d.shipping_fee || 0),
      status: d.status || 'pending',
      expected_at: toShipmentDateTimeLocal(d.expected_at),
      note: d.note || '',
      proof_media_ids: Array.isArray(d.proof_media_ids) ? [...d.proof_media_ids] : [],
      items: Array.isArray(d.items) ? d.items.map(row => ({ ...row })) : [],
    }
  }

  function syncPrefillState(ctx) {
    if (ctx.customer) {
      selectedCustomer.value = ctx.customer
      if (!customerOptions.value.some(c => Number(c.id) === Number(ctx.customer.id)))
        customerOptions.value.unshift(ctx.customer)

      form.value.customer_id = ctx.customer.id
      form.value.recipient_name = ctx.customer.name || ''
      form.value.recipient_phone = ctx.customer.phone || ''
      form.value.shipping_address = ctx.customer.address || ''
    }

    if (ctx.order) {
      form.value.order_id = ctx.order.id
      if (!orderOptions.value.some(o => Number(o.id) === Number(ctx.order.id)))
        orderOptions.value.unshift(ctx.order)
      if (ctx.order.shipping_method)
        form.value.shipping_method = ctx.order.shipping_method
      if (ctx.order.shipping_method_id)
        form.value.shipping_method_id = ctx.order.shipping_method_id
      if (ctx.order.shipping_driver_id) {
        form.value.shipping_driver_id = ctx.order.shipping_driver_id
        form.value.driver_name = ctx.order.driver_name || ''
        form.value.driver_phone = ctx.order.driver_phone || ''
        form.value.driver_vehicle_plate = ctx.order.driver_vehicle_plate || ''
      }
    }

    const stocks = Array.isArray(ctx.available_stocks) ? ctx.available_stocks : []

    availableStocks.value = stocks

    if (ctx.selected_stock) {
      form.value.shipment_type = 'consignment_dispatch'
      form.value.items = []
      addStockRow(ctx.selected_stock)
    } else if (stocks.length > 0) {
      form.value.shipment_type = 'consignment_dispatch'
      form.value.items = []
      stocks.forEach(s => addStockRow(s))
    } else if (ctx.order && ctx.order.order_type === 'one_time') {
      form.value.shipment_type = 'direct_order'
      form.value.items = (ctx.order.items || []).map(item => mapOrderItemRow(item, ctx.order.id))
    }
  }

  function syncFormState() {
    hydrating = true
    try {
      if (isEdit.value && props.initialData) {
        syncEditState(props.initialData)

        return
      }

      if (props.prefillContext)
        syncPrefillState(props.prefillContext)
    } finally {
      hydrating = false
    }
  }

  async function submit() {
    const result = await formRef.value?.validate()
    if (result && !result.valid)
      return

    const payload = {
      shipment_type: form.value.shipment_type,
      customer_id: form.value.customer_id || null,
      order_id: form.value.order_id || null,
      shipping_method: form.value.shipping_method,
      shipping_method_id: form.value.shipping_method_id || null,
      shipping_driver_id: form.value.shipping_driver_id || null,
      driver_name: form.value.driver_name || null,
      driver_phone: form.value.driver_phone || null,
      driver_vehicle_plate: form.value.driver_vehicle_plate || null,
      carrier_name: form.value.carrier_name || null,
      tracking_code: form.value.tracking_code || null,
      recipient_name: form.value.recipient_name || null,
      recipient_phone: form.value.recipient_phone || null,
      shipping_address: form.value.shipping_address || null,
      shipping_fee: Number(form.value.shipping_fee || 0),
      status: form.value.status,
      expected_at: form.value.expected_at || null,
      note: form.value.note || null,
      proof_media_ids: form.value.proof_media_ids,
      items: form.value.items.map(row => ({
        customer_stock_id: isConsignment.value ? row.customer_stock_id : null,
        order_id: row.order_id || form.value.order_id || null,
        order_item_id: row.order_item_id || null,
        product_name: row.product_name || null,
        variant_name: row.variant_name || null,
        sku: row.sku || null,
        unit: row.unit || 'cái',
        quantity: Math.max(1, Number(row.quantity) || 1),
        note: row.note || null,
      })),
    }

    if (!isEdit.value && form.value.shipment_code)
      payload.shipment_code = form.value.shipment_code

    emit('submit', payload)
  }

  watch(customerSearch, val => {
    clearTimeout(customerDebounce)
    customerDebounce = setTimeout(() => {
      loadCustomerSuggestions(val || '')
    }, 250)
  })

  watch(orderSearch, val => {
    clearTimeout(orderDebounce)
    orderDebounce = setTimeout(() => {
      loadOrderSuggestions(val || '')
    }, 250)
  })

  watch(
    () => [props.initialData, props.prefillContext],
    () => {
      syncFormState()
      if (form.value.customer_id)
        refreshAvailableStocks()
    },
    { immediate: true },
  )

  onMounted(() => {
    loadCustomerSuggestions('')
    loadOrderSuggestions('')
  })

  onBeforeUnmount(() => {
    clearTimeout(customerDebounce)
    clearTimeout(orderDebounce)
  })

  return {
    formRef,
    form,
    customerOptions,
    customerSearch,
    loadingCustomers,
    selectedCustomer,
    orderOptions,
    orderSearch,
    loadingOrders,
    loadingStocks,
    pickStockId,
    isEdit,
    isStockLocked,
    isConsignment,
    totalQty,
    selectableStatuses,
    unusedStocks,
    updateFormField,
    updateItem,
    handleCustomerChange,
    copyCustomerToRecipient,
    pickStockById,
    addAllAvailableStocks,
    addManualItem,
    handleOrderSelect,
    removeItem,
    submit,
  }
}
