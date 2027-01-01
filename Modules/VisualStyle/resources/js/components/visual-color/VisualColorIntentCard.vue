<!--
  =====================================================================
  CHỨC NĂNG FILE: Hiện cách hệ thống hiểu màu và cho nhân viên chỉnh từng mục.
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - labels, chips, roleOptions, selectedHex, swapsRole: dựng nhãn, danh sách và gợi ý.
  - openEditor(), closeEditor(), save(): sửa bản nháp, trả tiêu điểm và phát thay đổi.
  - Theo dõi state để đóng bản nháp khi đổi yêu cầu hoặc ca.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): state, colors, roleLabels → read, edit.
  =====================================================================
-->
<script setup>
import { computed, nextTick, ref, shallowRef, watch } from 'vue'
import { visualIntentHex } from '../../utils/visualColorIntent'
import { VISUAL_PALETTE_ROLES } from '../../utils/visualColorPalette'

const props = defineProps({
  state: { type: Object, required: true },
  colors: { type: Array, default: () => [] },
  roleLabels: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['read', 'edit'])
const draft = ref(null)
const editor = shallowRef(null)
let trigger = null

const labels = computed(() => ({ ...VISUAL_PALETTE_ROLES, ...props.roleLabels }))

const chips = computed(() => ['roles', 'avoid'].flatMap(group =>
  (props.state.intent?.[group] || []).map((item, index) => {
    const role = labels.value[item.role]
    const prefix = group === 'roles' ? role : 'Tránh'
    const suffix = group === 'avoid' && role ? ` (${role})` : ''

    return { group, index, ...item, label: `${prefix}: ${item.name || item.hex}${suffix}` }
  }),
))

const roleOptions = computed(() => {
  const options = Object.keys(VISUAL_PALETTE_ROLES).map(value => ({ value, title: labels.value[value] }))
  if (draft.value?.group === 'avoid')
    return [{ title: 'Mọi vai trò', value: null }, ...options]
  if (draft.value?.index === -1)
    return options.filter(opt => opt.value === 'accent' || !props.state.intent?.roles.some(c => c.role === opt.value))

  return options
})

const selectedHex = computed(() => visualIntentHex(draft.value?.hex))
const catalogColor = computed(() => props.colors.find(c => c.hex === selectedHex.value))

const swapsRole = computed(() => draft.value?.group === 'roles' && draft.value.role !== 'accent'
  && props.state.intent?.roles.some((c, i) => i !== draft.value.index && c.role === draft.value.role))

watch(() => props.state, () => {
  draft.value = null
})

/** INPUT: Nút mở, nhóm và màu tùy chọn. OUTPUT: Bản nháp riêng, tiêu điểm trong ô sửa. */
async function openEditor(event, group, item) {
  trigger = event.currentTarget
  draft.value = { group, index: item?.index ?? -1, role: item?.role, hex: item?.hex || '' }
  draft.value.role ??= roleOptions.value[0].value
  await nextTick()
  editor.value?.focus()
}

/** INPUT: Không. OUTPUT: Bỏ bản nháp và trả tiêu điểm về nút mở. */
function closeEditor() {
  draft.value = null
  trigger?.focus()
}

/** INPUT: Bản nháp hợp lệ hoặc cờ xóa. OUTPUT: Phát vị trí và màu mới, không gọi API. */
function save(remove = false) {
  const { group, index, role } = draft.value
  const hex = selectedHex.value
  if (!remove && !hex)
    return

  const original = props.state.intent?.[group][index]
  const name = catalogColor.value?.name ?? (original?.hex === hex ? original.name : null)

  if (remove || original?.role !== role || original?.hex !== hex)
    emit('edit', { group, index, color: remove ? null : { role, hex, name } })
  closeEditor()
}
</script>

<template>
  <section
    class="visual-intent rounded border pa-3 d-flex flex-column gap-2"
    aria-label="Hệ thống hiểu"
  >
    <div class="d-flex flex-wrap align-center gap-2">
      <span class="text-body-2 font-weight-medium">Hệ thống hiểu</span>
      <VChip
        v-if="state.manual"
        size="small"
        color="primary"
      >
        Đã sửa tay
      </VChip>
      <VBtn
        type="button"
        size="small"
        variant="text"
        class="ms-auto"
        prepend-icon="tabler-refresh"
        :disabled="!state.canRead"
        @click="emit('read')"
      >
        Đọc lại
      </VBtn>
    </div>
    <div
      aria-live="polite"
      class="text-body-2"
    >
      <div v-if="state.loading">
        Đang đọc yêu cầu màu…
      </div>
      <div
        v-else-if="state.changed"
        class="text-warning"
      >
        Yêu cầu đã đổi. Khi gửi vẫn dùng màu đã sửa tay. Đọc lại sẽ thay phần này.
      </div>
      <div
        v-if="state.notice"
        class="text-warning"
      >
        {{ state.notice }}
      </div>
      <div
        v-if="state.intent && !chips.length && !state.intent.questions.length"
        class="text-caption text-medium-emphasis"
      >
        Khách không yêu cầu màu, dùng màu của bảng màu hoặc Style
      </div>
      <div
        v-else-if="!state.intent && !state.notice && !state.loading"
        class="text-caption text-medium-emphasis"
      >
        Rời ô yêu cầu để xem màu hoặc thêm màu bên dưới.
      </div>
    </div>
    <div
      v-if="chips.length"
      class="d-flex flex-wrap gap-2"
    >
      <VChip
        v-for="chip in chips"
        :key="`${chip.group}-${chip.index}`"
        role="button"
        :aria-label="`Sửa hoặc xóa ${chip.label}`"
        :color="chip.group === 'avoid' ? 'warning' : 'secondary'"
        append-icon="tabler-pencil"
        class="visual-intent-chip"
        @click="openEditor($event, chip.group, chip)"
      >
        <span
          class="rounded-circle border me-2 flex-shrink-0"
          :style="{ backgroundColor: chip.hex, inlineSize: '14px', blockSize: '14px' }"
        />
        {{ chip.label }}
      </VChip>
    </div>
    <div
      v-for="(question, index) in state.intent?.questions"
      :key="index"
      class="d-flex align-center gap-2 text-body-2 text-warning"
    >
      <VIcon icon="tabler-help-circle" />
      <span>{{ question }}</span>
      <VBtn
        type="button"
        icon="tabler-x"
        variant="text"
        size="small"
        class="ms-auto"
        :aria-label="`Xóa câu hỏi đã trả lời: ${question}`"
        @click="emit('edit', { group: 'questions', index })"
      />
    </div>
    <div class="d-flex flex-wrap gap-1">
      <VBtn
        v-for="group in ['roles', 'avoid']"
        :key="group"
        type="button"
        variant="tonal"
        size="small"
        prepend-icon="tabler-plus"
        :disabled="state.loading || state.intent?.[group].length >= 8"
        @click="openEditor($event, group)"
      >
        {{ group === 'roles' ? 'Thêm màu' : 'Thêm màu cần tránh' }}
      </VBtn>
    </div>
    <div
      v-if="draft"
      ref="editor"
      tabindex="-1"
      role="group"
      :aria-label="draft.group === 'roles' ? 'Chọn màu' : 'Chọn màu cần tránh'"
      class="d-flex flex-column gap-2 pt-2"
      @keydown.esc.stop="closeEditor"
    >
      <AppSelect
        v-model="draft.role"
        :label="draft.group === 'roles' ? 'Vai trò' : 'Tránh ở vai trò'"
        :items="roleOptions"
      />
      <span
        v-if="swapsRole"
        class="text-caption text-medium-emphasis"
      >Hai màu sẽ đổi vai trò cho nhau.</span>
      <AppSelect
        :model-value="catalogColor?.hex ?? null"
        label="Tên màu"
        :items="colors"
        item-title="name"
        item-value="hex"
        @update:model-value="draft.hex = $event"
      />
      <AppTextField
        v-model="draft.hex"
        label="Hoặc nhập mã màu"
        placeholder="#RRGGBB"
        :error-messages="draft.hex && !selectedHex ? 'Nhập dấu # và 6 ký tự từ 0–9 hoặc A–F.' : ''"
        @keydown.enter.prevent="save(false)"
      />
      <div class="d-flex flex-wrap gap-2 justify-end">
        <VBtn
          v-if="draft.index !== -1"
          type="button"
          variant="text"
          size="small"
          color="error"
          class="me-auto"
          @click="save(true)"
        >
          Xóa
        </VBtn>
        <VBtn
          type="button"
          variant="text"
          size="small"
          @click="closeEditor"
        >
          Hủy
        </VBtn>
        <VBtn
          type="button"
          size="small"
          :disabled="!selectedHex"
          @click="save(false)"
        >
          Lưu
        </VBtn>
      </div>
    </div>
  </section>
</template>

<style scoped>
.visual-intent {
  min-inline-size: 0;
  overflow-wrap: anywhere;
}

.visual-intent-chip {
  block-size: auto;
  min-block-size: 32px;
  white-space: normal;
}
</style>
