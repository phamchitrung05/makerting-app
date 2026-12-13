<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối thông tin khách hàng & địa chỉ giao nhận cho OrderForm.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import { orderApi } from '../services/orderApi'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderCustomerCard' })

const customerSearch = shallowRef('')
const customerOptions = ref([])
const lookupLoading = shallowRef(false)
let debounceTimer = null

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
  }, 300)
}

function onSelectCustomer(customerId) {
  if (!customerId) {
    form.value.customer_id = null

    return
  }

  form.value.customer_id = Number(customerId)

  const matched = customerOptions.value.find(c => Number(c.id) === Number(customerId))
  if (matched) {
    form.value.customer_name = matched.name || form.value.customer_name
    form.value.customer_phone = matched.phone || ''
    form.value.customer_address = matched.address || ''
  }
}

onMounted(() => {
  fetchCustomers()
})

onBeforeUnmount(() => {
  clearTimeout(debounceTimer)
})
</script>

<template>
  <VCard
    title="Thông tin khách hàng &amp; Giao nhận"
    class="mb-6"
  >
    <VCardText>
      <VRow>
        <VCol cols="12">
          <AppAutocomplete
            :model-value="form.customer_id"
            label="Chọn nhanh từ danh sách Khách hàng (tùy chọn)"
            placeholder="Tìm theo tên hoặc số điện thoại khách hàng..."
            :items="customerOptions"
            item-title="name"
            item-value="id"
            :loading="lookupLoading"
            clearable
            no-filter
            :disabled="disabled"
            prepend-inner-icon="tabler-user-search"
            @update:search="onSearchUpdate"
            @update:model-value="onSelectCustomer"
          >
            <template #item="{ props: itemProps, item }">
              <VListItem v-bind="itemProps">
                <template #subtitle>
                  {{ item.raw.phone || 'Chưa có SĐT' }}{{ item.raw.address ? ` • ${item.raw.address}` : '' }}
                </template>
              </VListItem>
            </template>
          </AppAutocomplete>
        </VCol>

        <VCol
          cols="12"
          md="6"
        >
          <AppTextField
            v-model="form.customer_name"
            label="Tên khách hàng / Người nhận *"
            placeholder="Ví dụ: Nguyễn Văn An"
            maxlength="191"
            :disabled="disabled"
            :rules="[v => !!(v && v.trim()) || 'Vui lòng nhập tên khách hàng']"
            :error-messages="props.errors.customer_name"
          />
        </VCol>

        <VCol
          cols="12"
          md="6"
        >
          <AppTextField
            v-model="form.customer_phone"
            label="Số điện thoại liên hệ"
            placeholder="09xxxxxxxx"
            maxlength="40"
            :disabled="disabled"
            :error-messages="props.errors.customer_phone"
          />
        </VCol>

        <VCol cols="12">
          <AppTextarea
            v-model="form.customer_address"
            label="Địa chỉ giao hàng"
            placeholder="Số nhà, đường, phường/xã, quận/huyện, tỉnh/thành..."
            rows="2"
            auto-grow
            :disabled="disabled"
            :error-messages="props.errors.customer_address"
          />
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
