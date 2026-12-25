<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại gắn hoặc gỡ liên kết lỏng `order_id` giữa
  phiên bình file và Đơn hàng (`Order`).
  =====================================================================
  PROPS : modelValue, currentOrderId.
  EMITS : update:modelValue, save (orderId | null).
  =====================================================================
-->
<script setup>
import { shallowRef, watch } from 'vue'
import { lookupRecentOrders } from '../../services/impositionApi'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  currentOrderId: { type: Number, default: null },
})

const emit = defineEmits(['update:modelValue', 'save'])

const orderIdInput = shallowRef('')
const searchText = shallowRef('')
const orders = shallowRef([])
const loadingOrders = shallowRef(false)
const lookupAllowed = shallowRef(true)

watch(
  () => props.modelValue,
  async open => {
    if (!open)
      return

    orderIdInput.value = props.currentOrderId ? String(props.currentOrderId) : ''
    await fetchOrders()
  },
)

async function fetchOrders() {
  loadingOrders.value = true
  try {
    orders.value = await lookupRecentOrders(searchText.value.trim())
    lookupAllowed.value = true
  } catch {
    lookupAllowed.value = false
    orders.value = []
  } finally {
    loadingOrders.value = false
  }
}

function pickOrder(order) {
  orderIdInput.value = String(order.id)
}

function submitLink() {
  const num = Number(orderIdInput.value)
  emit('save', Number.isInteger(num) && num > 0 ? num : null)
  emit('update:modelValue', false)
}

function unlinkOrder() {
  emit('save', null)
  emit('update:modelValue', false)
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="560"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard>
      <VCardTitle class="d-flex align-center justify-space-between pa-4 pb-2">
        <span class="text-h6">Liên kết Đơn hàng</span>
        <VBtn
          icon="tabler-x"
          size="small"
          variant="text"
          @click="emit('update:modelValue', false)"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4">
        <VTextField
          v-model="orderIdInput"
          type="number"
          min="1"
          label="ID Đơn hàng (order_id)"
          placeholder="Nhập ID đơn hàng hoặc chọn từ danh sách bên dưới"
          density="compact"
          variant="outlined"
          class="mb-3"
        />

        <template v-if="lookupAllowed">
          <div class="d-flex gap-2 mb-2">
            <VTextField
              v-model="searchText"
              placeholder="Tìm mã đơn ODR- hoặc tên khách..."
              prepend-inner-icon="tabler-search"
              density="compact"
              variant="outlined"
              hide-details
              @keydown.enter="fetchOrders"
            />
            <VBtn
              variant="tonal"
              size="small"
              :loading="loadingOrders"
              @click="fetchOrders"
            >
              Tìm
            </VBtn>
          </div>

          <div
            class="border rounded overflow-y-auto"
            style="max-height: 220px;"
          >
            <div
              v-if="loadingOrders"
              class="pa-4 text-center"
            >
              <VProgressCircular
                indeterminate
                size="20"
              />
            </div>
            <div
              v-else-if="!orders.length"
              class="pa-4 text-center text-caption text-medium-emphasis"
            >
              Không tìm thấy đơn hàng phù hợp.
            </div>
            <VList
              v-else
              density="compact"
            >
              <VListItem
                v-for="o in orders"
                :key="o.id"
                :active="String(o.id) === String(orderIdInput)"
                @click="pickOrder(o)"
              >
                <VListItemTitle class="text-body-2 font-weight-medium">
                  #{{ o.id }} · {{ o.code || o.order_code || 'Đơn hàng' }}
                </VListItemTitle>
                <VListItemSubtitle class="text-caption">
                  {{ o.customer_name || o.customer?.name || 'Khách lẻ' }}
                </VListItemSubtitle>
              </VListItem>
            </VList>
          </div>
        </template>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 justify-space-between">
        <VBtn
          v-if="currentOrderId"
          variant="text"
          color="error"
          @click="unlinkOrder"
        >
          Gỡ liên kết
        </VBtn>
        <div class="d-flex gap-2 ms-auto">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="emit('update:modelValue', false)"
          >
            Hủy
          </VBtn>
          <VBtn
            color="primary"
            @click="submitLink"
          >
            Lưu liên kết
          </VBtn>
        </div>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
