<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối chọn loại khách hàng (Khách hàng mới / Chọn khách
  hàng có sẵn), hiển thị chi tiết khách hàng đã chọn và nhập khách mới.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { orderApi } from '../services/orderApi'

const props = defineProps({
  mode: { type: String, default: 'create' },
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderCustomerCard' })

const customerMode = shallowRef('existing')
const hasTouchedMode = shallowRef(false)
const customerSearch = shallowRef('')
const customerOptions = ref([])
const cachedSelectedCustomer = ref(null)
const lookupLoading = shallowRef(false)
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()
let debounceTimer = null

function formatDisplayLabel(customer) {
  const name = String(customer?.name || '').trim()
  const phone = String(customer?.phone || '').trim()

  return phone ? `${name} - ${phone}` : name
}

function formatLastOrder(value) {
  return formatDateTime(value, 'Chưa có đơn hàng')
}

const selectedCustomer = computed(() => {
  const cid = Number(form.value?.customer_id || 0)
  if (!cid)
    return null

  const fromOptions = customerOptions.value.find(c => Number(c.id) === cid)
  if (fromOptions)
    return fromOptions

  if (cachedSelectedCustomer.value && Number(cachedSelectedCustomer.value.id) === cid)
    return cachedSelectedCustomer.value

  return {
    id: cid,
    name: form.value.customer_name || `Khách hàng #${cid}`,
    phone: form.value.customer_phone || '',
    address: form.value.customer_address || '',
    note: '',
    is_active: true,
    last_order: null,
  }
})

const mergedCustomerOptions = computed(() => {
  const byId = new Map()
  for (const item of customerOptions.value) {
    if (item?.id) {
      byId.set(Number(item.id), {
        ...item,
        display_label: formatDisplayLabel(item),
        _hiddenInList: false,
      })
    }
  }

  // Giữ thông tin khách hàng đang chọn trong `items` để VSelect luôn hiển thị đúng nhãn ngay cả khi đang lọc từ khóa khác.
  const current = selectedCustomer.value
  if (current?.id && !byId.has(Number(current.id))) {
    byId.set(Number(current.id), {
      ...current,
      display_label: formatDisplayLabel(current),
      _hiddenInList: Boolean(customerSearch.value.trim()),
    })
  }

  return Array.from(byId.values())
})

watch(
  () => [form.value.customer_id, form.value.customer_name, props.mode],
  async ([cid, cname, mode]) => {
    const numId = Number(cid || 0)

    if (!hasTouchedMode.value) {
      if (numId > 0)
        customerMode.value = 'existing'
      else if (mode === 'edit' && cname)
        customerMode.value = 'new'
    }

    if (numId > 0) {
      const fromList = customerOptions.value.find(c => Number(c.id) === numId)
      if (fromList) {
        cachedSelectedCustomer.value = fromList
        if (!form.value.customer_name)
          form.value.customer_name = fromList.name || ''
        if (!form.value.customer_phone)
          form.value.customer_phone = fromList.phone || ''
        if (!form.value.customer_address)
          form.value.customer_address = fromList.address || ''

        return
      }

      const alreadyDetailed = cachedSelectedCustomer.value
        && Number(cachedSelectedCustomer.value.id) === numId
        && cachedSelectedCustomer.value.last_order !== undefined

      if (!alreadyDetailed) {
        try {
          const res = await orderApi.lookupCustomers({ ids: String(numId) })
          if (Array.isArray(res?.items) && res.items[0]) {
            const loaded = res.items[0]

            cachedSelectedCustomer.value = loaded
            if (!form.value.customer_name)
              form.value.customer_name = loaded.name || ''
            if (!form.value.customer_phone)
              form.value.customer_phone = loaded.phone || ''
            if (!form.value.customer_address)
              form.value.customer_address = loaded.address || ''
          }
        } catch {
          // Bỏ qua nếu không tải được chi tiết bổ sung.
        }
      }
    }
    else {
      cachedSelectedCustomer.value = null
    }
  },
  { immediate: true },
)

async function fetchCustomers(keyword = '') {
  lookupLoading.value = true
  try {
    const res = await orderApi.lookupCustomers({ search: keyword, limit: 15 })

    customerOptions.value = Array.isArray(res?.items) ? res.items : []
  } catch {
    customerOptions.value = []
  } finally {
    lookupLoading.value = false
  }
}

function onSearchUpdate(val) {
  customerSearch.value = val || ''
  clearTimeout(debounceTimer)
  debounceTimer = setTimeout(() => {
    fetchCustomers(customerSearch.value)
  }, 250)
}

function onMenuToggle(isOpen) {
  if (!isOpen)
    return

  if (customerSearch.value !== '') {
    customerSearch.value = ''
    fetchCustomers('')
  }
  else if (!customerOptions.value.length) {
    fetchCustomers('')
  }
}

function onModeChange(nextMode) {
  if (!nextMode || nextMode === customerMode.value)
    return

  hasTouchedMode.value = true
  customerMode.value = nextMode

  if (nextMode === 'new') {
    const prevSelected = selectedCustomer.value

    form.value.customer_id = null
    form.value.create_customer = true
    form.value.customer_note = ''
    cachedSelectedCustomer.value = null
    if (prevSelected) {
      form.value.customer_name = ''
      form.value.customer_phone = ''
      if (form.value.customer_address === (prevSelected.address || ''))
        form.value.customer_address = ''
    }

    return
  }

  form.value.create_customer = false
  form.value.customer_note = ''
  if (!form.value.customer_id) {
    form.value.customer_name = ''
    form.value.customer_phone = ''
  }

  if (!customerOptions.value.length)
    fetchCustomers('')
}

function onSelectCustomer(customerId) {
  if (!customerId) {
    form.value.customer_id = null
    form.value.customer_name = ''
    form.value.customer_phone = ''
    cachedSelectedCustomer.value = null

    return
  }

  form.value.customer_id = Number(customerId)
  form.value.create_customer = false

  const matched = mergedCustomerOptions.value.find(c => Number(c.id) === Number(customerId))
  if (matched) {
    cachedSelectedCustomer.value = matched
    form.value.customer_name = matched.name || ''
    form.value.customer_phone = matched.phone || ''
    form.value.customer_address = matched.address || ''
    form.value.customer_note = matched.note || ''
  }
}

onMounted(() => {
  ensureSiteDateFormat()
  fetchCustomers()
})

onBeforeUnmount(() => {
  clearTimeout(debounceTimer)
})
</script>

<template>
  <VCard
    title="Thông tin khách hàng"
    class="mb-6"
  >
    <VCardText>
      <VRow>
        <VCol cols="12">
          <VLabel class="mb-2 d-block text-body-2 font-weight-medium text-high-emphasis">
            Loại khách hàng
          </VLabel>

          <div
            class="customer-type-toggle"
            role="group"
            aria-label="Loại khách hàng"
          >
            <VBtn
              type="button"
              :color="customerMode === 'existing' ? 'primary' : 'default'"
              :variant="customerMode === 'existing' ? 'flat' : 'text'"
              :class="{ 'customer-type-btn--active': customerMode === 'existing' }"
              class="customer-type-btn text-none font-weight-medium px-5"
              :disabled="disabled"
              @click="onModeChange('existing')"
            >
              Chọn khách hàng có sẵn
            </VBtn>
            <VDivider vertical />
            <VBtn
              type="button"
              :color="customerMode === 'new' ? 'primary' : 'default'"
              :variant="customerMode === 'new' ? 'flat' : 'text'"
              :class="{ 'customer-type-btn--active': customerMode === 'new' }"
              class="customer-type-btn text-none font-weight-medium px-5"
              :disabled="disabled"
              @click="onModeChange('new')"
            >
              Khách hàng mới
            </VBtn>
          </div>
        </VCol>

        <template v-if="customerMode === 'existing'">
          <VCol cols="12">
            <VLabel
              for="app-select-order-customer-select"
              class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis"
            >
              Khách hàng<span class="text-error ms-1">*</span>
            </VLabel>

            <AppSelect
              id="order-customer-select"
              :model-value="form.customer_id"
              placeholder="Chọn một tùy chọn"
              :items="mergedCustomerOptions"
              item-title="display_label"
              item-value="id"
              :loading="lookupLoading"
              clearable
              :disabled="disabled"
              :rules="[v => customerMode !== 'existing' || Boolean(v) || 'Vui lòng chọn khách hàng']"
              :error-messages="props.errors.customer_id || props.errors.customer_name"
              @update:menu="onMenuToggle"
              @update:model-value="onSelectCustomer"
            >
              <template #prepend-item>
                <div
                  class="pa-2 pb-1 customer-menu-search"
                  @mousedown.stop
                  @click.stop
                  @keydown.stop
                >
                  <AppTextField
                    v-model="customerSearch"
                    placeholder="Tìm theo tên hoặc SĐT..."
                    density="compact"
                    prepend-inner-icon="tabler-search"
                    clearable
                    hide-details
                    @update:model-value="onSearchUpdate"
                  />
                </div>
                <VDivider class="mb-1" />
              </template>

              <template #item="{ props: itemProps, item }">
                <VListItem
                  v-if="!item.raw._hiddenInList"
                  v-bind="itemProps"
                >
                  <template #subtitle>
                    {{ item.raw.address || 'Chưa cập nhật địa chỉ' }}
                  </template>
                </VListItem>
              </template>

              <template #no-data>
                <div class="px-4 py-3 text-body-2 text-medium-emphasis">
                  Không tìm thấy khách hàng phù hợp
                </div>
              </template>
            </AppSelect>
          </VCol>

          <VCol
            v-if="selectedCustomer"
            cols="12"
            class="pt-1"
          >
            <div class="text-body-2 font-weight-medium text-high-emphasis mb-2">
              Thông tin khách hàng
            </div>

            <div class="customer-detail-box pa-4 rounded-lg">
              <VRow>
                <VCol
                  cols="12"
                  sm="6"
                >
                  <div class="text-caption text-medium-emphasis mb-1">
                    Mã khách hàng
                  </div>
                  <div class="text-body-1 font-weight-semibold text-high-emphasis">
                    #{{ selectedCustomer.id }}
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                >
                  <div class="text-caption text-medium-emphasis mb-1">
                    Họ và tên
                  </div>
                  <div class="text-body-1 font-weight-semibold text-high-emphasis">
                    {{ selectedCustomer.name }}
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                >
                  <div class="text-caption text-medium-emphasis mb-1">
                    Số điện thoại
                  </div>
                  <div class="text-body-1 font-weight-semibold text-high-emphasis">
                    {{ selectedCustomer.phone || 'Chưa cập nhật' }}
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                >
                  <div class="text-caption text-medium-emphasis mb-1">
                    Trạng thái
                  </div>
                  <div>
                    <VChip
                      size="small"
                      variant="tonal"
                      :color="selectedCustomer.is_active === false ? 'secondary' : 'success'"
                      label
                    >
                      {{ selectedCustomer.is_active === false ? 'Ngưng hoạt động' : 'Đang hoạt động' }}
                    </VChip>
                  </div>
                </VCol>

                <VCol cols="12">
                  <div class="text-caption text-medium-emphasis mb-1">
                    Đơn hàng gần nhất
                  </div>
                  <div class="text-body-1 text-high-emphasis">
                    {{ formatLastOrder(selectedCustomer.last_order) }}
                  </div>
                </VCol>

                <VCol cols="12">
                  <div class="text-caption text-medium-emphasis mb-1">
                    Địa chỉ
                  </div>
                  <div class="text-body-1 text-high-emphasis">
                    {{ selectedCustomer.address || 'Chưa cập nhật' }}
                  </div>
                </VCol>

                <VCol cols="12">
                  <div class="text-caption text-medium-emphasis mb-1">
                    Ghi chú
                  </div>
                  <div class="text-body-1 text-high-emphasis">
                    {{ selectedCustomer.note || 'Không có ghi chú' }}
                  </div>
                </VCol>
              </VRow>
            </div>
          </VCol>
        </template>

        <template v-else>
          <VCol
            cols="12"
            md="6"
          >
            <VLabel class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis">
              Họ và tên<span class="text-error ms-1">*</span>
            </VLabel>
            <AppTextField
              v-model="form.customer_name"
              placeholder="Trần Thị Mai"
              maxlength="191"
              :disabled="disabled"
              :rules="[v => customerMode !== 'new' || !!(v && v.trim()) || 'Vui lòng nhập họ và tên']"
              :error-messages="props.errors.customer_name"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <VLabel class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis">
              Số điện thoại<span class="text-error ms-1">*</span>
            </VLabel>
            <AppTextField
              v-model="form.customer_phone"
              placeholder="0901 234 567"
              maxlength="30"
              :disabled="disabled"
              :rules="[v => customerMode !== 'new' || !form.create_customer || !!(v && v.trim()) || 'Vui lòng nhập số điện thoại']"
              :error-messages="props.errors.customer_phone"
            />
          </VCol>

          <VCol cols="12">
            <VLabel class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis">
              Địa chỉ
            </VLabel>
            <AppTextarea
              v-model="form.customer_address"
              placeholder="123 Lê Lợi, TP. Quy Nhơn, Bình Định"
              rows="2"
              auto-grow
              :disabled="disabled"
              :error-messages="props.errors.customer_address"
            />
          </VCol>

          <VCol cols="12">
            <VLabel class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis">
              Ghi chú khách hàng
            </VLabel>
            <AppTextarea
              v-model="form.customer_note"
              placeholder="Nhập ghi chú về khách hàng..."
              rows="3"
              auto-grow
              :disabled="disabled"
              :error-messages="props.errors.customer_note"
            />
          </VCol>
        </template>
      </VRow>
    </VCardText>
  </VCard>
</template>

<style scoped>
.customer-type-toggle {
  display: inline-flex;
  overflow: hidden;
  align-items: stretch;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 8px;
  background-color: rgb(var(--v-theme-surface));
  block-size: 40px;
}

.customer-type-toggle :deep(.customer-type-btn) {
  border-radius: 0 !important;
  block-size: 100%;
  box-shadow: none !important;
  letter-spacing: normal;
}

.customer-type-toggle :deep(.customer-type-btn:not(.customer-type-btn--active)) {
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
}

.customer-menu-search {
  position: sticky;
  z-index: 2;
  background-color: rgb(var(--v-theme-surface));
  inset-block-start: 0;
}

.customer-detail-box {
  border: 1px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.6));
  background-color: rgba(var(--v-theme-on-surface), 0.03);
}
</style>
