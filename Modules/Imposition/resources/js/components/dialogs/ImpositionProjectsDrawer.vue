<!--
  =====================================================================
  CHỨC NĂNG FILE: Drawer trượt liệt kê danh sách phiên bình file đã lưu,
  hỗ trợ tìm kiếm theo mã/tiêu đề, mở lại phiên cũ hoặc xóa phiên nháp.
  =====================================================================
  PROPS : modelValue, projects, currentProjectId.
  EMITS : update:modelValue, select, delete, search, create.
  =====================================================================
-->
<script setup>
import { shallowRef } from 'vue'

defineProps({
  modelValue: { type: Boolean, default: false },
  projects: { type: Array, default: () => [] },
  currentProjectId: { type: Number, default: null },
})

const emit = defineEmits(['update:modelValue', 'select', 'delete', 'search', 'create'])

const keyword = shallowRef('')

function statusColor(status) {
  switch (status) {
    case 'exported': return 'success'
    case 'exporting': return 'warning'
    case 'layout_ready': return 'info'
    case 'failed': return 'error'
    default: return 'secondary'
  }
}

function onSearch() {
  emit('search', keyword.value.trim())
}
</script>

<template>
  <VNavigationDrawer
    :model-value="modelValue"
    location="start"
    temporary
    width="380"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="d-flex align-center justify-space-between pa-4 border-b">
      <div>
        <div class="text-subtitle-1 font-weight-semibold">
          Phiên bình file đã lưu
        </div>
        <div class="text-caption text-medium-emphasis">
          Chọn để mở lại trên bàn bình Artboard
        </div>
      </div>
      <VBtn
        icon="tabler-x"
        size="small"
        variant="text"
        @click="emit('update:modelValue', false)"
      />
    </div>

    <div class="pa-3 border-b d-flex gap-2">
      <VTextField
        v-model="keyword"
        placeholder="Tìm mã IMP- hoặc tiêu đề..."
        prepend-inner-icon="tabler-search"
        density="compact"
        variant="outlined"
        hide-details
        @keydown.enter="onSearch"
      />
      <VBtn
        color="primary"
        icon="tabler-plus"
        size="small"
        @click="emit('create')"
      />
    </div>

    <div class="pa-2 overflow-y-auto flex-grow-1">
      <div
        v-if="!projects.length"
        class="pa-6 text-center text-body-2 text-medium-emphasis"
      >
        Chưa có phiên bình nào.
      </div>

      <VCard
        v-for="proj in projects"
        :key="proj.id"
        variant="outlined"
        class="mb-2 pa-3 cursor-pointer"
        :class="{ 'border-primary': proj.id === currentProjectId }"
        @click="emit('select', proj.id)"
      >
        <div class="d-flex align-start justify-space-between gap-2">
          <div class="min-w-0">
            <div class="text-body-2 font-weight-semibold text-truncate">
              {{ proj.title }}
            </div>
            <div class="text-caption text-medium-emphasis">
              <code>{{ proj.code }}</code> · {{ proj.width_mm }}×{{ proj.height_mm }} mm
            </div>
          </div>
          <VBtn
            icon="tabler-trash"
            size="x-small"
            variant="text"
            color="error"
            @click.stop="emit('delete', proj)"
          />
        </div>

        <div class="d-flex flex-wrap align-center gap-1 mt-2">
          <VChip
            size="x-small"
            :color="statusColor(proj.status)"
            variant="tonal"
          >
            {{ proj.status_label || proj.status }}
          </VChip>
          <VChip
            v-if="proj.items_count"
            size="x-small"
            variant="tonal"
          >
            {{ proj.items_count }} mẫu
          </VChip>
          <VChip
            v-if="proj.order_id"
            size="x-small"
            color="info"
            variant="tonal"
          >
            Đơn #{{ proj.order_id }}
          </VChip>
        </div>
      </VCard>
    </div>
  </VNavigationDrawer>
</template>
