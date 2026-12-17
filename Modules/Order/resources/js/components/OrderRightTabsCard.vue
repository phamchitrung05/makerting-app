<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel cột phải gồm 2 tab Thông tin đơn hàng & Thông tin giao hàng.
  =====================================================================

  Hiển thị mã đơn, selector Loại đơn hàng (`Hàng lấy 1 lần` | `Hàng ký gửi`),
  ngày dự kiến giao và ghi chú ở Tab 1; Phương thức vận chuyển động + nút `+`,
  Tài xế / Nhà xe + nút `+`, mã vận đơn và địa chỉ khách ở Tab 2.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - resolvedOrderTypeItems / resolvedShippingMethodItems / resolvedDriverItems.
  - onShippingMethodChange / onDriverChange / handleQuickMethodCreated / handleQuickDriverCreated.
  - focusFirstInvalidTab(invalidIds): chuyển tab chứa trường lỗi đầu tiên.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `form`, props `orderTypeItems`, `shippingMethodItems`,
            `shippingDriverItems`, `stockLocked`, `errors`, `disabled`.
  - OUTPUT: Cập nhật trường của `form` và điều hướng tab lỗi khi validate.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref, shallowRef, watch } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { ORDER_TYPE_ITEMS, SHIPPING_METHOD_ITEMS } from '../data/orderStaticData'
import OrderQuickShippingDriverDialog from './dialogs/OrderQuickShippingDriverDialog.vue'

const props = defineProps({
  orderTypeItems: { type: Array, default: () => [] },
  shippingMethodItems: { type: Array, default: () => [] },
  shippingDriverItems: { type: Array, default: () => [] },
  stockLocked: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderRightTabsCard' })

const { dateFormat, flatpickrDateFormat, ensureSiteDateFormat } = useSiteDateFormat()
const activeTab = shallowRef('order')
const quickDriverDialog = shallowRef(false)

onMounted(() => {
  ensureSiteDateFormat()
})

const SHIPPING_ERROR_KEYS = [
  'shipping_method',
  'shipping_method_id',
  'shipping_driver_id',
  'shipping_tracking_code',
  'customer_address',
]

const ORDER_ERROR_KEYS = ['order_code', 'order_type', 'delivery_type', 'expected_delivery_at', 'note']

const resolvedOrderTypeItems = computed(() => {
  if (Array.isArray(props.orderTypeItems) && props.orderTypeItems.length) {
    return props.orderTypeItems.map(item => ({
      label: item.label,
      value: item.value,
    }))
  }

  return ORDER_TYPE_ITEMS
})

const resolvedShippingMethodItems = computed(() => {
  const source = Array.isArray(props.shippingMethodItems) && props.shippingMethodItems.length
    ? props.shippingMethodItems.map(item => ({
      id: item.id ? Number(item.id) : null,
      code: item.code || item.value,
      value: item.code || item.value,
      label: item.name || item.label,
      group_type: item.group_type || item.value,
      default_fee: Number(item.default_fee || 0),
      requires_driver: item.requires_driver !== false,
    }))
    : SHIPPING_METHOD_ITEMS.map(item => ({
      id: null,
      code: item.value,
      value: item.value,
      label: item.label,
      group_type: item.value,
      default_fee: 0,
      requires_driver: item.value !== 'pickup',
    }))

  const currentCode = String(form.value?.shipping_method || '').trim()
  if (currentCode && !source.some(item => item.value === currentCode)) {
    source.push({
      id: form.value?.shipping_method_id ? Number(form.value.shipping_method_id) : null,
      code: currentCode,
      value: currentCode,
      label: form.value?.shipping_method_name || currentCode,
      group_type: 'local_courier',
      default_fee: 0,
      requires_driver: true,
    })
  }

  return source
})

const selectedMethodOption = computed(() => {
  const currentId = form.value?.shipping_method_id ? Number(form.value.shipping_method_id) : null
  const currentCode = String(form.value?.shipping_method || '').trim()

  return resolvedShippingMethodItems.value.find(item => (
    (currentId && item.id === currentId) || item.value === currentCode
  )) || null
})

const showDriverSelector = computed(() => selectedMethodOption.value?.requires_driver !== false)

const resolvedDriverItems = computed(() => {
  const methodId = selectedMethodOption.value?.id || null

  const rows = (Array.isArray(props.shippingDriverItems) ? props.shippingDriverItems : []).map(driver => ({
    id: Number(driver.id),
    shipping_method_id: driver.shipping_method_id ? Number(driver.shipping_method_id) : null,
    name: String(driver.name || ''),
    phone: String(driver.phone || ''),
    title: [driver.name, driver.phone].filter(Boolean).join(' • '),
    searchText: `${driver.name || ''} ${driver.phone || ''}`.toLowerCase(),
    matchesMethod: Boolean(methodId && Number(driver.shipping_method_id) === Number(methodId)),
  }))

  const currentDriverId = form.value?.shipping_driver_id ? Number(form.value.shipping_driver_id) : null
  if (currentDriverId && !rows.some(d => d.id === currentDriverId)) {
    rows.unshift({
      id: currentDriverId,
      shipping_method_id: methodId,
      name: form.value?.driver_name || `Tài xế #${currentDriverId}`,
      phone: form.value?.driver_phone || '',
      title: [form.value?.driver_name || `Tài xế #${currentDriverId}`, form.value?.driver_phone].filter(Boolean).join(' • '),
      searchText: `${form.value?.driver_name || ''} ${form.value?.driver_phone || ''}`.toLowerCase(),
      matchesMethod: true,
    })
  }

  return [...rows].sort((a, b) => {
    if (a.matchesMethod !== b.matchesMethod)
      return a.matchesMethod ? -1 : 1
    if ((a.shipping_method_id === null) !== (b.shipping_method_id === null))
      return a.shipping_method_id === null ? -1 : 1

    return a.name.localeCompare(b.name, 'vi')
  })
})

const hasOrderTabError = computed(() =>
  ORDER_ERROR_KEYS.some(key => Boolean(props.errors?.[key])),
)

const hasShippingTabError = computed(() =>
  SHIPPING_ERROR_KEYS.some(key => Boolean(props.errors?.[key])),
)

/**
 * CHỨC NĂNG: Bộ lọc tìm kiếm tài xế theo tên hoặc SĐT.
 */
function filterDriverOption(_itemTitle, queryText, item) {
  const cleanQuery = String(queryText || '').trim().toLowerCase()
  if (!cleanQuery)
    return true

  return String(item?.raw?.searchText || '').includes(cleanQuery)
}

/**
 * CHỨC NĂNG: Đồng bộ `shipping_method`, `shipping_method_id` khi đổi phương thức.
 */
function onShippingMethodChange(nextCode) {
  const matched = resolvedShippingMethodItems.value.find(item => item.value === nextCode) || null

  form.value.shipping_method = nextCode || 'express'
  form.value.shipping_method_id = matched?.id ?? null

  if (matched && !matched.requires_driver) {
    form.value.shipping_driver_id = null
    form.value.driver_name = ''
    form.value.driver_phone = ''
    form.value.driver_vehicle_plate = ''
  }
}

/**
 * CHỨC NĂNG: Đồng bộ ID & thông tin snapshot tài xế khi chọn hoặc bỏ chọn tài xế.
 */
function onDriverChange(driverId) {
  if (!driverId) {
    form.value.shipping_driver_id = null
    form.value.driver_name = ''
    form.value.driver_phone = ''
    form.value.driver_vehicle_plate = ''

    return
  }

  const matched = resolvedDriverItems.value.find(item => item.id === Number(driverId)) || null
  form.value.shipping_driver_id = Number(driverId)
  if (matched) {
    form.value.driver_name = matched.name || ''
    form.value.driver_phone = matched.phone || ''
    form.value.driver_vehicle_plate = ''
  }
}

/**
 * CHỨC NĂNG: Tự chọn và ghi snapshot tài xế vừa thêm nhanh từ dialog `+`.
 */
function handleQuickDriverCreated(created) {
  if (!created)
    return

  form.value.shipping_driver_id = created.id ? Number(created.id) : null
  form.value.driver_name = created.name || ''
  form.value.driver_phone = created.phone || ''
  form.value.driver_vehicle_plate = ''
}

watch(
  resolvedShippingMethodItems,
  items => {
    if (!form.value || form.value.shipping_method_id)
      return

    const currentCode = String(form.value.shipping_method || 'express').trim()
    const match = items.find(item => item.value === currentCode && item.id)
    if (match)
      form.value.shipping_method_id = match.id
  },
  { immediate: true },
)

watch(
  () => props.errors,
  err => {
    if (!err || typeof err !== 'object')
      return

    if (!hasOrderTabError.value && hasShippingTabError.value)
      activeTab.value = 'shipping'
    else if (hasOrderTabError.value)
      activeTab.value = 'order'
  },
  { deep: true },
)

function focusFirstInvalidTab(invalidIds = []) {
  const shippingIds = new Set(['order-shipping-method', 'order-shipping-driver', 'order-shipping-tracking-code', 'order-customer-address'])
  const orderIds = new Set(['order-code', 'order-type', 'order-expected-delivery-at', 'app-picker-field-order-expected-delivery-at', 'order-note'])

  if (invalidIds.some(id => orderIds.has(String(id)))) {
    activeTab.value = 'order'

    return
  }

  if (invalidIds.some(id => shippingIds.has(String(id))))
    activeTab.value = 'shipping'
}

defineExpose({ focusFirstInvalidTab })
</script>

<template>
  <VCard>
    <VTabs
      v-model="activeTab"
      bg-color="transparent"
      color="primary"
      grow
    >
      <VTab value="order">
        <VIcon
          icon="tabler-file-invoice"
          size="18"
          class="me-2"
        />
        <span>Thông tin đơn hàng</span>
        <VBadge
          v-if="hasOrderTabError"
          dot
          color="error"
          inline
          class="ms-2"
        />
      </VTab>

      <VTab value="shipping">
        <VIcon
          icon="tabler-truck-delivery"
          size="18"
          class="me-2"
        />
        <span>Thông tin giao hàng</span>
        <VBadge
          v-if="hasShippingTabError"
          dot
          color="error"
          inline
          class="ms-2"
        />
      </VTab>
    </VTabs>

    <VDivider />

    <VWindow
      v-model="activeTab"
      :touch="false"
    >
      <!-- Tab 1: Thông tin đơn hàng -->
      <VWindowItem
        value="order"
        eager
      >
        <VCardText>
          <VRow>
            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Mã đơn hàng
              </VLabel>
              <AppTextField
                id="order-code"
                v-model="form.order_code"
                placeholder="Tự động sau khi lưu"
                maxlength="40"
                readonly
                :disabled="disabled"
                :error-messages="props.errors.order_code"
              />
            </VCol>

            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Loại đơn hàng<span class="text-error ms-1">*</span>
              </VLabel>
              <AppSelect
                id="order-type"
                v-model="form.order_type"
                :items="resolvedOrderTypeItems"
                item-title="label"
                item-value="value"
                :disabled="disabled || stockLocked"
                :hint="form.order_type === 'consignment' ? 'Khi đơn Hoàn thành, sản phẩm sẽ tự nhập vào Kho ký gửi để lấy nhiều đợt.' : 'Đơn giao hết 1 lần, không đưa vào Kho ký gửi.'"
                persistent-hint
                :rules="[v => !!v || 'Vui lòng chọn loại đơn hàng']"
                :error-messages="props.errors.order_type"
              />
            </VCol>

            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Ngày dự kiến giao<span class="text-error ms-1">*</span>
              </VLabel>
              <AppDateTimePicker
                id="order-expected-delivery-at"
                v-model="form.expected_delivery_at"
                :placeholder="dateFormat"
                :config="{ dateFormat: flatpickrDateFormat }"
                append-inner-icon="tabler-calendar"
                clearable
                :disabled="disabled"
                :rules="[v => !!v || 'Vui lòng chọn ngày dự kiến giao']"
                :error-messages="props.errors.expected_delivery_at"
              />
            </VCol>

            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Ghi chú đơn hàng
              </VLabel>
              <AppTextarea
                id="order-note"
                v-model="form.note"
                placeholder="Nhập ghi chú đơn hàng..."
                rows="3"
                auto-grow
                :disabled="disabled"
                :error-messages="props.errors.note"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VWindowItem>

      <!-- Tab 2: Thông tin giao hàng -->
      <VWindowItem
        value="shipping"
        eager
      >
        <VCardText>
          <VRow>
            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Phương thức vận chuyển<span class="text-error ms-1">*</span>
              </VLabel>
              <AppSelect
                id="order-shipping-method"
                :model-value="form.shipping_method"
                :items="resolvedShippingMethodItems"
                item-title="label"
                item-value="value"
                :disabled="disabled"
                :rules="[v => !!v || 'Vui lòng chọn phương thức vận chuyển']"
                :error-messages="props.errors.shipping_method || props.errors.shipping_method_id"
                @update:model-value="onShippingMethodChange"
              />
            </VCol>

            <VCol
              v-if="showDriverSelector"
              cols="12"
            >
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Tài xế / Nhà xe
              </VLabel>
              <div class="d-flex align-start gap-2">
                <AppAutocomplete
                  id="order-shipping-driver"
                  :model-value="form.shipping_driver_id"
                  :items="resolvedDriverItems"
                  item-title="title"
                  item-value="id"
                  placeholder="Tìm theo tên hoặc SĐT..."
                  :custom-filter="filterDriverOption"
                  clearable
                  class="flex-grow-1"
                  :disabled="disabled"
                  :error-messages="props.errors.shipping_driver_id"
                  @update:model-value="onDriverChange"
                >
                  <template #item="{ props: itemProps, item }">
                    <VListItem
                      v-bind="itemProps"
                      :title="item.raw.name"
                      :subtitle="item.raw.phone || ''"
                    />
                  </template>
                </AppAutocomplete>
                <VTooltip location="top">
                  <template #activator="{ props: tooltipProps }">
                    <VBtn
                      v-bind="tooltipProps"
                      icon="tabler-plus"
                      variant="tonal"
                      color="primary"
                      size="small"
                      rounded="md"
                      class="mt-1"
                      :disabled="disabled"
                      @click="quickDriverDialog = true"
                    />
                  </template>
                  <span>Thêm nhanh tài xế / nhà xe</span>
                </VTooltip>
              </div>

              <div
                v-if="form.driver_name || form.driver_phone"
                class="d-flex flex-wrap align-center gap-2 mt-2 text-caption text-medium-emphasis"
              >
                <VIcon
                  icon="tabler-id-badge-2"
                  size="15"
                  color="primary"
                />
                <span class="font-weight-medium text-high-emphasis">{{ form.driver_name }}</span>
                <span v-if="form.driver_phone">• {{ form.driver_phone }}</span>
              </div>
            </VCol>

            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Mã giao hàng nhanh
              </VLabel>
              <AppTextField
                id="order-shipping-tracking-code"
                v-model="form.shipping_tracking_code"
                placeholder="Nhập mã giao hàng nhanh (nếu có)..."
                maxlength="100"
                :disabled="disabled"
                :error-messages="props.errors.shipping_tracking_code"
              />
            </VCol>

            <VCol cols="12">
              <VLabel class="mb-1 text-body-2 font-weight-medium">
                Địa chỉ giao hàng (theo khách hàng)
              </VLabel>
              <AppTextarea
                id="order-customer-address"
                :model-value="form.customer_address || ''"
                placeholder="Địa chỉ sẽ tự động lấy từ hồ sơ khách hàng liên kết..."
                rows="2"
                auto-grow
                readonly
                hint="Đơn hàng liên kết trực tiếp hồ sơ Khách hàng để đồng bộ địa chỉ."
                persistent-hint
              />
            </VCol>
          </VRow>
        </VCardText>
      </VWindowItem>
    </VWindow>

    <OrderQuickShippingDriverDialog
      v-model="quickDriverDialog"
      :shipping-method-items="resolvedShippingMethodItems.filter(m => Boolean(m.id))"
      :default-method-id="selectedMethodOption?.id || null"
      @created="handleQuickDriverCreated"
    />
  </VCard>
</template>
