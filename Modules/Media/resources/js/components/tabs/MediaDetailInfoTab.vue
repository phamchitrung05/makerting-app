<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Thông tin chi tiết trong MediaDetailSidebar.
  =====================================================================
  Hiển thị cụm nút thao tác nhanh (active vs thùng rác), form chỉnh sửa
  metadata + quản lý nhãn (tags) và bảng thuộc tính đọc chỉ xem.
  =====================================================================
-->
<script setup>
import { ref, watch } from 'vue'
import { MEDIA_VISIBILITY_OPTIONS } from '../../data/mediaAiStaticData'
import { fmtDateTime, KIND_LABELS } from '../../utils/mediaFormat'

const props = defineProps({
  asset: { type: Object, required: true },
  trashed: { type: Boolean, default: false },
  detailForm: { type: Object, required: true },
  formErrors: { type: Object, required: true },
  folderSearch: { type: String, default: 'root' },
  folderSuggestions: { type: Array, default: () => ['root'] },
  resolvedPathText: { type: String, default: '' },
  dimensionsText: { type: String, default: '—' },
  sizeDetailText: { type: String, default: '—' },
  copiedKey: { type: String, default: '' },
  isMetadataDirty: { type: Boolean, default: false },
  saving: { type: Boolean, default: false },
  downloading: { type: Boolean, default: false },
  sharing: { type: Boolean, default: false },
  deleting: { type: Boolean, default: false },
  restoring: { type: Boolean, default: false },
})

const emit = defineEmits([
  'updateField',
  'addTag',
  'removeTag',
  'save',
  'download',
  'share',
  'delete',
  'restore',
  'requestForceDelete',
  'copy',
  'tagInputToggle',
])

const titleInputRef = ref(null)
const isAddingTag = ref(false)
const newTagText = ref('')

watch(() => props.asset?.id, () => {
  isAddingTag.value = false
  newTagText.value = ''
})

watch(isAddingTag, () => {
  emit('tagInputToggle')
})

function focusTitleInput() {
  titleInputRef.value?.$el?.querySelector('input')?.focus()
}

function submitNewTag() {
  if (props.trashed)
    return

  if (newTagText.value.trim())
    emit('addTag', newTagText.value)

  newTagText.value = ''
  isAddingTag.value = false
}
</script>

<template>
  <div>
    <!-- Nhóm nút hành động nhanh -->
    <div
      v-if="trashed"
      class="d-flex align-center gap-2 mb-5"
    >
      <VBtn
        color="success"
        variant="tonal"
        size="small"
        prepend-icon="tabler-restore"
        class="flex-grow-1"
        :loading="restoring"
        :disabled="deleting"
        @click="emit('restore')"
      >
        Khôi phục
      </VBtn>

      <VBtn
        color="error"
        variant="tonal"
        size="small"
        prepend-icon="tabler-trash-x"
        class="flex-grow-1"
        :loading="deleting"
        :disabled="restoring"
        @click="emit('requestForceDelete')"
      >
        Xóa vĩnh viễn
      </VBtn>
    </div>

    <div
      v-else
      class="d-flex align-center gap-2 mb-5"
    >
      <VBtn
        color="primary"
        size="small"
        prepend-icon="tabler-download"
        class="flex-grow-1"
        :loading="downloading"
        @click="emit('download')"
      >
        Tải xuống
      </VBtn>

      <VBtn
        variant="tonal"
        color="secondary"
        size="small"
        icon
        aria-label="Chia sẻ"
        :loading="sharing"
        @click="emit('share')"
      >
        <VIcon :icon="copiedKey === 'share' ? 'tabler-check' : 'tabler-share'" />
        <VTooltip
          activator="parent"
          location="top"
        >
          {{ copiedKey === 'share' ? 'Đã chép liên kết' : 'Chia sẻ' }}
        </VTooltip>
      </VBtn>

      <VBtn
        variant="tonal"
        color="secondary"
        size="small"
        icon
        aria-label="Chỉnh sửa"
        @click="focusTitleInput"
      >
        <VIcon icon="tabler-edit" />
        <VTooltip
          activator="parent"
          location="top"
        >
          Sửa thông tin
        </VTooltip>
      </VBtn>

      <VBtn
        variant="tonal"
        color="error"
        size="small"
        icon
        aria-label="Xóa"
        :loading="deleting"
        @click="emit('delete')"
      >
        <VIcon icon="tabler-trash" />
        <VTooltip
          activator="parent"
          location="top"
        >
          Xóa
        </VTooltip>
      </VBtn>
    </div>

    <!-- Form metadata nối API (PUT /assets/{id}) -->
    <div class="d-flex flex-column gap-4 mb-5">
      <AppTextField
        ref="titleInputRef"
        :model-value="detailForm.title"
        label="Tên tệp *"
        :readonly="trashed"
        :error-messages="formErrors.title"
        :append-inner-icon="copiedKey === 'title' ? 'tabler-check' : 'tabler-copy'"
        @update:model-value="val => emit('updateField', 'title', val)"
        @click:append-inner="emit('copy', 'title', detailForm.title)"
      />

      <AppTextField
        :model-value="resolvedPathText"
        label="Đường dẫn"
        readonly
        :append-inner-icon="copiedKey === 'path' ? 'tabler-check' : 'tabler-copy'"
        @click:append-inner="emit('copy', 'path', resolvedPathText)"
      />

      <AppCombobox
        :model-value="detailForm.folder"
        :search="folderSearch"
        :items="folderSuggestions"
        label="Thư mục"
        :readonly="trashed"
        :error-messages="formErrors.folder"
        @update:search="val => emit('updateField', 'folderSearch', val)"
        @update:model-value="val => emit('updateField', 'folder', val)"
      />

      <AppSelect
        :model-value="detailForm.visibility"
        :items="MEDIA_VISIBILITY_OPTIONS"
        label="Quyền hiển thị"
        :readonly="trashed"
        :error-messages="formErrors.visibility"
        @update:model-value="val => emit('updateField', 'visibility', val)"
      />

      <AppTextarea
        :model-value="detailForm.altText"
        label="Alt ảnh"
        rows="2"
        auto-grow
        counter="255"
        :readonly="trashed"
        :error-messages="formErrors.altText"
        @update:model-value="val => emit('updateField', 'altText', val)"
      />

      <AppTextarea
        :model-value="detailForm.description"
        label="Mô tả"
        placeholder="Nhập mô tả chi tiết cho tệp..."
        persistent-placeholder
        rows="3"
        auto-grow
        counter="1000"
        :readonly="trashed"
        :error-messages="formErrors.description"
        @update:model-value="val => emit('updateField', 'description', val)"
      />

      <!-- Nhãn (Tags) -->
      <div>
        <VLabel class="mb-2 text-body-2 font-weight-medium text-high-emphasis">
          Nhãn (Tags)
        </VLabel>
        <div class="d-flex flex-wrap gap-2">
          <VChip
            v-for="tag in detailForm.tags"
            :key="tag"
            size="small"
            color="primary"
            variant="tonal"
            :closable="!trashed"
            @click:close="emit('removeTag', tag)"
          >
            {{ tag }}
          </VChip>

          <span
            v-if="trashed && !detailForm.tags.length"
            class="text-caption text-medium-emphasis"
          >
            Chưa có nhãn
          </span>

          <VChip
            v-if="!trashed && !isAddingTag"
            size="small"
            variant="outlined"
            color="secondary"
            prepend-icon="tabler-plus"
            class="cursor-pointer"
            @click="isAddingTag = true"
          >
            Thêm thẻ
          </VChip>
        </div>

        <div
          v-if="formErrors.tags"
          class="text-caption text-error mt-1"
        >
          {{ formErrors.tags }}
        </div>

        <div
          v-if="!trashed && isAddingTag"
          class="d-flex align-center gap-2 mt-2"
        >
          <AppTextField
            v-model="newTagText"
            placeholder="Nhập thẻ mới..."
            persistent-placeholder
            maxlength="50"
            class="flex-grow-1"
            @keyup.enter="submitNewTag"
            @keyup.esc="isAddingTag = false"
          />
          <IconBtn
            size="small"
            color="primary"
            @click="submitNewTag"
          >
            <VIcon icon="tabler-check" />
          </IconBtn>
        </div>
      </div>

      <VBtn
        v-if="!trashed"
        color="primary"
        variant="tonal"
        size="small"
        block
        prepend-icon="tabler-device-floppy"
        :loading="saving"
        :disabled="!isMetadataDirty"
        @click="emit('save')"
      >
        Lưu thay đổi
      </VBtn>
    </div>

    <VDivider class="mb-4" />

    <!-- Thông tin khác (Metadata động từ MediaAssetResource) -->
    <div>
      <div class="text-subtitle-1 font-weight-medium text-high-emphasis mb-3">
        Thông tin khác
      </div>

      <div class="d-flex flex-column gap-2 text-body-2">
        <div class="d-flex justify-space-between gap-2">
          <span class="text-medium-emphasis">Loại tệp</span>
          <span class="text-high-emphasis font-weight-medium text-end">{{ KIND_LABELS[asset.kind] || asset.kind }}</span>
        </div>

        <div class="d-flex justify-space-between gap-2">
          <span class="text-medium-emphasis">Kích thước</span>
          <span class="text-high-emphasis font-weight-medium text-end">{{ dimensionsText }}</span>
        </div>

        <div class="d-flex justify-space-between gap-2">
          <span class="text-medium-emphasis">Định dạng</span>
          <span class="text-high-emphasis font-weight-medium text-end">{{ asset.mime || '—' }}</span>
        </div>

        <div class="d-flex justify-space-between gap-2">
          <span class="text-medium-emphasis">Dung lượng</span>
          <span class="text-high-emphasis font-weight-medium text-end">{{ sizeDetailText }}</span>
        </div>

        <div class="d-flex justify-space-between gap-2">
          <span class="text-medium-emphasis">Lượt sử dụng</span>
          <span class="text-high-emphasis font-weight-medium text-end">{{ asset.usages_count ?? 0 }} vị trí</span>
        </div>

        <div class="d-flex justify-space-between gap-2">
          <span class="text-medium-emphasis">Nhóm kênh</span>
          <span class="text-high-emphasis font-weight-medium text-end">{{ asset.channel_group?.name || 'Dùng chung' }}</span>
        </div>

        <div class="d-flex justify-space-between align-center gap-2">
          <span class="text-medium-emphasis">Trạng thái</span>
          <VChip
            size="small"
            :color="trashed ? 'error' : 'success'"
            variant="tonal"
            label
          >
            {{ trashed ? 'Đã xóa' : 'Đang hoạt động' }}
          </VChip>
        </div>

        <div class="d-flex justify-space-between gap-2">
          <span class="text-medium-emphasis">Người tạo</span>
          <span class="text-high-emphasis font-weight-medium text-end">{{ asset.creator?.name || 'Hệ thống' }}</span>
        </div>

        <div class="d-flex justify-space-between gap-2">
          <span class="text-medium-emphasis">Cập nhật</span>
          <span class="text-high-emphasis font-weight-medium text-end">{{ fmtDateTime(asset.updated_at) || '—' }}</span>
        </div>
      </div>
    </div>
  </div>
</template>
