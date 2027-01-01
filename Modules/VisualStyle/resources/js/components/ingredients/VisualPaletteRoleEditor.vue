<!--
  =====================================================================
  CHỨC NĂNG FILE: Chọn vai trò, bỏ màu và xem thử cách phối màu trên mẫu in.
  =====================================================================
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - preview: lấy màu đầu tiên của mỗi vai trò. removeColor(): giữ lại ít nhất một màu.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: modelValue và disabled. OUTPUT: update:modelValue với danh sách mới.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { VISUAL_PALETTE_ROLES, swapVisualPaletteRole } from '../../utils/visualColorPalette'

const props = defineProps({ disabled: Boolean })
const colors = defineModel({ type: Array, required: true })

const preview = computed(() => {
  const result = {}

  for (const { role, hex } of colors.value)
    result[role] ??= hex

  return result
})

/** CHỨC NĂNG: Bỏ một màu nếu còn màu khác. INPUT: Vị trí. OUTPUT: Cập nhật danh sách màu. */
function removeColor(index) {
  if (!props.disabled && colors.value.length > 1)
    colors.value = colors.value.filter((_, position) => position !== index)
}
</script>

<template>
  <div>
    <div class="text-body-2 mb-2">
      Bấm vào ô màu để đổi vai trò hoặc bỏ màu.
    </div>
    <div class="palette-grid">
      <VMenu
        v-for="(color, index) in colors"
        :key="color.hex"
        :disabled="disabled"
      >
        <template #activator="{ props: menuProps }">
          <button
            v-bind="menuProps"
            type="button"
            class="rounded border overflow-hidden pb-2"
            :disabled="disabled"
            :aria-label="`Đổi vai trò màu ${color.hex}, hiện là ${VISUAL_PALETTE_ROLES[color.role]}`"
          >
            <span
              class="d-block palette-color mb-2"
              :style="{ backgroundColor: color.hex }"
            />
            <span class="d-block text-caption">{{ color.hex }}</span>
            <span class="text-body-2 font-weight-medium">{{ VISUAL_PALETTE_ROLES[color.role] }}</span>
            <VIcon
              icon="tabler-chevron-down"
              size="14"
            />
          </button>
        </template>
        <VList>
          <VListItem
            v-for="(label, role) in VISUAL_PALETTE_ROLES"
            :key="role"
            :title="label"
            :active="role === color.role"
            :disabled="disabled"
            @click="colors = swapVisualPaletteRole(colors, index, role)"
          />
          <VDivider />
          <VListItem
            prepend-icon="tabler-trash"
            title="Bỏ màu này"
            base-color="error"
            :disabled="disabled || colors.length === 1"
            @click="removeColor(index)"
          />
        </VList>
      </VMenu>
    </div>

    <div
      v-if="preview.background || preview.primary || preview.text || preview.accent"
      class="border rounded pa-4 mt-4 d-flex align-center justify-space-between flex-wrap gap-3 palette-preview"
      :style="{ backgroundColor: preview.background }"
      aria-label="Xem thử bảng màu"
    >
      <div v-if="preview.primary || preview.text">
        <div
          v-if="preview.primary"
          class="text-h4 font-weight-bold mb-1"
          :style="{ color: preview.primary }"
        >
          Hương trà mùa xuân
        </div>
        <div
          v-if="preview.text"
          class="text-body-2"
          :style="{ color: preview.text }"
        >
          Trà xanh hái sớm từ đồi cao
        </div>
      </div>
      <span
        v-if="preview.accent"
        class="rounded-pill palette-tag px-3 py-1 font-weight-medium"
        :style="{ color: preview.accent }"
      >Mới</span>
    </div>
  </div>
</template>

<style scoped>
.palette-grid {
  display: grid;
  gap: 8px;
  grid-template-columns: repeat(auto-fit, minmax(78px, 1fr));
}

.palette-color {
  block-size: 88px;
}

.palette-preview {
  min-block-size: 88px;
}

.palette-tag {
  border: 1px solid currentColor;
}
</style>
