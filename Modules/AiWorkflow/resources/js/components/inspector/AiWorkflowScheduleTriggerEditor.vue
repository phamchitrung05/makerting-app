<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối chọn lịch cho Node `trigger` khi nguồn kích hoạt là
  `schedule_cron` (`AiWorkflowScheduleTriggerEditor.vue`).
  =====================================================================
  Ghi `schedule` ({ frequency, time, weekdays, month_day }, giờ Việt Nam) và
  `room_id` (phòng Điều hành nhận tin) vào dữ liệu node qua sự kiện `patch`.
  Dòng "Lần chạy tới" do máy chủ tính để khớp với lúc chạy thật.

  CÁC HÀM/COMPUTED TRONG FILE:
  - updateSchedule(): đổi một phần của lịch, giữ nguyên phần còn lại.
  - loadRooms(): tải danh sách phòng Điều hành.
  - refreshPreview(): tính lại lần chạy tới khi lịch đổi.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { aiWorkflowApi } from '../../services/aiWorkflowApi'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'

const props = defineProps({
  data: { type: Object, required: true },
  hasAgentStep: { type: Boolean, default: false },
})

const emit = defineEmits(['patch'])

defineOptions({ name: 'AiWorkflowScheduleTriggerEditor' })

const TIME_PICKER_CONFIG = {
  enableTime: true,
  noCalendar: true,
  time_24hr: true,
  dateFormat: 'H:i',
  disableMobile: true,
}

const FREQUENCY_OPTIONS = [
  { title: 'Hằng ngày', value: 'daily' },
  { title: 'Theo thứ trong tuần', value: 'weekly' },
  { title: 'Theo ngày trong tháng', value: 'monthly' },
]

const WEEKDAY_OPTIONS = [
  { title: 'T2', value: 1 },
  { title: 'T3', value: 2 },
  { title: 'T4', value: 3 },
  { title: 'T5', value: 4 },
  { title: 'T6', value: 5 },
  { title: 'T7', value: 6 },
  { title: 'CN', value: 7 },
]

const MONTH_DAY_OPTIONS = Array.from({ length: 31 }, (_, index) => ({ title: `Ngày ${index + 1}`, value: index + 1 }))

const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const rooms = ref([])
const roomsLoaded = ref(false)
const roomsError = ref(false)
const preview = ref(null)

let previewController = null
let roomsController = null

const schedule = computed(() => ({
  frequency: 'daily',
  time: '',
  weekdays: [],
  month_day: 1,
  ...(props.data?.schedule || {}),
}))

const roomOptions = computed(() => {
  const options = [
    { title: 'Phòng Điều hành mới nhất', value: null },
    ...rooms.value.map(room => ({
      title: room.channel_name ? `${room.label} (${room.channel_name})` : room.label,
      value: room.id,
    })),
  ]

  const selected = props.data?.room_id
  if (selected && !options.some(option => option.value === selected))
    options.push({ title: `Phòng #${selected}`, value: selected })

  return options
})

const roomMissing = computed(() => {
  const selected = props.data?.room_id

  return roomsLoaded.value && Boolean(selected) && !rooms.value.some(room => room.id === selected)
})

const targetRoom = computed(() => {
  const selected = props.data?.room_id

  return selected ? rooms.value.find(room => room.id === selected) : rooms.value[0]
})

/**
 * CHỨC NĂNG: Đổi một phần của lịch. INPUT: patch object. SIDE EFFECT: phát sự kiện `patch`.
 */
function updateSchedule(patch) {
  emit('patch', { schedule: { ...schedule.value, ...patch } })
}

/**
 * CHỨC NĂNG: Tải phòng Điều hành. SIDE EFFECT: gọi API, ghi `rooms`.
 */
async function loadRooms() {
  roomsController = new AbortController()
  try {
    const res = await aiWorkflowApi.listScheduleRooms({ signal: roomsController.signal })

    rooms.value = res?.rooms || []
    roomsLoaded.value = true
  } catch {
    if (!roomsController.signal.aborted)
      roomsError.value = true
  }
}

/**
 * CHỨC NĂNG: Tính lại các lần chạy tới. SIDE EFFECT: hủy yêu cầu cũ, gọi API, ghi `preview`.
 */
async function refreshPreview() {
  previewController?.abort()

  const controller = new AbortController()

  previewController = controller
  try {
    const res = await aiWorkflowApi.previewSchedule(schedule.value, { signal: controller.signal })
    if (!controller.signal.aborted)
      preview.value = res
  } catch {
    if (!controller.signal.aborted)
      preview.value = null
  }
}

watch(() => JSON.stringify(schedule.value), refreshPreview)

onMounted(() => {
  // Node vừa đổi sang chạy theo lịch: ghi sẵn khung lịch để thứ đang hiện đúng với thứ được lưu.
  if (!props.data?.schedule)
    updateSchedule({})

  ensureSiteDateFormat()
  loadRooms()
  refreshPreview()
})

onBeforeUnmount(() => {
  previewController?.abort()
  roomsController?.abort()
})
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <AppSelect
      :model-value="schedule.frequency"
      label="Chạy khi nào *"
      :items="FREQUENCY_OPTIONS"
      density="compact"
      @update:model-value="val => updateSchedule({ frequency: val })"
    />

    <div v-if="schedule.frequency === 'weekly'">
      <div class="text-body-2 text-high-emphasis mb-1">
        Các thứ trong tuần *
      </div>
      <VChipGroup
        :model-value="schedule.weekdays"
        multiple
        column
        selected-class="text-primary"
        @update:model-value="val => updateSchedule({ weekdays: [...val].sort((a, b) => a - b) })"
      >
        <VChip
          v-for="day in WEEKDAY_OPTIONS"
          :key="day.value"
          :value="day.value"
          size="small"
          filter
        >
          {{ day.title }}
        </VChip>
      </VChipGroup>
    </div>

    <AppSelect
      v-if="schedule.frequency === 'monthly'"
      :model-value="schedule.month_day"
      label="Ngày trong tháng *"
      :items="MONTH_DAY_OPTIONS"
      density="compact"
      hint="Tháng không có ngày này thì chạy vào ngày cuối tháng."
      persistent-hint
      @update:model-value="val => updateSchedule({ month_day: val })"
    />

    <AppDateTimePicker
      :model-value="schedule.time"
      label="Giờ chạy (giờ Việt Nam) *"
      placeholder="HH:mm"
      density="compact"
      :config="TIME_PICKER_CONFIG"
      append-inner-icon="tabler-clock"
      @update:model-value="val => updateSchedule({ time: val || '' })"
    />

    <AppSelect
      :model-value="props.data?.room_id || null"
      label="Gửi kết quả vào"
      :items="roomOptions"
      density="compact"
      @update:model-value="val => emit('patch', { room_id: val || null })"
    />

    <VAlert
      v-if="roomMissing"
      type="error"
      variant="tonal"
      density="compact"
    >
      Phòng đã chọn không còn nhận tin được. Chọn phòng khác.
    </VAlert>
    <VAlert
      v-else-if="roomsLoaded && rooms.length === 0"
      type="warning"
      variant="tonal"
      density="compact"
    >
      Chưa có phòng Điều hành nên chưa gửi được. Mở Omni Inbox, vào đoạn chat của bạn và bật Phòng Điều hành.
    </VAlert>
    <VAlert
      v-else-if="props.hasAgentStep && targetRoom && !targetRoom.has_admin"
      type="warning"
      variant="tonal"
      density="compact"
    >
      Phòng này chưa gắn tài khoản Admin nên bước AI Agent sẽ không chạy. Gắn tài khoản Admin cho phòng trong Omni Inbox.
    </VAlert>
    <VAlert
      v-else-if="roomsError"
      type="warning"
      variant="tonal"
      density="compact"
    >
      Chưa tải được danh sách phòng. Đóng rồi mở lại ô này để thử lại.
    </VAlert>

    <div
      v-if="preview"
      class="text-body-2"
    >
      <template v-if="preview.next_runs?.length">
        <div class="font-weight-medium text-high-emphasis">
          Lần chạy tới: {{ formatDateTime(preview.next_runs[0], '—') }}
        </div>
        <div class="text-medium-emphasis">
          Sau đó: {{ preview.next_runs.slice(1).map(item => formatDateTime(item, '—')).join(', ') }}
        </div>
      </template>
      <div
        v-for="message in preview.errors"
        v-else
        :key="message"
        class="text-warning"
      >
        {{ message }}
      </div>
    </div>

    <p class="text-caption text-medium-emphasis mb-0">
      Lịch mới chỉ có hiệu lực sau khi xuất bản. Bước AI Agent chạy theo lịch chỉ được tra cứu, không nhắn khách và không sửa dữ liệu.
    </p>
  </div>
</template>
