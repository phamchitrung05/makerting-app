<!--
  =====================================================================
  CHỨC NĂNG FILE: Xem thử mẫu in và chỉnh vai trò từng màu trong bảng.
  =====================================================================
  CÁC HÀM/METHOD TRONG FILE:
  - preview, firstAccent: lấy màu đầu mỗi vai trò và màu nhấn dùng khi phối.
  - rows, roleLabel(): xếp màu theo mức quan trọng, tách màu nhấn dự phòng.
  - locked(), removeColor(): bảo vệ hai màu chính khi phối và giữ lại ít nhất một màu.
  - prioritizeVisualAccent(), swapVisualPaletteRole(): sắp màu nhấn và đổi vai trò.
  INPUT/OUTPUT CỦA CLASS (tổng thể):
  - INPUT: modelValue, lockMains và disabled. OUTPUT: update:modelValue với danh sách mới.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { VISUAL_PALETTE_ROLES, prioritizeVisualAccent, swapVisualPaletteRole } from '../../utils/visualColorPalette'

const props = defineProps({ disabled: Boolean, lockMains: Boolean })
const colors = defineModel({ type: Array, required: true })
const firstAccent = computed(() => colors.value.findIndex(color => color.role === 'accent'))

const order = ['primary', 'secondary', 'background', 'text', 'accent']

/** Chỉ đổi thứ tự hiển thị, giữ vị trí gốc vì thứ tự màu nhấn quyết định màu được dùng khi phối. */
const rows = computed(() => colors.value
  .map((color, index) => ({ color, index }))
  .sort((a, b) => order.indexOf(a.color.role) - order.indexOf(b.color.role) || a.index - b.index))

const preview = computed(() => {
  const result = {}

  for (const { role, hex } of colors.value)
    result[role] ??= hex

  return result
})

/** INPUT: Vai trò hiện tại hoặc đích. OUTPUT: Chặn cả đổi trực tiếp và đổi chỗ với hai màu chính. */
function locked(role) {
  return props.lockMains && (role === 'primary' || role === 'secondary')
}

/** INPUT: Màu và vị trí gốc. OUTPUT: Tên vai trò, phân biệt màu nhấn không dùng khi phối. */
function roleLabel(color, index) {
  return color.role === 'accent' && index !== firstAccent.value ? 'Nhấn dự phòng' : VISUAL_PALETTE_ROLES[color.role]
}

/** CHỨC NĂNG: Bỏ một màu nếu còn màu khác. INPUT: Vị trí. OUTPUT: Cập nhật danh sách màu. */
function removeColor(index) {
  if (!props.disabled && !locked(colors.value[index].role) && colors.value.length > 1)
    colors.value = colors.value.filter((_, position) => position !== index)
}
</script>

<template>
  <div>
    <div class="text-subtitle-1 font-weight-medium mb-2">
      Xem thử
    </div>
    <div
      class="palette-preview border rounded overflow-hidden d-flex flex-column"
      :style="{ backgroundColor: preview.background }"
      aria-label="Xem thử bảng màu"
    >
      <div class="palette-preview__body flex-grow-1 d-flex flex-column justify-center pa-5">
        <span
          v-if="preview.accent"
          class="palette-tag rounded-pill px-3 py-1 text-body-2 font-weight-medium"
          :style="{ color: preview.accent }"
        >Mới</span>
        <div
          v-if="preview.primary"
          class="text-h4 font-weight-bold mb-1"
          :style="{ color: preview.primary }"
        >
          Hương trà mùa xuân
        </div>
        <div
          v-if="preview.text"
          class="text-body-1"
          :style="{ color: preview.text }"
        >
          Trà xanh hái sớm từ đồi cao
        </div>
      </div>
      <div
        v-if="preview.secondary"
        class="palette-preview__band"
        :style="{ backgroundColor: preview.secondary }"
      />
    </div>

    <div class="text-subtitle-1 font-weight-medium mt-5 mb-2">
      Màu trong bảng
    </div>
    <div class="palette-grid">
      <VMenu
        v-for="{ color, index } in rows"
        :key="color.hex"
        :disabled="disabled || locked(color.role)"
      >
        <template #activator="{ props: menuProps }">
          <button
            v-bind="menuProps"
            type="button"
            class="palette-cell border rounded overflow-hidden d-flex align-center text-start"
            :class="{ 'palette-cell--spare': color.role === 'accent' && index !== firstAccent }"
            :disabled="disabled || locked(color.role)"
            :aria-label="`${roleLabel(color, index)}, ${color.hex}${locked(color.role) ? ', đổi ở mục Hai màu chính' : ''}`"
          >
            <span
              class="palette-color"
              :style="{ backgroundColor: color.hex }"
            />
            <span class="palette-cell__text flex-grow-1 px-2 py-1">
              <span class="d-block text-body-2 font-weight-medium">{{ roleLabel(color, index) }}</span>
              <span class="d-block text-caption text-medium-emphasis text-no-wrap">{{ color.hex }}</span>
            </span>
            <VIcon
              :icon="locked(color.role) ? 'tabler-lock' : 'tabler-chevron-down'"
              size="16"
              class="me-1 me-sm-2"
            />
          </button>
        </template>
        <VList>
          <template v-if="color.role === 'accent' && index !== firstAccent">
            <VListItem
              prepend-icon="tabler-check"
              title="Dùng làm màu nhấn khi phối"
              :disabled="disabled"
              @click="colors = prioritizeVisualAccent(colors, index)"
            />
            <VDivider />
          </template>
          <VListSubheader>Đổi vai trò</VListSubheader>
          <VListItem
            v-for="(label, role) in VISUAL_PALETTE_ROLES"
            :key="role"
            :title="label"
            :active="role === color.role"
            :disabled="disabled || locked(role)"
            @click="!locked(role) && (colors = swapVisualPaletteRole(colors, index, role))"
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
    <div class="text-body-2 text-medium-emphasis mt-2">
      Bấm vào ô để đổi vai trò hoặc bỏ màu.
      <span v-if="colors.filter(color => color.role === 'accent').length > 1">Khi phối mẫu, hệ thống không dùng màu nhấn dự phòng.</span>
    </div>
  </div>
</template>

<style scoped>
.palette-grid {
  display: grid;
  gap: 8px;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.palette-cell:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 2px;
}

.palette-cell--spare {
  border-style: dashed !important;
}

.palette-cell__text {
  min-inline-size: 0;
}

.palette-color {
  flex: 0 0 auto;
  align-self: stretch;
  inline-size: 2.5rem;
  min-block-size: 3rem;
}

@media (max-width: 599px) {
  .palette-color {
    inline-size: 1.5rem;
  }
}

.palette-preview {
  min-block-size: 11rem;
}

.palette-preview__body {
  position: relative;
}

.palette-preview__band {
  block-size: 1.75rem;
}

.palette-tag {
  position: absolute;
  border: 1px solid currentColor;
  inset-block-start: 12px;
  inset-inline-end: 12px;
}
</style>
