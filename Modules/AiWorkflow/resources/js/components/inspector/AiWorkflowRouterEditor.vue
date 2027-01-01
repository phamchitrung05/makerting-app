<!--
  =====================================================================
  CHỨC NĂNG FILE: Cấu hình nhánh ý định của AI Router.
  CÁC HÀM/METHOD TRONG FILE: routerBranches; addRouterBranch, updateRouterBranch, removeRouterBranch.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: props dữ liệu cấu hình và catalog.
  - OUTPUT: Form tiếng Việt; sự kiện patch / điều phối tương ứng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import { slugifyWorkflowCode } from '../../utils/aiWorkflowMeta'

const props = defineProps({
  data: { type: Object, required: true },
})

const emit = defineEmits(['patch'])

defineOptions({ name: 'AiWorkflowRouterEditor' })

/** INPUT: props.data.branches. OUTPUT: nhánh hiện tại hoặc danh sách rỗng khi cấu hình chưa hợp lệ. */
const routerBranches = computed(() => {
  return Array.isArray(props.data?.branches) ? props.data.branches : []
})

/** INPUT: nhánh hiện tại. OUTPUT: thêm nhánh qua sự kiện patch; không sửa props. */
function addRouterBranch() {
  const idx = routerBranches.value.length + 1

  const next = [
    ...routerBranches.value.map(b => ({ ...b })),
    { key: `branch_${idx}`, label: `Nhánh ${idx}`, keywords: [] },
  ]

  emit('patch', { branches: next })
}

/** INPUT: idx, field, val. OUTPUT: cập nhật cấu hình qua sự kiện; không sửa props. */
function updateRouterBranch(idx, field, val) {
  const next = routerBranches.value.map((b, i) => {
    if (i !== idx)
      return { ...b }

    if (field === 'key')
      return { ...b, key: slugifyWorkflowCode(val) }

    if (field === 'keywords') {
      const list = String(val || '')
        .split(',')
        .map(s => s.trim())
        .filter(Boolean)

      return { ...b, keywords: list }
    }

    return { ...b, [field]: val }
  })

  emit('patch', { branches: next })
}

/** INPUT: idx. OUTPUT: cập nhật cấu hình qua sự kiện; không sửa props. */
function removeRouterBranch(idx) {
  emit('patch', { branches: routerBranches.value.filter((_, i) => i !== idx) })
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <VSwitch
      :model-value="props.data?.enable_keyword_fast_path !== false"
      label="Ưu tiên bắt từ khóa nhanh (PHP · 0 token)"
      color="info"
      density="compact"
      hide-details
      @update:model-value="val => emit('patch', { enable_keyword_fast_path: Boolean(val) })"
    />

    <div class="d-flex align-center justify-space-between">
      <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">
        Các nhánh ý định ({{ routerBranches.length }})
      </span>
      <VBtn
        size="x-small"
        color="primary"
        variant="tonal"
        prepend-icon="tabler-plus"
        @click="addRouterBranch"
      >
        Thêm nhánh
      </VBtn>
    </div>

    <div
      v-for="(branch, idx) in routerBranches"
      :key="idx"
      class="pa-3 border rounded-lg d-flex flex-column gap-2"
    >
      <div class="d-flex align-center justify-space-between">
        <code class="text-caption text-primary">{{ branch.key || '...' }}</code>
        <VBtn
          icon="tabler-trash"
          size="x-small"
          variant="text"
          color="error"
          @click="removeRouterBranch(idx)"
        />
      </div>

      <AppTextField
        :model-value="branch.key"
        label="Mã cổng ra (key) *"
        density="compact"
        @update:model-value="val => updateRouterBranch(idx, 'key', val)"
      />

      <AppTextField
        :model-value="branch.label"
        label="Tên hiển thị nhánh"
        density="compact"
        @update:model-value="val => updateRouterBranch(idx, 'label', val)"
      />

      <AppTextField
        :model-value="Array.isArray(branch.keywords) ? branch.keywords.join(', ') : ''"
        label="Từ khóa nhận diện nhanh (cách bằng dấu phẩy)"
        placeholder="tem, decal, nhãn dán"
        density="compact"
        @update:model-value="val => updateRouterBranch(idx, 'keywords', val)"
      />
    </div>

    <AppTextarea
      :model-value="props.data?.instruction || ''"
      label="Hướng dẫn phân loại bổ sung cho AI"
      rows="2"
      auto-grow
      density="compact"
      @update:model-value="val => emit('patch', { instruction: val })"
    />
  </div>
</template>
