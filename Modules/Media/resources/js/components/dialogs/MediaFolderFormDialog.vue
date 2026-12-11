<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại Tạo thư mục Media mới hoặc Cấu hình
  Google Drive Folder ID riêng cho một thư mục đã tồn tại.
  =====================================================================

  Component UI thuần `props + emits` dùng khung 3 vùng bắt buộc
  `AppDialogLayout` (header cố định -> body `VCardText` cuộn -> footer
  `VCardActions` cố định) theo `docs/architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` §4 & §7.4.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - isEditMode (computed)    : xác định dialog đang ở chế độ `edit` hay `create`.
  - dialogTitle (computed)   : tiêu đề dialog theo chế độ hiện tại.
  - dialogSubtitle (computed): mô tả ngữ cảnh dưới tiêu đề dialog.
  - parentOptions (computed) : danh sách thư mục cha hợp lệ để chọn khi tạo mới.
  - watch(isOpen)            : nạp dữ liệu ban đầu vào form khi mở dialog.
  - requestClose()           : đóng dialog khi không trong trạng thái loading.
  - resetAfterLeave()        : dọn dữ liệu form chỉ sau khi animation đóng kết thúc.
  - submitForm()             : chuẩn hóa/validate tên thư mục và emit `submit`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `modelValue` (v-model), `mode` ('create'|'edit'), `folders`,
  `parentPath`, `targetNode`, `loading`, `driveEnabled`.
  - OUTPUT: emit `submit` ({ mode, path, google_drive_folder_id }), `update:modelValue`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'

const props = defineProps({
  mode: {
    type: String,
    default: 'create', // 'create' | 'edit'
  },
  folders: {
    type: Array,
    default: () => [],
  },
  parentPath: {
    type: String,
    default: '',
  },
  targetNode: {
    type: Object,
    default: null,
  },
  loading: {
    type: Boolean,
    default: false,
  },
  driveEnabled: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['submit'])

defineOptions({ name: 'MediaFolderFormDialog' })

const isOpen = defineModel({ type: Boolean, default: false })
const formId = useId()

const selectedParent = ref('')
const folderName = ref('')
const driveFolderInput = ref('')
const errorText = ref('')

const isEditMode = computed(() => props.mode === 'edit')

const dialogTitle = computed(() => (
  isEditMode.value ? 'Cấu hình Google Drive cho thư mục' : 'Tạo thư mục mới'
))

const dialogSubtitle = computed(() => (
  isEditMode.value
    ? `Áp dụng cho thư mục: ${props.targetNode?.id || ''}`
    : 'Tổ chức phân cấp và liên kết đồng bộ Google Drive'
))

const parentOptions = computed(() => {
  const opts = [{ title: 'Thư mục gốc (root)', value: '' }]
  const seen = new Set(['root'])
  const names = []

  for (const f of props.folders || []) {
    const name = typeof f === 'string' ? f : f?.name
    if (name && !seen.has(name)) {
      seen.add(name)
      names.push(name)
    }
  }

  names.sort((a, b) => a.localeCompare(b))
  for (const name of names)
    opts.push({ title: name, value: name })

  return opts
})

watch(isOpen, open => {
  if (!open)
    return

  errorText.value = ''

  if (isEditMode.value && props.targetNode) {
    selectedParent.value = ''
    folderName.value = props.targetNode.id || ''
    driveFolderInput.value = props.targetNode.isCustomDriveFolder
      ? (props.targetNode.googleDriveFolderId || '')
      : ''

    return
  }

  selectedParent.value = props.parentPath && props.parentPath !== 'root' ? props.parentPath : ''
  folderName.value = ''
  driveFolderInput.value = ''
})

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng dialog nếu không đang chờ API xử lý.
 * =====================================================================
 * INPUT: không (đọc `props.loading`).
 * OUTPUT: void (`isOpen = false`).
 * SIDE EFFECT: không gọi API, không xóa form ngay (đợi `@after-leave`).
 */
function requestClose() {
  if (!props.loading)
    isOpen.value = false
}

/**
 * =====================================================================
 * CHỨC NĂNG: Dọn dữ liệu form sau khi hiệu ứng đóng dialog hoàn tất.
 * =====================================================================
 * INPUT: không (kiểm tra `isOpen.value`).
 * OUTPUT: void.
 * SIDE EFFECT: đưa `selectedParent`, `folderName`, `driveFolderInput`, `errorText` về mặc định.
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  selectedParent.value = ''
  folderName.value = ''
  driveFolderInput.value = ''
  errorText.value = ''
}

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra hợp lệ dữ liệu nhập và phát payload tạo/cập nhật thư mục.
 * =====================================================================
 * INPUT: không (đọc `selectedParent`, `folderName`, `driveFolderInput`).
 * OUTPUT: void (emit `submit` hoặc gán `errorText`).
 * SIDE EFFECT: không tự gọi API; caller (`MediaNavSidebar`) thực thi store action.
 */
function submitForm() {
  if (props.loading)
    return

  errorText.value = ''

  const driveValue = driveFolderInput.value.trim()

  if (isEditMode.value) {
    emit('submit', {
      mode: 'edit',
      path: props.targetNode?.id || '',
      google_drive_folder_id: driveValue || null,
    })

    return
  }

  const cleanName = folderName.value
    .replace(/\\/g, '/')
    .replace(/\/+/g, '/')
    .replace(/^\/+|\/+$/g, '')
    .trim()

  if (!cleanName) {
    errorText.value = 'Vui lòng nhập tên thư mục.'

    return
  }

  if (cleanName === 'root') {
    errorText.value = 'Tên thư mục không được trùng với "root".'

    return
  }

  if (/(?:^|\/)\.\.?(?:\/|$)/.test(cleanName)) {
    errorText.value = 'Tên thư mục không được chứa "." hoặc "..".'

    return
  }

  const fullPath = selectedParent.value ? `${selectedParent.value}/${cleanName}` : cleanName
  if (fullPath.length > 120) {
    errorText.value = 'Đường dẫn thư mục tối đa 120 ký tự.'

    return
  }

  emit('submit', {
    mode: 'create',
    path: fullPath,
    google_drive_folder_id: driveValue || null,
  })
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="560"
    scrollable
    :persistent="loading"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :close-label="isEditMode ? 'Đóng cấu hình Google Drive' : 'Đóng tạo thư mục mới'"
      :close-disabled="loading"
      @close="requestClose"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              size="38"
              rounded="lg"
            >
              <VIcon
                :icon="isEditMode ? 'tabler-brand-google-drive' : 'tabler-folder-plus'"
                size="20"
              />
            </VAvatar>
          </template>
          <VCardTitle>{{ dialogTitle }}</VCardTitle>
          <VCardSubtitle>{{ dialogSubtitle }}</VCardSubtitle>
        </VCardItem>
      </template>

      <VCardText>
        <VForm
          :id="formId"
          @submit.prevent="submitForm"
        >
          <VRow>
            <template v-if="!isEditMode">
              <VCol cols="12">
                <AppSelect
                  v-model="selectedParent"
                  label="Thư mục cha"
                  :items="parentOptions"
                  item-title="title"
                  item-value="value"
                  :disabled="loading"
                />
              </VCol>

              <VCol cols="12">
                <AppTextField
                  v-model="folderName"
                  label="Tên thư mục *"
                  placeholder="Ví dụ: hop-giay hoặc du-an/2026"
                  autofocus
                  persistent-placeholder
                  :disabled="loading"
                  :error-messages="errorText"
                  @update:model-value="errorText = ''"
                />
              </VCol>
            </template>

            <VCol
              v-else-if="targetNode?.googleDriveFolderId"
              cols="12"
            >
              <div class="pa-4 rounded border">
                <div class="text-caption text-medium-emphasis mb-2">
                  Liên kết Google Drive hiện tại
                </div>
                <div class="d-flex align-center gap-2 flex-wrap">
                  <VChip
                    size="small"
                    :color="targetNode.isCustomDriveFolder ? 'primary' : 'secondary'"
                    variant="tonal"
                    label
                  >
                    {{ targetNode.isCustomDriveFolder ? 'Folder ID riêng' : 'Tạo trong folder mặc định' }}
                  </VChip>
                  <span class="text-body-2 font-weight-medium text-high-emphasis">
                    {{ targetNode.googleDriveFolderName || targetNode.name }}
                  </span>
                </div>
                <div class="text-caption text-disabled mt-2 text-truncate">
                  ID: {{ targetNode.googleDriveFolderId }}
                </div>
              </div>
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model="driveFolderInput"
                label="Google Drive Folder ID riêng (tùy chọn)"
                placeholder="Dán ID (vd: 1AbC...) hoặc link https://drive.google.com/drive/folders/..."
                persistent-placeholder
                clearable
                :disabled="loading"
                :error-messages="isEditMode ? errorText : ''"
                @update:model-value="errorText = ''"
              />
            </VCol>

            <VCol cols="12">
              <VAlert
                variant="tonal"
                :color="driveEnabled ? 'info' : 'warning'"
              >
                <span class="text-body-2">
                  <template v-if="isEditMode">
                    Nhập ID/link để đẩy riêng tệp của thư mục này sang thư mục Google Drive đó, hoặc <strong>để trống</strong> để quay lại dùng thư mục mặc định.
                  </template>
                  <template v-else-if="driveEnabled">
                    Nếu <strong>để trống</strong>, hệ thống sẽ tự tạo một thư mục cùng tên bên trong thư mục mặc định trên Google Drive. Nếu nhập <strong>Folder ID riêng</strong>, tệp sẽ được tải thẳng vào đó.
                  </template>
                  <template v-else>
                    Google Drive hiện chưa bật trong Cài đặt Lưu trữ. Thư mục vẫn được tạo ngay và sẽ tự đồng bộ khi bạn bật Google Drive.
                  </template>
                </span>
              </VAlert>
            </VCol>
          </VRow>
        </VForm>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="loading"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            variant="flat"
            color="primary"
            :loading="loading"
          >
            {{ isEditMode ? 'Lưu cấu hình' : 'Tạo thư mục' }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
