<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog quản lý Lịch sử Phiên bản, Xuất bản nhanh & Rollback
  (`AiWorkflowVersionsDialog.vue`).
  =====================================================================
  Hiển thị danh sách snapshot bất biến `ai_workflow_versions` của một quy trình,
  cho phép xuất bản bản nháp hiện tại thành phiên bản mới (`vN`) hoặc khôi phục
  về phiên bản cũ an toàn mà không làm đứt các phiên khách đang đứng chờ.
  CÁC HÀM/METHOD TRONG FILE: loadVersions, requestClose, handlePublishNow,
  handleRollback; computed dialogSubtitle, isBusy; watcher mở dialog/đổi workflow.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): modelValue, workflow, isDirty → lịch sử,
  sự kiện updated/update:modelValue; chặn xuất bản/khôi phục khi Canvas chưa lưu.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { useAiWorkflowStore } from '../../stores/aiWorkflow'
import { summarizeWorkflowGraph } from '../../utils/aiWorkflowMeta'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  workflow: { type: Object, default: null },
  isDirty: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'updated'])

defineOptions({ name: 'AiWorkflowVersionsDialog' })

const store = useAiWorkflowStore()
const snackbar = useSnackbar()
const { formatDateTime } = useSiteDateFormat()

const changeNote = shallowRef('')
const rollingBackVersion = shallowRef(null)
const errorMessage = shallowRef('')
const validationErrors = ref([])

const dialogSubtitle = computed(() => {
  if (!props.workflow)
    return 'Snapshot bất biến & khôi phục phiên bản'

  const verText = props.workflow.published_version
    ? `Đang chạy v${props.workflow.published_version}`
    : 'Chưa xuất bản'

  return `${props.workflow.name} (${props.workflow.code}) • ${verText}`
})

const isBusy = computed(() => store.saving || rollingBackVersion.value !== null)

/** INPUT: workflow.id. OUTPUT: tải lịch sử qua store; lỗi API hiển thị trong dialog. */
async function loadVersions() {
  if (!props.workflow?.id)
    return

  errorMessage.value = ''
  validationErrors.value = []

  try {
    await store.fetchVersions(props.workflow.id)
  } catch (error) {
    errorMessage.value = firstErrorMessage(error)
  }
}

watch(
  () => [props.modelValue, props.workflow?.id],
  ([isOpen, wfId]) => {
    if (isOpen && wfId) {
      changeNote.value = ''
      loadVersions()
    }
  },
  { immediate: true },
)

/** INPUT: trạng thái bận. OUTPUT: emit đóng dialog khi không có thao tác đang chạy. */
function requestClose() {
  if (!isBusy.value)
    emit('update:modelValue', false)
}

/** INPUT: workflow, ghi chú và isDirty. OUTPUT: xuất bản bản nháp đã lưu; chặn mất sửa đổi Canvas. */
async function handlePublishNow() {
  if (!props.workflow?.id || isBusy.value)
    return

  if (props.isDirty) {
    errorMessage.value = 'Canvas có thay đổi chưa lưu. Hãy đóng hộp thoại và lưu bản nháp trước khi xuất bản.'

    return
  }

  errorMessage.value = ''
  validationErrors.value = []

  try {
    const res = await store.publishWorkflow(props.workflow.id, changeNote.value.trim())
    const newVer = res?.version?.version

    changeNote.value = ''
    snackbar.success(newVer ? `Đã xuất bản phiên bản v${newVer}.` : 'Đã xuất bản phiên bản mới.')
    await loadVersions()
    emit('updated', res?.workflow || null)
  } catch (error) {
    errorMessage.value = firstErrorMessage(error)
    validationErrors.value = Array.isArray(error?.errors?.graph_json) ? error.errors.graph_json : []
  }
}

/** INPUT: phiên bản cần khôi phục. OUTPUT: cập nhật workflow đã lưu; không ghi đè Canvas chưa lưu. */
async function handleRollback(verItem) {
  if (!props.workflow?.id || !verItem?.version || isBusy.value || props.isDirty)
    return

  errorMessage.value = ''
  validationErrors.value = []
  rollingBackVersion.value = verItem.version

  try {
    const restored = await store.rollbackToVersion(props.workflow.id, verItem.version)

    snackbar.success(`Đã khôi phục quy trình về phiên bản v${verItem.version}.`)
    await loadVersions()
    emit('updated', restored)
  } catch (error) {
    errorMessage.value = firstErrorMessage(error)
  } finally {
    rollingBackVersion.value = null
  }
}
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="720"
    :persistent="isBusy"
    @update:model-value="val => { if (!isBusy) emit('update:modelValue', val) }"
  >
    <AppDialogLayout
      title="Lịch sử Phiên bản & Xuất bản"
      :subtitle="dialogSubtitle"
      :close-disabled="isBusy"
      @close="requestClose"
    >
      <VCardText class="pa-6">
        <VAlert
          v-if="props.isDirty"
          type="warning"
          variant="tonal"
          class="mb-4"
        >
          Canvas có thay đổi chưa lưu. Hãy đóng hộp thoại và lưu bản nháp trước khi xuất bản hoặc khôi phục phiên bản.
        </VAlert>
        <VAlert
          v-if="errorMessage"
          color="error"
          variant="tonal"
          class="mb-4"
        >
          <div class="font-weight-medium">
            {{ errorMessage }}
          </div>
          <ul
            v-if="validationErrors.length"
            class="mt-2 ps-4 mb-0 text-caption"
          >
            <li
              v-for="(line, idx) in validationErrors"
              :key="idx"
            >
              {{ line }}
            </li>
          </ul>
        </VAlert>

        <!-- Khung xuất bản nhanh bản nháp hiện tại -->
        <VCard
          variant="tonal"
          color="primary"
          class="mb-5"
        >
          <VCardText class="pa-4">
            <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-2">
              Xuất bản bản nháp hiện tại thành phiên bản mới
            </div>
            <div class="d-flex flex-wrap align-center gap-3">
              <AppTextField
                v-model="changeNote"
                placeholder="Ghi chú thay đổi (ví dụ: Thêm nhánh chặn giá 0đ khổ A3)..."
                density="compact"
                hide-details
                class="flex-grow-1"
                style="min-inline-size: 240px;"
              />
              <VBtn
                color="primary"
                variant="flat"
                prepend-icon="tabler-rocket"
                :loading="store.saving && rollingBackVersion === null"
                :disabled="isBusy || props.isDirty"
                @click="handlePublishNow"
              >
                Xuất bản ngay
              </VBtn>
            </div>
          </VCardText>
        </VCard>

        <div class="d-flex align-center justify-space-between mb-3">
          <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">
            Các phiên bản bất biến đã lưu ({{ store.versions.length }})
          </span>
          <span class="text-caption text-medium-emphasis">
            Phiên khách đang chạy sẽ giữ nguyên version lúc bắt đầu
          </span>
        </div>

        <div
          v-if="store.loadingVersions"
          class="d-flex align-center justify-center gap-2 py-8 text-body-2 text-medium-emphasis"
        >
          <VProgressCircular
            indeterminate
            size="20"
            width="2"
            color="primary"
          />
          <span>Đang tải lịch sử phiên bản...</span>
        </div>

        <div
          v-else-if="store.versions.length === 0"
          class="text-center py-8 text-body-2 text-medium-emphasis border rounded-lg"
        >
          Quy trình này chưa có phiên bản nào được xuất bản.
        </div>

        <div
          v-else
          class="d-flex flex-column gap-3"
        >
          <VCard
            v-for="ver in store.versions"
            :key="ver.id"
            variant="outlined"
          >
            <VCardText class="d-flex flex-wrap align-center justify-space-between gap-3 pa-4">
              <div>
                <div class="d-flex align-center gap-2 mb-1">
                  <VChip
                    size="small"
                    :color="props.workflow?.published_version === ver.version ? 'success' : 'secondary'"
                    variant="tonal"
                    class="font-weight-semibold"
                  >
                    v{{ ver.version }}
                  </VChip>

                  <VChip
                    v-if="props.workflow?.published_version === ver.version"
                    size="x-small"
                    color="success"
                    variant="flat"
                  >
                    Đang chạy chính thức
                  </VChip>

                  <span class="text-caption text-medium-emphasis">
                    {{ formatDateTime(ver.published_at || ver.created_at, '—') }}
                  </span>
                </div>

                <div class="text-body-2 font-weight-medium text-high-emphasis">
                  {{ ver.change_note || `Bản chụp xuất bản v${ver.version}` }}
                </div>

                <div class="text-caption text-medium-emphasis mt-1">
                  {{ summarizeWorkflowGraph(ver.graph_json).nodesCount }} node •
                  {{ summarizeWorkflowGraph(ver.graph_json).edgesCount }} dây nối •
                  Mã kiểm tra: <code>{{ String(ver.checksum || '').slice(0, 10) }}</code>
                </div>
              </div>

              <VBtn
                v-if="props.workflow?.published_version !== ver.version"
                variant="tonal"
                color="warning"
                size="small"
                prepend-icon="tabler-history"
                :loading="rollingBackVersion === ver.version"
                :disabled="isBusy || props.isDirty"
                @click="handleRollback(ver)"
              >
                Khôi phục v{{ ver.version }}
              </VBtn>
            </VCardText>
          </VCard>
        </div>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="isBusy"
            @click="requestClose"
          >
            Đóng
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
