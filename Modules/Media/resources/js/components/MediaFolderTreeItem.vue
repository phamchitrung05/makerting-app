<!--
  =====================================================================
  CHỨC NĂNG FILE: Item đệ quy cho cây thư mục cột trái trang Media (hỗ trợ nhiều cấp).
  =====================================================================
  - Render từng nút thư mục `{id,name,count,googleDriveFolderId,isCustomDriveFolder,children?}`
  theo độ sâu `depth`.
  - Bấm chevron để mở/thu nhánh con; bấm dòng để lọc/bỏ lọc thư mục.
  - Hiển thị biểu tượng liên kết Google Drive (nếu có) và menu thao tác nhanh:
  Tạo thư mục con, Cấu hình Google Drive ID, Đồng bộ lên Drive, Xóa thư mục.
  =====================================================================
-->
<script setup>
defineProps({
  node: {
    type: Object,
    required: true,
  },
  depth: {
    type: Number,
    default: 0,
  },
  activeFolder: {
    type: String,
    default: '',
  },
  expandedFolders: {
    type: Object,
    default: () => ({}),
  },
  syncingPath: {
    type: String,
    default: '',
  },
  driveEnabled: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits([
  'select',
  'toggle',
  'createSubfolder',
  'editDrive',
  'syncDrive',
  'deleteFolder',
])

defineOptions({ name: 'MediaFolderTreeItem' })
</script>

<template>
  <div class="d-flex flex-column">
    <div
      class="nav-item folder-row rounded px-2 py-1 d-flex align-center justify-space-between gap-1 cursor-pointer"
      :class="{
        'nav-item--parent': depth === 0 && activeFolder === node.id,
        'nav-item--sub': depth > 0 && activeFolder === node.id,
      }"
      @click="emit('select', node)"
    >
      <div class="d-flex align-center flex-grow-1 media-truncate-wrap">
        <VIcon
          v-if="node.children?.length"
          :icon="expandedFolders[node.id] ? 'tabler-chevron-down' : 'tabler-chevron-right'"
          :size="depth === 0 ? 15 : 14"
          class="me-1 flex-shrink-0"
          @click.stop="emit('toggle', node)"
        />
        <VIcon
          :icon="activeFolder === node.id ? 'tabler-folder-open' : 'tabler-folder'"
          :size="depth === 0 ? 17 : 15"
          color="primary"
          class="me-2 flex-shrink-0"
        />
        <span
          class="text-body-1 text-truncate"
          :class="[
            depth === 0 ? 'text-high-emphasis font-weight-medium' : '',
            depth > 0 && activeFolder === node.id ? 'text-primary font-weight-medium' : '',
            depth > 0 && activeFolder !== node.id ? 'text-medium-emphasis' : '',
          ]"
        >
          {{ node.name }}
        </span>
      </div>

      <div class="d-flex align-center gap-1 flex-shrink-0">
        <VTooltip
          v-if="node.googleDriveFolderId"
          location="top"
        >
          <template #activator="{ props: tipProps }">
            <VIcon
              v-bind="tipProps"
              icon="tabler-brand-google-drive"
              size="14"
              :color="node.isCustomDriveFolder ? 'primary' : 'secondary'"
            />
          </template>
          <span>
            {{ node.isCustomDriveFolder ? 'Google Drive riêng' : 'Google Drive mặc định' }}:
            {{ node.googleDriveFolderName || node.googleDriveFolderId }}
          </span>
        </VTooltip>

        <span class="text-caption text-medium-emphasis">
          {{ node.count }}
        </span>

        <VProgressCircular
          v-if="syncingPath === node.id"
          indeterminate
          size="14"
          width="2"
          color="primary"
          class="ms-1"
        />

        <VMenu
          v-else
          location="bottom end"
        >
          <template #activator="{ props: menuProps }">
            <IconBtn
              v-bind="menuProps"
              size="x-small"
              density="compact"
              class="folder-action-btn"
              aria-label="Thao tác thư mục"
              @click.stop
            >
              <VIcon
                icon="tabler-dots-vertical"
                size="15"
              />
            </IconBtn>
          </template>

          <VList density="compact">
            <VListItem
              prepend-icon="tabler-folder-plus"
              title="Tạo thư mục con"
              @click="emit('createSubfolder', node)"
            />
            <VListItem
              v-if="node.id !== 'root'"
              prepend-icon="tabler-brand-google-drive"
              title="Cấu hình Google Drive"
              @click="emit('editDrive', node)"
            />
            <VListItem
              v-if="node.id !== 'root' && driveEnabled"
              prepend-icon="tabler-cloud-upload"
              title="Đồng bộ Google Drive"
              :disabled="Boolean(syncingPath)"
              @click="emit('syncDrive', node)"
            />
            <template v-if="node.id !== 'root'">
              <VDivider class="my-1" />
              <VListItem
                prepend-icon="tabler-trash"
                title="Xóa thư mục"
                class="text-error"
                @click="emit('deleteFolder', node)"
              />
            </template>
          </VList>
        </VMenu>
      </div>
    </div>

    <div
      v-if="node.children?.length && expandedFolders[node.id]"
      class="d-flex flex-column ms-5 gap-2 my-1"
    >
      <MediaFolderTreeItem
        v-for="sub in node.children"
        :key="sub.id"
        :node="sub"
        :depth="depth + 1"
        :active-folder="activeFolder"
        :expanded-folders="expandedFolders"
        :syncing-path="syncingPath"
        :drive-enabled="driveEnabled"
        @select="emit('select', $event)"
        @toggle="emit('toggle', $event)"
        @create-subfolder="emit('createSubfolder', $event)"
        @edit-drive="emit('editDrive', $event)"
        @sync-drive="emit('syncDrive', $event)"
        @delete-folder="emit('deleteFolder', $event)"
      />
    </div>
  </div>
</template>

<style scoped>
.folder-action-btn {
  opacity: 0.45;
  transition: opacity 0.15s ease;
}

.folder-row:hover .folder-action-btn,
.folder-action-btn:focus-visible {
  opacity: 1;
}
</style>
