<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ "Báo nợ cho chủ shop" trong Cài đặt Tin báo đơn hàng.
  =====================================================================
  Chỉ hiện trạng thái quy trình hẹn giờ `order_debt_alert_daily` và nút mở
  quy trình. Giờ gửi, số ngày, bật hoặc tắt đều chỉnh trên quy trình, để không
  có hai nơi cùng chỉnh một việc.

  CÁC HÀM/COMPUTED TRONG FILE:
  - statusChip: nhãn trạng thái đang bật, đang tắt hoặc chưa xuất bản.
  - loadWorkflow(): tải quy trình kèm lịch và kết quả lần trước.
  =====================================================================
-->
<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { orderCustomerNoticeApi } from '../services/orderCustomerNoticeApi'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'

defineOptions({ name: 'OrderDebtAlertWorkflowCard' })

const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const workflow = ref(null)
const loading = ref(true)
const loadError = ref('')
const controller = new AbortController()

const schedule = computed(() => workflow.value?.schedule_summary || null)

const statusChip = computed(() => {
  if (!schedule.value)
    return { text: 'Chưa xuất bản', color: 'warning' }

  return workflow.value.is_active
    ? { text: 'Đang bật', color: 'success' }
    : { text: 'Đang tắt', color: 'secondary' }
})

/**
 * CHỨC NĂNG: Tải quy trình báo nợ. SIDE EFFECT: gọi API, ghi `workflow` hoặc `loadError`.
 */
async function loadWorkflow() {
  try {
    workflow.value = await orderCustomerNoticeApi.getDebtAlertWorkflow({ signal: controller.signal })
    if (!workflow.value)
      loadError.value = 'Chưa có quy trình báo nợ nên hệ thống chưa gửi tin này.'
  } catch (error) {
    if (controller.signal.aborted)
      return

    loadError.value = Number(error?.status || error?.statusCode || error?.response?.status) === 403
      ? 'Tài khoản của bạn chưa có quyền xem quy trình AI.'
      : 'Chưa tải được trạng thái báo nợ. Tải lại trang để thử lại.'
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  ensureSiteDateFormat()
  loadWorkflow()
})

onBeforeUnmount(() => controller.abort())
</script>

<template>
  <VCard :loading="loading">
    <VCardTitle class="pa-5 pb-3">
      <div class="text-h6 font-weight-medium">
        Báo nợ cho chủ shop
      </div>
      <div class="text-body-2 text-medium-emphasis text-wrap">
        Nhắc chủ shop các đơn đã giao nhưng khách vẫn còn thiếu tiền. Mỗi đơn báo một lần, khách không nhận tin này.
      </div>
    </VCardTitle>

    <VDivider />

    <VCardText class="pa-5">
      <VAlert
        v-if="loadError"
        type="warning"
        variant="tonal"
        density="compact"
      >
        {{ loadError }}
      </VAlert>

      <div
        v-else-if="workflow"
        class="d-flex flex-wrap align-center justify-space-between gap-4"
      >
        <div class="d-flex flex-column gap-1">
          <div class="d-flex flex-wrap align-center gap-2">
            <VChip
              size="small"
              variant="tonal"
              :color="statusChip.color"
            >
              {{ statusChip.text }}
            </VChip>
            <span
              v-if="schedule"
              class="text-body-1 text-high-emphasis"
            >{{ schedule.label }}</span>
          </div>

          <div
            v-if="schedule?.next_run_at"
            class="text-body-2 text-medium-emphasis"
          >
            Lần chạy tới: {{ formatDateTime(schedule.next_run_at, '—') }}
          </div>

          <div
            v-if="schedule?.last_slot"
            class="text-body-2 text-medium-emphasis"
          >
            Lần trước: {{ formatDateTime(schedule.last_slot.slot_at, '—') }}, {{ schedule.last_slot.status_label.toLowerCase() }}
          </div>
        </div>

        <VBtn
          variant="tonal"
          prepend-icon="tabler-sitemap"
          :to="{ name: 'admin-ai-workflow-workflows-id-canvas', params: { id: workflow.id } }"
        >
          Chỉnh giờ và số ngày
        </VBtn>
      </div>
    </VCardText>
  </VCard>
</template>
