<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối hiển thị & thêm nhật ký chăm sóc khách hàng.
  =====================================================================

  Dùng trong trang Chi tiết và trang Chỉnh sửa khách hàng để nhân viên:
  - Thêm ghi chú mới (Ghi chú / Cuộc gọi / Gặp mặt / Nhắc hẹn) + ghim.
  - Ghim hoặc bỏ ghim ghi chú quan trọng lên đầu danh sách.
  - Xóa ghi chú không còn cần thiết.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadNotes(): tải lại danh sách ghi chú mới nhất của khách hàng.
  - submitNote(): gửi API tạo ghi chú chăm sóc và làm mới danh sách.
  - handleTogglePin(note): đảo trạng thái ghim của ghi chú.
  - handleDelete(note): xóa ghi chú chăm sóc.
  - formatDateTime(iso): định dạng mốc thời gian tiếng Việt.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `customerId`, `initialNotes`, `noteTypeOptions`.
  - OUTPUT: emit `updated` khi danh sách ghi chú thay đổi.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { customerApi } from '../services/customerApi'
import { useCustomerStore } from '../stores/customer'

const props = defineProps({
  customerId: { type: [Number, String], required: true },
  initialNotes: { type: Array, default: () => [] },
  noteTypeOptions: { type: Array, default: () => [] },
})

const emit = defineEmits(['updated'])

const snackbar = useSnackbar()
const store = useCustomerStore()

const notes = ref([])
const loading = shallowRef(false)
const submitting = shallowRef(false)
const busyNoteId = shallowRef(null)

const form = reactive({
  type: 'note',
  content: '',
  is_pinned: false,
})

const typeSelectItems = computed(() => {
  if (props.noteTypeOptions.length)
    return props.noteTypeOptions.map(item => ({ title: item.label, value: item.value }))

  return [
    { title: 'Ghi chú', value: 'note' },
    { title: 'Cuộc gọi', value: 'call' },
    { title: 'Gặp mặt', value: 'meeting' },
    { title: 'Nhắc hẹn', value: 'follow_up' },
  ]
})

const NOTE_TYPE_ICONS = {
  note: 'tabler-notes',
  call: 'tabler-phone-call',
  meeting: 'tabler-users',
  follow_up: 'tabler-bell-ringing',
}

const NOTE_TYPE_COLORS = {
  note: 'secondary',
  call: 'success',
  meeting: 'primary',
  follow_up: 'warning',
}

watch(
  () => props.initialNotes,
  val => {
    notes.value = Array.isArray(val) ? [...val] : []
  },
  { immediate: true },
)

/**
 * CHỨC NĂNG: Tải danh sách nhật ký chăm sóc từ API theo `customerId`.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function loadNotes() {
  if (!props.customerId)
    return

  loading.value = true
  try {
    const data = await customerApi.notes(props.customerId)

    notes.value = Array.isArray(data) ? data : []
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    loading.value = false
  }
}

/**
 * CHỨC NĂNG: Gửi yêu cầu thêm mới ghi chú chăm sóc và đồng bộ danh sách.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function submitNote() {
  const content = form.content.trim()
  if (!content) {
    snackbar.error('Vui lòng nhập nội dung ghi chú chăm sóc')

    return
  }

  submitting.value = true
  try {
    await store.addCustomerNote(props.customerId, {
      type: form.type,
      content,
      is_pinned: form.is_pinned,
    })

    form.content = ''
    form.is_pinned = false
    await loadNotes()
    emit('updated')
    snackbar.success('Đã thêm nhật ký chăm sóc')
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    submitting.value = false
  }
}

/**
 * CHỨC NĂNG: Đảo trạng thái ghim của một ghi chú chăm sóc.
 * INPUT: note (Object). OUTPUT: Promise<void>.
 */
async function handleTogglePin(note) {
  busyNoteId.value = note.id
  try {
    await store.togglePinCustomerNote(props.customerId, note.id)
    await loadNotes()
    emit('updated')
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    busyNoteId.value = null
  }
}

/**
 * CHỨC NĂNG: Xóa một ghi chú chăm sóc của khách hàng.
 * INPUT: note (Object). OUTPUT: Promise<void>.
 */
async function handleDelete(note) {
  busyNoteId.value = note.id
  try {
    await store.deleteCustomerNote(props.customerId, note.id)
    notes.value = notes.value.filter(item => item.id !== note.id)
    emit('updated')
    snackbar.success('Đã xóa ghi chú chăm sóc')
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    busyNoteId.value = null
  }
}

/**
 * CHỨC NĂNG: Định dạng thời gian ISO sang ngày giờ Việt Nam dễ đọc.
 * INPUT: iso (string|null). OUTPUT: string.
 */
function formatDateTime(iso) {
  if (!iso)
    return '—'

  const date = new Date(iso)
  if (Number.isNaN(date.getTime()))
    return '—'

  return new Intl.DateTimeFormat('vi-VN', {
    dateStyle: 'short',
    timeStyle: 'short',
  }).format(date)
}
</script>

<template>
  <VCard class="mb-6">
    <VCardItem>
      <template #title>
        Nhật ký chăm sóc khách hàng
      </template>
      <template #append>
        <VChip
          size="small"
          color="primary"
          variant="tonal"
          label
        >
          {{ notes.length }} ghi chú
        </VChip>
      </template>
    </VCardItem>

    <VCardText>
      <VForm @submit.prevent="submitNote">
        <VRow class="mb-2">
          <VCol
            cols="12"
            sm="4"
          >
            <AppSelect
              v-model="form.type"
              label="Loại tương tác"
              :items="typeSelectItems"
            />
          </VCol>
          <VCol
            cols="12"
            sm="8"
            class="d-flex align-end"
          >
            <VCheckbox
              v-model="form.is_pinned"
              label="Ghim ghi chú quan trọng lên đầu"
              hide-details
            />
          </VCol>
          <VCol cols="12">
            <AppTextarea
              v-model="form.content"
              label="Nội dung ghi chú"
              placeholder="Ghi lại nội dung trao đổi, nhu cầu hoặc lịch hẹn chăm sóc tiếp theo..."
              rows="3"
              auto-grow
            />
          </VCol>
        </VRow>

        <div class="d-flex justify-end mb-6">
          <VBtn
            type="submit"
            variant="flat"
            color="primary"
            prepend-icon="tabler-plus"
            :loading="submitting"
          >
            Thêm nhật ký
          </VBtn>
        </div>
      </VForm>

      <VDivider class="mb-5" />

      <div
        v-if="loading"
        class="d-flex justify-center py-6"
      >
        <VProgressCircular
          indeterminate
          color="primary"
        />
      </div>

      <div
        v-else-if="!notes.length"
        class="text-center py-6 text-medium-emphasis text-body-2"
      >
        Chưa có nhật ký chăm sóc nào cho khách hàng này.
      </div>

      <div
        v-else
        class="d-flex flex-column gap-4"
      >
        <div
          v-for="note in notes"
          :key="note.id"
          class="border rounded pa-4"
        >
          <div class="d-flex flex-wrap justify-space-between align-center gap-2 mb-2">
            <div class="d-flex align-center gap-2">
              <VChip
                size="small"
                :color="NOTE_TYPE_COLORS[note.type] || 'secondary'"
                variant="tonal"
                :prepend-icon="NOTE_TYPE_ICONS[note.type] || 'tabler-notes'"
                label
              >
                {{ note.type_label || note.type }}
              </VChip>
              <VChip
                v-if="note.is_pinned"
                size="small"
                color="warning"
                variant="tonal"
                prepend-icon="tabler-pin"
                label
              >
                Đã ghim
              </VChip>
            </div>

            <div class="d-flex align-center gap-1">
              <span class="text-caption text-medium-emphasis me-2">
                {{ note.user?.name || 'Hệ thống' }} • {{ formatDateTime(note.created_at) }}
              </span>
              <IconBtn
                size="small"
                :color="note.is_pinned ? 'warning' : 'secondary'"
                :loading="busyNoteId === note.id"
                @click="handleTogglePin(note)"
              >
                <VIcon :icon="note.is_pinned ? 'tabler-pinned-off' : 'tabler-pin'" />
                <VTooltip activator="parent">
                  {{ note.is_pinned ? 'Bỏ ghim' : 'Ghim lên đầu' }}
                </VTooltip>
              </IconBtn>
              <IconBtn
                size="small"
                color="error"
                :loading="busyNoteId === note.id"
                @click="handleDelete(note)"
              >
                <VIcon icon="tabler-trash" />
                <VTooltip activator="parent">
                  Xóa ghi chú
                </VTooltip>
              </IconBtn>
            </div>
          </div>

          <div class="text-body-2 customer-note-content">
            {{ note.content }}
          </div>
        </div>
      </div>
    </VCardText>
  </VCard>
</template>

<style scoped>
.customer-note-content {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
