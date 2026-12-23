<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện Chỉnh sửa & Chi tiết đơn hàng (`OrderEdit`).
  =====================================================================

  Nạp chi tiết đơn hàng từ `useOrderStore`, hiển thị badge phân loại đơn
  (`Hàng lấy 1 lần` / `Hàng ký gửi`) và `OrderForm` để cập nhật đơn hàng.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadDetail(): tải chi tiết đơn hàng từ API.
  - isCompletedLocked: khóa chỉnh sửa khi đơn hàng đã `Hoàn thành` hoặc `Đã hủy`.
  - handleSubmit(payload): lưu cập nhật đơn hàng qua `store.updateOrder`.
  - triggerSave(): kích hoạt submit của `OrderForm` từ Page Header.
  - onWorkflowUpdated(updated): đồng bộ lại chi tiết đơn sau khi cập nhật từ Phiếu trạng thái.
  - goBack(): quay về danh sách đơn hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `orderId`.
  - OUTPUT: Cập nhật đơn hàng và đồng bộ tồn kho ký gửi liên kết.
  =====================================================================
-->
<script setup>
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage, isAbortError } from '@/utils/api'
import OrderForm from '../components/OrderForm.vue'
import OrderStatusChip from '../components/OrderStatusChip.vue'
import OrderWorkflowStatusDialog from '../components/dialogs/OrderWorkflowStatusDialog.vue'
import { ORDER_STATUS_META, ORDER_TYPE_META } from '../data/orderStaticData'
import { useOrderStore } from '../stores/order'

const props = defineProps({
  orderId: { type: [Number, String], required: true },
})

const router = useRouter()
const snackbar = useSnackbar()
const store = useOrderStore()

const formCompRef = ref(null)
const order = ref(null)
const loading = shallowRef(true)
const formErrors = ref({})
const workflowDialog = shallowRef(false)
const savingAttachments = shallowRef(false)

const isCancelled = computed(() => order.value?.status === 'cancelled')
const isCompletedLocked = computed(() => ['completed', 'cancelled'].includes(order.value?.status))

let detailController = null

async function loadDetail() {
  if (detailController)
    detailController.abort()

  const controller = new AbortController()

  detailController = controller
  loading.value = true

  try {
    order.value = await store.fetchOrder(props.orderId, { signal: controller.signal })
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error))
      return

    snackbar.error(firstErrorMessage(error))
  } finally {
    if (detailController === controller)
      loading.value = false
  }
}

async function handleSubmit(payload) {
  formErrors.value = {}
  try {
    const updated = await store.updateOrder(props.orderId, payload)

    order.value = { ...order.value, ...updated }
    snackbar.success('Đã cập nhật thông tin đơn hàng')
  } catch (error) {
    formErrors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  }
}

function triggerSave() {
  formCompRef.value?.submit()
}

function goBack() {
  router.push({ name: 'admin-order-list' })
}

function onWorkflowUpdated(updated) {
  if (updated)
    order.value = { ...order.value, ...updated }
}

/**
 * CHỨC NĂNG: Lưu ngay danh sách tệp đính kèm khi đơn hàng đã khóa sửa nội dung chính.
 * INPUT: mediaIds (Array<number>). OUTPUT: Promise<void>.
 */
async function handleUpdateAttachments(mediaIds) {
  savingAttachments.value = true
  try {
    const updated = await store.updateOrderAttachments(props.orderId, mediaIds)

    order.value = { ...order.value, ...updated }
    snackbar.success('Đã cập nhật tệp đính kèm đơn hàng')
  } catch (error) {
    formErrors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    savingAttachments.value = false
  }
}

onMounted(() => {
  store.fetchOptions().catch(() => null)
})

watch(
  () => props.orderId,
  () => loadDetail(),
  { immediate: true },
)

onBeforeUnmount(() => {
  if (detailController)
    detailController.abort()
})
</script>

<template>
  <div>
    <!-- Page Header chuẩn Vuexy -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <div class="d-flex align-center gap-3 flex-wrap">
          <h4 class="text-h4 font-weight-medium">
            {{ order ? `Đơn hàng ${order.order_code}` : 'Chi tiết đơn hàng' }}
          </h4>
          <OrderStatusChip
            v-if="order"
            size="small"
            :muted="isCancelled"
            :color="ORDER_STATUS_META[order.status]?.color || order.status_color"
            :icon="ORDER_STATUS_META[order.status]?.icon || ''"
            :label="ORDER_STATUS_META[order.status]?.label || order.status_label"
          />
          <OrderStatusChip
            v-if="order"
            size="small"
            :muted="isCancelled"
            :color="ORDER_TYPE_META[order.order_type]?.color || order.order_type_color || 'secondary'"
            :icon="ORDER_TYPE_META[order.order_type]?.icon || order.order_type_icon || 'tabler-package-export'"
            :label="ORDER_TYPE_META[order.order_type]?.label || order.order_type_label || 'Hàng lấy 1 lần'"
          />
        </div>
        <div class="text-body-1">
          {{ order ? `${order.customer_name}${order.customer_phone ? ` • ${order.customer_phone}` : ''}` : 'Đang tải thông tin đơn hàng...' }}
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          :disabled="store.saving"
          @click="goBack"
        >
          Danh sách
        </VBtn>
        <VBtn
          v-if="!isCancelled"
          variant="tonal"
          color="info"
          prepend-icon="tabler-list-check"
          :disabled="loading || !order || store.saving"
          @click="workflowDialog = true"
        >
          Trạng thái đơn
        </VBtn>
        <VBtn
          v-if="!isCompletedLocked"
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          :disabled="loading || !order"
          @click="triggerSave"
        >
          Lưu thay đổi
        </VBtn>
      </div>
    </div>

    <div
      v-if="loading"
      class="order-edit-loading"
    >
      <VProgressLinear
        indeterminate
        color="primary"
        height="3"
        class="mb-6 rounded"
      />

      <VRow>
        <VCol
          cols="12"
          md="8"
        >
          <VCard class="mb-6">
            <VCardText>
              <VSkeletonLoader type="heading, list-item-two-line, divider, list-item-two-line@2" />
            </VCardText>
          </VCard>

          <VCard>
            <VCardText>
              <VSkeletonLoader type="heading, text" />
            </VCardText>
          </VCard>
        </VCol>

        <VCol
          cols="12"
          md="4"
        >
          <VCard class="mb-6">
            <VCardText>
              <VSkeletonLoader type="heading, button@2, list-item@3" />
            </VCardText>
          </VCard>

          <VCard>
            <VCardText>
              <VSkeletonLoader type="heading, list-item-avatar-two-line" />
            </VCardText>
          </VCard>
        </VCol>

        <VCol cols="12">
          <VCard>
            <VCardText>
              <VSkeletonLoader type="heading, table-row-divider@3" />
            </VCardText>
          </VCard>
        </VCol>

        <VCol
          cols="12"
          class="pt-0"
        >
          <VCard>
            <VCardText>
              <VSkeletonLoader type="heading, list-item@2, divider, button" />
            </VCardText>
          </VCard>
        </VCol>
      </VRow>

      <div class="d-flex justify-center align-center gap-3 mt-4 text-medium-emphasis">
        <VProgressCircular
          indeterminate
          color="primary"
          size="20"
          width="2"
        />
        <span class="text-body-2">Đang tải dữ liệu đơn hàng...</span>
      </div>
    </div>

    <template v-else-if="order">
      <VAlert
        v-if="isCompletedLocked"
        :type="isCancelled ? 'secondary' : 'info'"
        variant="tonal"
        class="mb-6"
      >
        <template v-if="isCancelled">
          Đơn hàng đã ở trạng thái <strong>{{ order.status_label }}</strong> nên toàn bộ thao tác đã bị khóa.
        </template>
        <template v-else>
          Đơn hàng đã ở trạng thái <strong>{{ order.status_label }}</strong> nên chỉ cho phép xem thông tin, vẫn có thể bổ sung thêm tệp đính kèm.
        </template>
      </VAlert>

      <OrderForm
        ref="formCompRef"
        mode="edit"
        :initial-data="order"
        :status-items="store.options.statuses"
        :payment-status-items="store.options.payment_statuses"
        :payment-method-items="store.options.payment_methods"
        :source-items="store.options.sources"
        :order-type-items="store.options.order_types"
        :product-services="store.options.product_services"
        :shipping-method-items="store.options.shipping_methods"
        :shipping-driver-items="store.options.shipping_drivers"
        :saving="store.saving"
        :locked="isCompletedLocked"
        :attachments-saving="savingAttachments"
        :errors="formErrors"
        @submit="handleSubmit"
        @update-attachments="handleUpdateAttachments"
      />
    </template>

    <VAlert
      v-else
      type="warning"
      variant="tonal"
    >
      Không tìm thấy đơn hàng được yêu cầu.
    </VAlert>

    <OrderWorkflowStatusDialog
      v-model="workflowDialog"
      :order="order"
      @updated="onWorkflowUpdated"
    />
  </div>
</template>
