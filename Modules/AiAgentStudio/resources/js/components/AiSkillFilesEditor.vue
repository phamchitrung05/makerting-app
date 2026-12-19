<!--
  =====================================================================
  CHỨC NĂNG FILE: Trình quản lý tài liệu đính kèm `files_json` cho AI Skill
  (`AiSkillFilesEditor.vue`).
  =====================================================================

  Hiển thị danh sách file tham chiếu (Markdown / TXT / JSON) dạng accordion
  thu gọn để Agent nạp động ở bước 2 qua `LoadSkill(name, path)` mà không
  nhồi hết vào `instructions`.

  CÁC HÀM/COMPUTED TRONG FILE:
  - pathCounts: đếm path trùng lặp để cảnh báo trực quan ngay trên header.
  - getItemError(item): trả thông báo lỗi ngắn cho từng dòng file.
  - handleAddFile(): thêm 1 mục tài liệu trống và mở sẵn để nhập.
  - handleRemoveFile(uid): xóa 1 mục khỏi danh sách.
  - handleImportFiles(event): đọc file text UTF-8 từ máy tính vào danh sách.
  - applyPrefix(item, prefix): gán nhanh prefix `references/` hoặc `channels/`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Array<{ uid, path, content }>), prop `disabled`.
  - OUTPUT: Cập nhật 2 chiều mảng file qua `defineModel`.
  =====================================================================
-->
<script setup>
import { computed, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import {
  MAX_SKILL_FILES,
  MAX_SKILL_FILE_BYTES,
  formatFileSize,
  getUtf8ByteLength,
  isValidSkillFilePath,
  nextSkillFileUid,
  sanitizeImportFileName,
} from '../utils/skillFiles'

const props = defineProps({
  disabled: { type: Boolean, default: false },
})

const files = defineModel({ type: Array, required: true })

defineOptions({ name: 'AiSkillFilesEditor' })

const snackbar = useSnackbar()
const fileInputRef = ref(null)
const expandedUid = shallowRef(null)

const maxKb = Math.round(MAX_SKILL_FILE_BYTES / 1024)
const canAddMore = computed(() => files.value.length < MAX_SKILL_FILES)

const pathCounts = computed(() => {
  const counts = {}
  for (const item of files.value) {
    const key = String(item?.path ?? '').trim()
    if (!key)
      continue
    counts[key] = (counts[key] || 0) + 1
  }

  return counts
})

/**
 * CHỨC NĂNG: Kiểm tra lỗi tức thời cho 1 mục tài liệu đính kèm.
 * INPUT: item (Object). OUTPUT: string|null.
 */
function getItemError(item) {
  const path = String(item?.path ?? '').trim()
  if (!path)
    return 'Chưa nhập đường dẫn file.'
  if (!isValidSkillFilePath(path))
    return 'Đường dẫn không hợp lệ (dùng a-z, 0-9, ".", "_", "-", "/"; không có "..").'
  if ((pathCounts.value[path] || 0) > 1)
    return 'Đường dẫn bị trùng với file khác.'
  if (getUtf8ByteLength(item?.content) > MAX_SKILL_FILE_BYTES)
    return `Vượt quá giới hạn ${maxKb} KB.`

  return null
}

/**
 * CHỨC NĂNG: Trả dung lượng UTF-8 của 1 mục.
 * INPUT: item (Object). OUTPUT: number.
 */
function getItemBytes(item) {
  return getUtf8ByteLength(item?.content)
}

/**
 * CHỨC NĂNG: Thêm 1 dòng tài liệu trống và tự mở panel vừa tạo.
 */
function handleAddFile() {
  if (!canAddMore.value) {
    snackbar.error(`Mỗi Skill chỉ được đính kèm tối đa ${MAX_SKILL_FILES} file.`)

    return
  }

  const uid = nextSkillFileUid()

  files.value = [
    ...files.value,
    {
      uid,
      path: 'references/',
      content: '',
    },
  ]
  expandedUid.value = uid
}

/**
 * CHỨC NĂNG: Xóa 1 file khỏi danh sách theo `uid`.
 * INPUT: uid (string). OUTPUT: void.
 */
function handleRemoveFile(uid) {
  files.value = files.value.filter(item => item.uid !== uid)
  if (expandedUid.value === uid)
    expandedUid.value = null
}

/**
 * CHỨC NĂNG: Gắn nhanh prefix thư mục chuẩn cho đường dẫn file.
 * INPUT: item (Object), prefix (string). OUTPUT: void.
 */
function applyPrefix(item, prefix) {
  const current = String(item.path ?? '').trim()
  const baseName = current.includes('/') ? current.split('/').pop() : current

  item.path = `${prefix}${baseName || ''}`
}

/**
 * CHỨC NĂNG: Kích hoạt hộp thoại chọn file từ máy.
 */
function triggerImport() {
  if (!canAddMore.value) {
    snackbar.error(`Mỗi Skill chỉ được đính kèm tối đa ${MAX_SKILL_FILES} file.`)

    return
  }

  fileInputRef.value?.click()
}

/**
 * CHỨC NĂNG: Đọc các file text UTF-8 từ máy tính đưa vào danh sách `files_json`.
 * INPUT: event (Event). OUTPUT: Promise<void>.
 */
async function handleImportFiles(event) {
  const selected = Array.from(event?.target?.files || [])
  if (event?.target)
    event.target.value = ''

  if (!selected.length)
    return

  const remaining = MAX_SKILL_FILES - files.value.length
  const toImport = selected.slice(0, Math.max(0, remaining))
  const existingPaths = new Set(files.value.map(item => String(item.path || '').trim()))
  const added = []

  for (const file of toImport) {
    if (file.size > MAX_SKILL_FILE_BYTES) {
      snackbar.error(`Bỏ qua "${file.name}" vì vượt quá ${maxKb} KB.`)
      continue
    }

    const content = await file.text()
    if (content.includes('\0')) {
      snackbar.error(`Bỏ qua "${file.name}" vì không phải file văn bản UTF-8.`)
      continue
    }

    let safeName = sanitizeImportFileName(file.name)
    let candidate = `references/${safeName}`
    let suffix = 2

    while (existingPaths.has(candidate)) {
      const dotIdx = safeName.lastIndexOf('.')
      const stem = dotIdx > 0 ? safeName.slice(0, dotIdx) : safeName
      const ext = dotIdx > 0 ? safeName.slice(dotIdx) : ''

      candidate = `references/${stem}-${suffix}${ext}`
      suffix += 1
    }

    existingPaths.add(candidate)
    added.push({
      uid: nextSkillFileUid(),
      path: candidate,
      content,
    })
  }

  if (selected.length > remaining)
    snackbar.warning(`Chỉ nhập ${remaining} file đầu tiên do giới hạn tối đa ${MAX_SKILL_FILES} file/Skill.`)

  if (added.length) {
    files.value = [...files.value, ...added]
    expandedUid.value = added[added.length - 1].uid
    snackbar.success(`Đã nhập ${added.length} file tài liệu.`)
  }
}
</script>

<template>
  <VCard class="mt-6">
    <VCardItem>
      <VCardTitle class="d-flex align-center gap-2 flex-wrap">
        <span>Tài liệu đính kèm</span>
        <VChip
          size="x-small"
          color="secondary"
          variant="tonal"
          label
        >
          {{ files.length }} / {{ MAX_SKILL_FILES }} file
        </VChip>
      </VCardTitle>
      <VCardSubtitle>
        Các file tham chiếu UTF-8 tối đa {{ maxKb }} KB/file để Agent chỉ đọc khi cần qua <code>LoadSkill(name, path)</code>
      </VCardSubtitle>

      <template #append>
        <div class="d-flex gap-2 flex-wrap">
          <input
            ref="fileInputRef"
            type="file"
            class="d-none"
            accept=".md,.txt,.json,.yaml,.yml"
            multiple
            @change="handleImportFiles"
          >
          <VBtn
            size="small"
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-upload"
            :disabled="props.disabled || !canAddMore"
            @click="triggerImport"
          >
            Nhập file
          </VBtn>
          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-file-plus"
            :disabled="props.disabled || !canAddMore"
            @click="handleAddFile"
          >
            Thêm file
          </VBtn>
        </div>
      </template>
    </VCardItem>

    <VDivider />

    <VCardText>
      <div
        v-if="files.length === 0"
        class="text-center py-6 text-body-2 text-medium-emphasis"
      >
        Chưa có tài liệu đính kèm nào. Bấm <strong>Thêm file</strong> hoặc <strong>Nhập file</strong> (.md, .txt, .json) để tách kiến thức chi tiết khỏi <code>instructions</code> chính.
      </div>

      <VExpansionPanels
        v-else
        v-model="expandedUid"
        variant="accordion"
      >
        <VExpansionPanel
          v-for="item in files"
          :key="item.uid"
          :value="item.uid"
        >
          <VExpansionPanelTitle>
            <div class="d-flex align-center justify-space-between w-100 pe-3 gap-2 flex-wrap">
              <div class="d-flex align-center gap-2">
                <VIcon
                  icon="tabler-file-text"
                  size="18"
                  :color="getItemError(item) ? 'error' : 'primary'"
                />
                <code class="text-body-2 font-weight-medium">
                  {{ item.path?.trim() || 'Chưa đặt đường dẫn' }}
                </code>
                <VChip
                  v-if="getItemError(item)"
                  size="x-small"
                  color="error"
                  variant="tonal"
                >
                  Cần kiểm tra
                </VChip>
              </div>

              <div class="d-flex align-center gap-2">
                <VChip
                  size="x-small"
                  variant="tonal"
                  :color="getItemBytes(item) > MAX_SKILL_FILE_BYTES ? 'error' : 'secondary'"
                  label
                >
                  {{ formatFileSize(getItemBytes(item)) }} / {{ maxKb }} KB
                </VChip>
                <IconBtn
                  size="small"
                  color="error"
                  aria-label="Xóa file đính kèm"
                  :disabled="props.disabled"
                  @click.stop="handleRemoveFile(item.uid)"
                >
                  <VIcon
                    icon="tabler-trash"
                    size="18"
                  />
                </IconBtn>
              </div>
            </div>
          </VExpansionPanelTitle>

          <VExpansionPanelText>
            <div class="d-flex flex-column gap-4 pt-2">
              <div>
                <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-2">
                  <span class="text-caption text-medium-emphasis">
                    Đường dẫn tương đối (vd: <code>references/banned-calques.md</code>)
                  </span>
                  <div class="d-flex gap-1">
                    <VBtn
                      size="x-small"
                      variant="text"
                      color="primary"
                      :disabled="props.disabled"
                      @click="applyPrefix(item, 'references/')"
                    >
                      references/
                    </VBtn>
                    <VBtn
                      size="x-small"
                      variant="text"
                      color="primary"
                      :disabled="props.disabled"
                      @click="applyPrefix(item, 'channels/')"
                    >
                      channels/
                    </VBtn>
                  </div>
                </div>

                <AppTextField
                  v-model="item.path"
                  placeholder="references/ten-file.md"
                  :error-messages="getItemError(item) ? [getItemError(item)] : []"
                  :disabled="props.disabled"
                />
              </div>

              <AppTextarea
                v-model="item.content"
                label="Nội dung file (UTF-8)"
                placeholder="# Nội dung tài liệu tham chiếu..."
                rows="8"
                auto-grow
                :disabled="props.disabled"
              />
            </div>
          </VExpansionPanelText>
        </VExpansionPanel>
      </VExpansionPanels>
    </VCardText>
  </VCard>
</template>
