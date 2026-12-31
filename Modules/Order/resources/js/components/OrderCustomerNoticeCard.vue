<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ hiển thị một tin báo khách của đơn hàng (`OrderCustomerNoticeCard`).
  =====================================================================

  Hiển thị thông tin chi tiết một tin báo khách gồm loại tin, mã đơn, chip
  trạng thái, nhãn phụ khi hệ thống tự gửi (`is_auto_sent`), thời điểm dự kiến
  soạn (`scheduled`) hoặc tự gửi (`awaiting_approval` có `auto_send_at`), nội
  dung giữ xuống dòng, ảnh đính kèm thu nhỏ (bấm mở tab mới), lỗi gửi, lý do
  chưa tự gửi (`hold_reason_label`), lý do bỏ qua và các nút thao tác Gửi khách /
  Gửi ngay / Gửi lại / Hủy gửi theo cờ quyền từ API.

  CÁC HÀM/COMPUTED TRONG FILE:
  - formatTimeHm(value): trích xuất giờ phút `HH:mm` từ chuỗi thời gian ISO.
  - formatAutoSendText(value): định dạng dòng đồng hồ tự gửi theo ngày/giờ hiện tại.
  - attachments: danh sách tệp ảnh đính kèm hợp lệ có URL.
  - scheduledText: chuỗi "Sẽ soạn lúc HH:mm" khi tin đang ở trạng thái `scheduled`.
  - hasAutoSend: xác định tin đang chờ duyệt có lịch tự gửi (`auto_send_at`).
  - autoSendText: chuỗi thời điểm tự gửi hoặc "Đang chờ tự gửi".
  - holdReasonText: chuỗi ghi chú lý do chưa tự gửi để shop xem và bấm gửi.
  - sendButtonLabel: nhãn nút gửi ("Gửi ngay" khi có lịch tự gửi, ngược lại "Gửi khách").
  - hasActions: xác định thẻ có nút thao tác hiển thị hay không.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `notice` (Object), `busy` (Boolean), `compact` (Boolean).
  - OUTPUT: emit `'send'` và `'cancel'` kèm đối tượng `notice`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import OrderStatusChip from './OrderStatusChip.vue'

const props = defineProps({
  notice: {
    type: Object,
    required: true,
  },
  busy: {
    type: Boolean,
    default: false,
  },
  compact: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['send', 'cancel'])

defineOptions({ name: 'OrderCustomerNoticeCard' })

/**
 * =====================================================================
 * CHỨC NĂNG: Định dạng thời gian sang chuỗi `HH:mm` để hiển thị lịch soạn tin.
 * =====================================================================
 * INPUT : value (string|Date|null).
 * OUTPUT: string dạng `HH:mm` hoặc chuỗi rỗng nếu không hợp lệ.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function formatTimeHm(value) {
  if (!value)
    return ''

  const date = new Date(value)
  if (Number.isNaN(date.getTime())) {
    const match = String(value).match(/(\d{2}:\d{2})/)

    return match ? match[1] : String(value)
  }

  const hh = String(date.getHours()).padStart(2, '0')
  const mm = String(date.getMinutes()).padStart(2, '0')

  return `${hh}:${mm}`
}

const attachments = computed(() => {
  if (!Array.isArray(props.notice?.attachments))
    return []

  return props.notice.attachments.filter(item => item && item.url)
})

const scheduledText = computed(() => {
  if (props.notice?.status !== 'scheduled')
    return ''

  const time = formatTimeHm(props.notice?.scheduled_at)

  return time ? `Sẽ soạn lúc ${time}` : 'Đang lên lịch soạn tin'
})

/**
 * =====================================================================
 * CHỨC NĂNG: Định dạng thời điểm tự gửi cho tin ở trạng thái `awaiting_approval`.
 * =====================================================================
 * INPUT : value (string|Date|null).
 * OUTPUT: string ("Tự gửi lúc HH:mm", "Tự gửi lúc HH:mm ngày dd/MM" hoặc "Đang chờ tự gửi").
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function formatAutoSendText(value) {
  if (!value)
    return ''

  const date = new Date(value)
  if (Number.isNaN(date.getTime())) {
    const time = formatTimeHm(value)

    return time ? `Tự gửi lúc ${time}` : 'Đang chờ tự gửi'
  }

  const now = new Date()
  if (date.getTime() <= now.getTime())
    return 'Đang chờ tự gửi'

  const hh = String(date.getHours()).padStart(2, '0')
  const mm = String(date.getMinutes()).padStart(2, '0')

  const isSameDay = date.getFullYear() === now.getFullYear()
    && date.getMonth() === now.getMonth()
    && date.getDate() === now.getDate()

  if (isSameDay)
    return `Tự gửi lúc ${hh}:${mm}`

  const dd = String(date.getDate()).padStart(2, '0')
  const month = String(date.getMonth() + 1).padStart(2, '0')

  return `Tự gửi lúc ${hh}:${mm} ngày ${dd}/${month}`
}

const hasAutoSend = computed(() =>
  props.notice?.status === 'awaiting_approval' && Boolean(props.notice?.auto_send_at),
)

const autoSendText = computed(() => (hasAutoSend.value ? formatAutoSendText(props.notice?.auto_send_at) : ''))

const clockText = computed(() => scheduledText.value || autoSendText.value)

const holdReasonText = computed(() => {
  const reason = String(props.notice?.hold_reason_label ?? '').trim().replace(/\.+$/, '')

  return reason ? `Chưa tự gửi: ${reason}. Shop xem rồi bấm gửi giúp.` : ''
})

const sendButtonLabel = computed(() => (hasAutoSend.value ? 'Gửi ngay' : 'Gửi khách'))

const canSend = computed(() => Boolean(props.notice?.can_send))
const canResend = computed(() => !canSend.value && Boolean(props.notice?.can_resend))
const canCancel = computed(() => Boolean(props.notice?.can_cancel))
const hasActions = computed(() => canSend.value || canResend.value || canCancel.value)
</script>

<template>
  <div
    class="order-notice-card rounded-lg"
    :class="props.compact ? 'pa-3' : 'pa-4'"
  >
    <!-- Phần đầu: Loại tin, mã đơn và trạng thái -->
    <div class="d-flex flex-wrap align-center justify-space-between gap-2">
      <div class="d-flex flex-wrap align-center gap-2 min-w-0">
        <span
          class="font-weight-semibold text-high-emphasis order-notice-card__title"
          :class="props.compact ? 'text-body-2' : 'text-subtitle-2'"
        >
          {{ props.notice.type_label || props.notice.type || 'Tin báo khách' }}
        </span>

        <span
          v-if="props.notice.order_code"
          class="text-caption font-weight-medium text-primary order-notice-card__code"
        >
          #{{ props.notice.order_code }}
        </span>
      </div>

      <div class="d-flex flex-wrap align-center gap-2">
        <span
          v-if="props.notice.is_auto_sent"
          class="text-caption text-medium-emphasis"
        >
          Hệ thống tự gửi
        </span>

        <OrderStatusChip
          :color="props.notice.status_color || 'secondary'"
          :size="props.compact ? 'x-small' : 'small'"
          dot
          :label="props.notice.status_label || props.notice.status || ''"
        />
      </div>
    </div>

    <!-- Thời điểm dự kiến soạn tin hoặc tự gửi -->
    <div
      v-if="clockText"
      class="d-flex align-center gap-1 text-caption text-medium-emphasis mt-2"
    >
      <VIcon
        icon="tabler-clock"
        size="14"
        class="flex-shrink-0"
      />
      <span>{{ clockText }}</span>
    </div>

    <!-- Nội dung tin báo giữ xuống dòng -->
    <div
      v-if="props.notice.content"
      class="order-notice-card__content text-body-2 text-high-emphasis rounded mt-2"
      :class="props.compact ? 'pa-2' : 'pa-3'"
    >
      {{ props.notice.content }}
    </div>

    <!-- Ảnh đính kèm thu nhỏ, bấm mở tab mới -->
    <div
      v-if="attachments.length"
      class="flex-wrap gap-2 mt-2"
      :class="props.compact ? 'd-inline-flex me-3 align-middle' : 'd-flex'"
    >
      <a
        v-for="(att, idx) in attachments"
        :key="`${att.url}-${idx}`"
        :href="att.url"
        target="_blank"
        rel="noopener noreferrer"
        :title="att.name || 'Mở ảnh đính kèm trong tab mới'"
        class="order-notice-card__thumb rounded overflow-hidden"
      >
        <VImg
          :src="att.url"
          :alt="att.name || 'Ảnh đính kèm'"
          cover
          :width="props.compact ? 48 : 64"
          :height="props.compact ? 48 : 64"
        >
          <template #error>
            <div class="d-flex align-center justify-center h-100 w-100 text-medium-emphasis">
              <VIcon
                icon="tabler-photo-off"
                size="18"
              />
            </div>
          </template>
        </VImg>
      </a>
    </div>

    <!-- Lỗi gửi tin -->
    <div
      v-if="props.notice.delivery_error"
      class="order-notice-card__error d-flex align-start gap-2 rounded pa-2 mt-2 text-caption"
    >
      <VIcon
        icon="tabler-alert-circle"
        size="16"
        class="flex-shrink-0 mt-1"
      />
      <span class="order-notice-card__wrap">{{ props.notice.delivery_error }}</span>
    </div>

    <!-- Lý do chưa tự gửi -->
    <div
      v-if="holdReasonText"
      class="d-flex align-start gap-1 text-caption text-medium-emphasis mt-2"
    >
      <VIcon
        icon="tabler-info-circle"
        size="15"
        class="flex-shrink-0"
      />
      <span class="order-notice-card__wrap">{{ holdReasonText }}</span>
    </div>

    <!-- Lý do bỏ qua -->
    <div
      v-if="props.notice.skip_reason_label"
      class="d-flex align-start gap-1 text-caption text-medium-emphasis mt-2"
    >
      <VIcon
        icon="tabler-info-circle"
        size="15"
        class="flex-shrink-0"
      />
      <span class="order-notice-card__wrap">Lý do bỏ qua: {{ props.notice.skip_reason_label }}</span>
    </div>

    <!-- Hàng nút thao tác -->
    <div
      v-if="hasActions"
      class="flex-wrap align-center gap-2"
      :class="props.compact ? 'd-inline-flex mt-2 align-middle' : 'd-flex mt-3'"
    >
      <VBtn
        v-if="canSend"
        color="primary"
        variant="flat"
        size="small"
        prepend-icon="tabler-send"
        :disabled="props.busy"
        @click="emit('send', props.notice)"
      >
        {{ sendButtonLabel }}
      </VBtn>

      <VBtn
        v-else-if="canResend"
        color="warning"
        variant="tonal"
        size="small"
        prepend-icon="tabler-refresh"
        :disabled="props.busy"
        @click="emit('send', props.notice)"
      >
        Gửi lại
      </VBtn>

      <VBtn
        v-if="canCancel"
        color="secondary"
        variant="tonal"
        size="small"
        prepend-icon="tabler-x"
        :disabled="props.busy"
        @click="emit('cancel', props.notice)"
      >
        Hủy gửi
      </VBtn>

      <div
        v-if="props.busy"
        class="d-inline-flex align-center gap-1 text-caption text-medium-emphasis ms-1"
      >
        <VProgressCircular
          indeterminate
          size="14"
          width="2"
          color="primary"
        />
        <span>Đang xử lý...</span>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.order-notice-card {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  min-inline-size: 0;
}

.align-middle {
  vertical-align: middle;
}

.min-w-0 {
  min-inline-size: 0;
}

.order-notice-card__title,
.order-notice-card__code,
.order-notice-card__wrap {
  overflow-wrap: anywhere;
  word-break: break-word;
}

.order-notice-card__content {
  border: 1px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.7));
  background: rgba(var(--v-theme-on-surface), 0.03);
  overflow-wrap: anywhere;
  white-space: pre-wrap;
  word-break: break-word;
}

.order-notice-card__thumb {
  display: inline-block;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-on-surface), 0.04);
  transition: opacity 0.15s ease;

  &:hover {
    opacity: 0.85;
  }
}

.order-notice-card__error {
  border: 1px solid rgba(var(--v-theme-error), 0.28);
  background: rgba(var(--v-theme-error), 0.1);
  color: rgb(var(--v-theme-error));
}
</style>
