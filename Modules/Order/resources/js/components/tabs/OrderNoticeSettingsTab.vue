<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Cài đặt "Tin báo đơn hàng" nhúng trong trang
  Cài đặt hệ thống (`Modules/Settings`).
  =====================================================================
  Quản lý cấu hình nhóm `order_notices` qua `useSettingsGroup('order_notices')`
  và expose `saveSettings()` cho nút "Lưu thay đổi" trên đầu trang Cài đặt:
  - Thẻ 1 (Tin gửi khách): chế độ gửi khi đơn làm xong / đã giao, số phút chờ,
  khung giờ nghỉ ban đêm (`AppDateTimePicker` 24h, giờ Việt Nam) và ghi chú khi bật tự gửi.
  - Thẻ 2 (Mẫu tin): 5 mẫu tin nhắn kèm gợi ý `{con_lai}` và nút "Dùng mẫu gốc"
  khi nội dung khác mặc định.
  - Thẻ 3 (Báo nợ cho chủ shop): bật/tắt báo nợ, số ngày sau khi giao và trạng
  thái phòng Điều hành nhận tin qua API `debt-alerts/status`.

  CÁC HÀM/COMPUTED TRONG FILE:
  - normalizeTimeHm(value): chuẩn hóa chuỗi giờ về dạng `HH:mm`.
  - isValidTimeHm(value): kiểm tra chuỗi giờ `HH:mm` hợp lệ.
  - getFieldError(field): lấy lỗi validate tại chỗ hoặc lỗi `values.<field>` từ API.
  - clearFieldError(field): xóa lỗi của một trường khi người dùng chỉnh sửa.
  - isTemplateModified(key): kiểm tra mẫu tin có khác mẫu gốc hay không.
  - resetTemplate(key): khôi phục một mẫu tin về nội dung gốc.
  - loadDebtAlertStatus(): tải trạng thái kênh nhận tin báo nợ (lỗi thì ẩn).
  - loadSettings(): tải cấu hình nhóm và chuẩn hóa dữ liệu hiển thị.
  - validateForm(): kiểm tra dữ liệu tại chỗ trước khi gửi API.
  - saveSettings(): validate, chuẩn hóa kiểu dữ liệu và gọi lưu cấu hình.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useSettingsGroup } from '@modules/Settings/resources/js/composables/useSettingsGroup'
import { orderCustomerNoticeApi } from '../../services/orderCustomerNoticeApi'

defineOptions({ name: 'OrderNoticeSettingsTab' })

const CON_LAI_PLACEHOLDER = '{con_lai}'
const MONEY_TEMPLATE_HINT = `Giữ nguyên ${CON_LAI_PLACEHOLDER}, hệ thống sẽ thay bằng số tiền còn lại.`
const MONEY_TEMPLATE_MISSING_ERROR = `Mẫu này phải có ${CON_LAI_PLACEHOLDER}.`
const DEFAULT_QUIET_START = '23:00'
const DEFAULT_QUIET_END = '10:00'

// Ô chọn giờ 24h, không kèm lịch; `disableMobile` để điện thoại hiển thị giống máy tính.
const QUIET_TIME_PICKER_CONFIG = {
  enableTime: true,
  noCalendar: true,
  time_24hr: true,
  dateFormat: 'H:i',
  disableMobile: true,
}

const MODE_OPTIONS = [
  { title: 'Không soạn tin', value: 'off' },
  { title: 'Soạn sẵn, shop bấm gửi', value: 'manual' },
  { title: 'Tự gửi cho khách', value: 'auto' },
]

const DEFAULT_TEMPLATES = {
  template_completed_pickup: 'Dạ đơn của mình làm xong rồi ạ, mình ghé lấy lúc nào tiện nha.',
  template_completed_shipping: 'Dạ đơn của mình làm xong rồi ạ, bên em chuẩn bị giao cho mình nha.',
  template_delivered_unpaid: 'Dạ đơn của mình đã giao rồi ạ. Phần còn lại là {con_lai}, mình chuyển khoản theo mã QR giúp em nha. Nếu mình đã thanh toán rồi thì bỏ qua tin này giúp em ạ.',
  template_delivered_unpaid_without_image: 'Dạ đơn của mình đã giao rồi ạ. Phần còn lại là {con_lai} ạ. Nếu mình đã thanh toán rồi thì bỏ qua tin này giúp em ạ.',
  template_delivered_paid: 'Dạ đơn của mình đã giao rồi ạ, em cảm ơn mình nhiều nha.',
}

const TEMPLATE_FIELDS = [
  {
    key: 'template_completed_pickup',
    label: 'Đơn làm xong, khách tới lấy',
    requirePlaceholder: false,
    hint: '',
  },
  {
    key: 'template_completed_shipping',
    label: 'Đơn làm xong, shop giao',
    requirePlaceholder: false,
    hint: '',
  },
  {
    key: 'template_delivered_unpaid',
    label: 'Đã giao, còn thiếu tiền',
    requirePlaceholder: true,
    hint: MONEY_TEMPLATE_HINT,
  },
  {
    key: 'template_delivered_unpaid_without_image',
    label: 'Đã giao, còn thiếu tiền, không tạo được ảnh',
    requirePlaceholder: true,
    hint: MONEY_TEMPLATE_HINT,
  },
  {
    key: 'template_delivered_paid',
    label: 'Đã giao, đã trả đủ',
    requirePlaceholder: false,
    hint: '',
  },
]

const {
  form,
  loading,
  saving,
  conflict,
  errors,
  snack,
  load,
  save,
  notify,
} = useSettingsGroup('order_notices')

const localErrors = ref({})
const debtAlertStatus = ref(null)

let debtStatusController = null

const hasAutoMode = computed(() =>
  form.value.completed_mode === 'auto' || form.value.delivered_mode === 'auto',
)

/**
 * =====================================================================
 * CHỨC NĂNG: Chuẩn hóa giá trị giờ về dạng `HH:mm`.
 * =====================================================================
 * INPUT : value (string|null|undefined).
 * OUTPUT: string dạng `HH:mm` hoặc chuỗi đã cắt khoảng trắng.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function normalizeTimeHm(value) {
  const text = String(value ?? '').trim()
  const match = text.match(/^(\d{2}:\d{2})(?::\d{2})?$/)

  return match ? match[1] : text
}

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra chuỗi giờ có đúng định dạng `HH:mm` hợp lệ hay không.
 * =====================================================================
 * INPUT : value (string).
 * OUTPUT: boolean.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function isValidTimeHm(value) {
  const match = String(value ?? '').match(/^(\d{2}):(\d{2})$/)
  if (!match)
    return false

  const hour = Number(match[1])
  const minute = Number(match[2])

  return hour >= 0 && hour <= 23 && minute >= 0 && minute <= 59
}

/**
 * =====================================================================
 * CHỨC NĂNG: Lấy thông báo lỗi hiển thị dưới từng ô (ưu tiên lỗi tại chỗ,
 * sau đó tới lỗi `values.<field>` trả về từ backend).
 * =====================================================================
 * INPUT : field (string) — tên trường trong `order_notices`.
 * OUTPUT: string|Array<string> thông báo lỗi hoặc chuỗi rỗng.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function getFieldError(field) {
  if (localErrors.value[field])
    return localErrors.value[field]

  return errors.value?.[`values.${field}`] ?? errors.value?.[field] ?? ''
}

/**
 * =====================================================================
 * CHỨC NĂNG: Xóa thông báo lỗi của một trường khi người dùng chỉnh sửa.
 * =====================================================================
 * INPUT : field (string).
 * OUTPUT: void.
 * SIDE EFFECT: Cập nhật `localErrors` và `errors`.
 * =====================================================================
 */
function clearFieldError(field) {
  if (localErrors.value[field]) {
    const nextLocal = { ...localErrors.value }

    delete nextLocal[field]
    localErrors.value = nextLocal
  }

  const serverKey = `values.${field}`
  if (errors.value?.[serverKey] || errors.value?.[field]) {
    const nextServer = { ...errors.value }

    delete nextServer[serverKey]
    delete nextServer[field]
    errors.value = nextServer
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra nội dung mẫu tin có khác với mẫu gốc hay không.
 * =====================================================================
 * INPUT : key (string) — khóa mẫu tin.
 * OUTPUT: boolean.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function isTemplateModified(key) {
  if (loading.value || form.value[key] === undefined)
    return false

  return form.value[key] !== DEFAULT_TEMPLATES[key]
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đặt lại một mẫu tin về đúng nội dung mẫu gốc.
 * =====================================================================
 * INPUT : key (string) — khóa mẫu tin.
 * OUTPUT: void.
 * SIDE EFFECT: Cập nhật `form` và xóa lỗi của trường đó.
 * =====================================================================
 */
function resetTemplate(key) {
  form.value[key] = DEFAULT_TEMPLATES[key]
  clearFieldError(key)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Chuẩn hóa dữ liệu giờ nghỉ sau khi nạp cấu hình từ API.
 * =====================================================================
 * INPUT : Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Cập nhật `quiet_hours_start` và `quiet_hours_end` trong `form`.
 * =====================================================================
 */
function normalizeLoadedTimes() {
  if (form.value.quiet_hours_start !== undefined)
    form.value.quiet_hours_start = normalizeTimeHm(form.value.quiet_hours_start)

  if (form.value.quiet_hours_end !== undefined)
    form.value.quiet_hours_end = normalizeTimeHm(form.value.quiet_hours_end)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Tải trạng thái nơi nhận tin báo nợ cho chủ shop.
 * =====================================================================
 * INPUT : Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi API `debt-alerts/status`; nếu lỗi thì đặt null để không hiện gì.
 * =====================================================================
 */
async function loadDebtAlertStatus() {
  if (debtStatusController)
    debtStatusController.abort()

  const controller = new AbortController()

  debtStatusController = controller
  try {
    const res = await orderCustomerNoticeApi.getDebtAlertStatus({ signal: controller.signal })
    if (controller.signal.aborted)
      return

    debtAlertStatus.value = res ?? null
  } catch {
    if (!controller.signal.aborted)
      debtAlertStatus.value = null
  } finally {
    if (debtStatusController === controller)
      debtStatusController = null
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Nạp lại toàn bộ cấu hình nhóm `order_notices` và trạng thái báo nợ.
 * =====================================================================
 * INPUT : Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Xóa lỗi tại chỗ, gọi API tải cấu hình và trạng thái báo nợ.
 * =====================================================================
 */
async function loadSettings() {
  localErrors.value = {}
  await Promise.all([
    load().then(() => normalizeLoadedTimes()),
    loadDebtAlertStatus(),
  ])
}

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra dữ liệu hợp lệ tại chỗ trước khi gửi API lưu.
 * =====================================================================
 * INPUT : Không có (đọc trực tiếp từ `form`).
 * OUTPUT: boolean (`true` nếu hợp lệ, `false` nếu bị chặn).
 * SIDE EFFECT: Gán `localErrors` cho từng ô bị lỗi.
 * =====================================================================
 */
function validateForm() {
  const nextErrors = {}

  const rawDelay = form.value.delay_minutes
  if (rawDelay === '' || rawDelay === null || rawDelay === undefined) {
    nextErrors.delay_minutes = 'Vui lòng nhập số phút chờ.'
  } else {
    const delayNum = Number(rawDelay)
    if (!Number.isFinite(delayNum) || !Number.isInteger(delayNum) || delayNum < 0 || delayNum > 1440)
      nextErrors.delay_minutes = 'Số phút chờ phải là số nguyên từ 0 đến 1440.'
  }

  if (form.value.quiet_hours_enabled) {
    const start = normalizeTimeHm(form.value.quiet_hours_start)
    if (!start)
      nextErrors.quiet_hours_start = 'Vui lòng chọn giờ bắt đầu.'
    else if (!isValidTimeHm(start))
      nextErrors.quiet_hours_start = 'Giờ phải theo định dạng HH:mm.'

    const end = normalizeTimeHm(form.value.quiet_hours_end)
    if (!end)
      nextErrors.quiet_hours_end = 'Vui lòng chọn giờ kết thúc.'
    else if (!isValidTimeHm(end))
      nextErrors.quiet_hours_end = 'Giờ phải theo định dạng HH:mm.'
  }

  for (const item of TEMPLATE_FIELDS) {
    const content = String(form.value[item.key] ?? '')
    if (content.trim() === '')
      nextErrors[item.key] = 'Mẫu tin không được để trống.'
    else if (content.length > 1000)
      nextErrors[item.key] = 'Mẫu tin không được vượt quá 1000 ký tự.'
    else if (item.requirePlaceholder && !content.includes(CON_LAI_PLACEHOLDER))
      nextErrors[item.key] = MONEY_TEMPLATE_MISSING_ERROR
  }

  const rawDays = form.value.debt_alert_days
  if (rawDays === '' || rawDays === null || rawDays === undefined) {
    nextErrors.debt_alert_days = 'Vui lòng nhập số ngày báo nợ.'
  } else {
    const daysNum = Number(rawDays)
    if (!Number.isFinite(daysNum) || !Number.isInteger(daysNum) || daysNum < 1 || daysNum > 90)
      nextErrors.debt_alert_days = 'Số ngày phải là số nguyên từ 1 đến 90.'
  }

  localErrors.value = nextErrors

  return Object.keys(nextErrors).length === 0
}

/**
 * =====================================================================
 * CHỨC NĂNG: Validate tại chỗ, chuẩn hóa dữ liệu và lưu cấu hình nhóm.
 * =====================================================================
 * INPUT : Không có.
 * OUTPUT: Promise<boolean> (`false` nếu bị chặn hoặc lưu thất bại, `true` nếu lưu xong).
 * SIDE EFFECT: Gọi PUT cài đặt qua `useSettingsGroup`, cập nhật thông báo snackbar.
 * =====================================================================
 */
async function saveSettings() {
  if (loading.value || saving.value)
    return false

  if (!validateForm()) {
    notify('Vui lòng kiểm tra lại các mục đang báo lỗi.', 'error')

    return false
  }

  form.value.delay_minutes = Number(form.value.delay_minutes)
  form.value.debt_alert_days = Number(form.value.debt_alert_days)
  form.value.quiet_hours_enabled = Boolean(form.value.quiet_hours_enabled)
  form.value.debt_alert_enabled = Boolean(form.value.debt_alert_enabled)

  const normalizedStart = normalizeTimeHm(form.value.quiet_hours_start)
  const normalizedEnd = normalizeTimeHm(form.value.quiet_hours_end)

  form.value.quiet_hours_start = isValidTimeHm(normalizedStart) ? normalizedStart : DEFAULT_QUIET_START
  form.value.quiet_hours_end = isValidTimeHm(normalizedEnd) ? normalizedEnd : DEFAULT_QUIET_END

  const saved = await save()
  if (saved)
    normalizeLoadedTimes()

  return saved
}

defineExpose({ saveSettings })

onMounted(() => {
  loadSettings()
})

onBeforeUnmount(() => {
  if (debtStatusController) {
    debtStatusController.abort()
    debtStatusController = null
  }
})
</script>

<template>
  <div class="d-flex flex-column gap-5">
    <VAlert
      v-if="conflict"
      type="warning"
      variant="tonal"
    >
      Cấu hình Tin báo đơn hàng vừa được cập nhật từ phiên khác.
      <template #append>
        <VBtn
          size="small"
          variant="tonal"
          @click="loadSettings"
        >
          Tải lại
        </VBtn>
      </template>
    </VAlert>

    <!-- Thẻ 1: Tin gửi khách -->
    <VCard :loading="loading">
      <VCardTitle class="pa-5 pb-3">
        <div class="text-h6 font-weight-medium">
          Tin gửi khách
        </div>
        <div class="text-body-2 text-medium-emphasis">
          Chọn cách soạn hoặc tự gửi tin báo khi đơn hoàn thành và khi đã giao.
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5">
        <VRow>
          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              v-model="form.completed_mode"
              label="Khi đơn làm xong"
              :items="MODE_OPTIONS"
              item-title="title"
              item-value="value"
              :disabled="loading"
              :error-messages="getFieldError('completed_mode')"
              @update:model-value="clearFieldError('completed_mode')"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              v-model="form.delivered_mode"
              label="Khi đơn đã giao"
              :items="MODE_OPTIONS"
              item-title="title"
              item-value="value"
              :disabled="loading"
              :error-messages="getFieldError('delivered_mode')"
              @update:model-value="clearFieldError('delivered_mode')"
            />
          </VCol>

          <VCol
            cols="12"
            md="4"
          >
            <AppTextField
              v-model="form.delay_minutes"
              type="number"
              min="0"
              max="1440"
              step="1"
              label="Chờ bao nhiêu phút"
              suffix="phút"
              :disabled="loading"
              :error-messages="getFieldError('delay_minutes')"
              @update:model-value="clearFieldError('delay_minutes')"
            />
          </VCol>
        </VRow>

        <div class="mt-4">
          <VSwitch
            v-model="form.quiet_hours_enabled"
            label="Không tự gửi ban đêm"
            color="primary"
            hide-details
            :disabled="loading"
          />

          <VRow
            v-if="form.quiet_hours_enabled"
            class="mt-2"
          >
            <VCol
              cols="12"
              sm="6"
              md="4"
            >
              <AppDateTimePicker
                v-model="form.quiet_hours_start"
                label="Từ"
                placeholder="HH:mm"
                :config="QUIET_TIME_PICKER_CONFIG"
                append-inner-icon="tabler-clock"
                :disabled="loading"
                :error-messages="getFieldError('quiet_hours_start')"
                @update:model-value="clearFieldError('quiet_hours_start')"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="4"
            >
              <AppDateTimePicker
                v-model="form.quiet_hours_end"
                label="Đến"
                placeholder="HH:mm"
                :config="QUIET_TIME_PICKER_CONFIG"
                append-inner-icon="tabler-clock"
                :disabled="loading"
                :error-messages="getFieldError('quiet_hours_end')"
                @update:model-value="clearFieldError('quiet_hours_end')"
              />
            </VCol>

            <VCol
              cols="12"
              class="pt-0"
            >
              <div class="text-caption text-medium-emphasis">
                Tính theo giờ Việt Nam. Tin rơi vào khung này sẽ gửi khi hết giờ nghỉ.
              </div>
            </VCol>
          </VRow>
        </div>

        <VAlert
          v-if="hasAutoMode"
          type="info"
          variant="tonal"
          density="compact"
          icon="tabler-info-circle"
          class="mt-4 mb-0"
        >
          Đoạn chat đang để Nhân viên tiếp quản hoặc AI Soạn nháp thì tin vẫn chờ shop bấm gửi. Shop vừa chat tay thì hệ thống đợi rồi mới gửi.
        </VAlert>
      </VCardText>
    </VCard>

    <!-- Thẻ 2: Mẫu tin -->
    <VCard :loading="loading">
      <VCardTitle class="pa-5 pb-3">
        <div class="text-h6 font-weight-medium">
          Mẫu tin
        </div>
        <div class="text-body-2 text-medium-emphasis">
          Nội dung tin nhắn dùng cho từng tình huống của đơn hàng.
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5 d-flex flex-column gap-4">
        <div
          v-for="item in TEMPLATE_FIELDS"
          :key="item.key"
        >
          <div class="d-flex flex-wrap align-center justify-space-between gap-2 mb-1">
            <label
              :for="item.key"
              class="text-body-2 font-weight-medium text-high-emphasis"
            >
              {{ item.label }}
            </label>

            <VBtn
              v-if="isTemplateModified(item.key)"
              size="x-small"
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-refresh"
              :disabled="loading"
              @click="resetTemplate(item.key)"
            >
              Dùng mẫu gốc
            </VBtn>
          </div>

          <AppTextarea
            :id="item.key"
            v-model="form[item.key]"
            rows="2"
            auto-grow
            counter="1000"
            :disabled="loading"
            :hint="item.hint || undefined"
            :persistent-hint="Boolean(item.hint)"
            :error-messages="getFieldError(item.key)"
            @update:model-value="clearFieldError(item.key)"
          />
        </div>
      </VCardText>
    </VCard>

    <!-- Thẻ 3: Báo nợ cho chủ shop -->
    <VCard :loading="loading">
      <VCardTitle class="pa-5 pb-3">
        <div class="text-h6 font-weight-medium">
          Báo nợ cho chủ shop
        </div>
        <div class="text-body-2 text-medium-emphasis">
          Nhắc chủ shop các đơn đã giao nhưng khách vẫn còn thiếu tiền.
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5">
        <VSwitch
          v-model="form.debt_alert_enabled"
          label="Nhắn tôi khi đơn đã giao mà khách chưa trả đủ"
          color="primary"
          hide-details
          :disabled="loading"
        />

        <VRow class="mt-2">
          <VCol
            cols="12"
            md="4"
          >
            <AppTextField
              v-model="form.debt_alert_days"
              type="number"
              min="1"
              max="90"
              step="1"
              label="Sau bao nhiêu ngày kể từ ngày giao"
              suffix="ngày"
              :disabled="loading || !form.debt_alert_enabled"
              :error-messages="getFieldError('debt_alert_days')"
              @update:model-value="clearFieldError('debt_alert_days')"
            />
          </VCol>
        </VRow>

        <div class="text-body-2 text-medium-emphasis mt-2">
          Gộp một tin mỗi ngày lúc 10:00, mỗi đơn báo một lần. Khách không nhận tin này.
        </div>

        <div
          v-if="debtAlertStatus"
          class="mt-4"
        >
          <div
            v-if="debtAlertStatus.room_available"
            class="d-flex align-center gap-2 text-body-2 text-high-emphasis"
          >
            <VIcon
              icon="tabler-message-2-check"
              size="18"
              color="success"
              class="flex-shrink-0"
            />
            <span>Gửi vào: {{ debtAlertStatus.room_label }}</span>
          </div>

          <VAlert
            v-else
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-0"
          >
            Chưa có phòng Điều hành nên chưa gửi được. Mở Omni Inbox, vào đoạn chat của bạn và bật Phòng Điều hành.
          </VAlert>
        </div>
      </VCardText>
    </VCard>

    <VSnackbar
      v-model="snack.show"
      :color="snack.color"
      location="top end"
      timeout="3500"
    >
      {{ snack.text }}
    </VSnackbar>
  </div>
</template>
