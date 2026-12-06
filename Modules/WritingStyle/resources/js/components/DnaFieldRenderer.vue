<!--
  =====================================================================
  CHỨC NĂNG FILE: Schema-Driven Field Renderer tự vẽ widget từ
  `config/dna_blueprint.php` (hỗ trợ cả chỉnh sửa overrides & chỉ đọc).
  =====================================================================

  Hỗ trợ toàn bộ 6 loại field chuẩn của `DnaBlueprintService`:
  - `enum` (select) & `multi_enum` (multi-select)
  - `tags` (chip-input)
  - `bipolar_scale` (bipolar-slider -2..+2 kèm nhãn 2 đầu)
  - `text` / `textarea` / `number` / `boolean`
  - `object_list` (danh sách object nhiều cột theo `spec.item_fields`)

  Đồng thời hiển thị huy hiệu độ tin cậy (`observed` / `inferred` / `unknown`),
  phạm vi (`cross_sample` / `single_sample`), nút khôi phục giá trị AI gốc
  khi field đã có override, và danh sách trích dẫn nguyên văn `evidence`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : fieldKey, spec, modelValue, meta, evidenceMap, readonly.
  - OUTPUT: Emit `update:modelValue` khi người dùng chỉnh giá trị, `reset` khi khôi phục.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref } from 'vue'
import { DNA_SCOPE_META, DNA_STATE_META, formatFieldDisplay } from '../utils/writingDna'
import '../styles/writingChips.css'

const props = defineProps({
  fieldKey: {
    type: String,
    required: true,
  },
  spec: {
    type: Object,
    required: true,
  },
  modelValue: {
    type: [String, Number, Boolean, Array, Object],
    default: null,
  },
  meta: {
    type: Object,
    default: () => ({
      supportsState: false,
      state: 'observed',
      scope: 'single_sample',
      evidenceIds: [],
      overridden: false,
    }),
  },
  evidenceMap: {
    type: Object,
    default: () => ({}),
  },
  readonly: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'reset'])

const newTagText = ref('')
const showEvidence = ref(false)

const fieldType = computed(() => String(props.spec?.type || 'text').toLowerCase())

const stateBadge = computed(() => {
  const key = props.meta?.state || 'unknown'

  return DNA_STATE_META[key] || DNA_STATE_META.unknown
})

const scopeBadge = computed(() => {
  const key = props.meta?.scope || 'single_sample'

  return DNA_SCOPE_META[key] || DNA_SCOPE_META.single_sample
})

const linkedEvidence = computed(() => {
  const ids = Array.isArray(props.meta?.evidenceIds) ? props.meta.evidenceIds : []

  return ids
    .map(id => props.evidenceMap?.[id] || { id, sample_index: 0, excerpt: '' })
    .filter(item => item.excerpt)
})

const selectItems = computed(() => {
  const opts = Array.isArray(props.spec?.options) ? props.spec.options : []
  const labels = props.spec?.option_labels || {}

  return opts.map(val => ({
    title: labels[val] || String(val),
    value: val,
  }))
})

const tagList = computed(() => (Array.isArray(props.modelValue) ? props.modelValue : []))

const objectList = computed(() => (Array.isArray(props.modelValue) ? props.modelValue : []))

const bipolarValue = computed(() => {
  const num = Number(props.modelValue)

  return Number.isNaN(num) ? 0 : num
})

function updateValue(val) {
  if (props.readonly)
    return

  emit('update:modelValue', val)
}

function addTag() {
  if (props.readonly)
    return

  const clean = newTagText.value.trim()
  if (!clean)
    return

  const maxItems = Number(props.spec?.max_items || 20)
  if (tagList.value.length >= maxItems)
    return

  if (!tagList.value.includes(clean))
    updateValue([...tagList.value, clean])

  newTagText.value = ''
}

function removeTag(index) {
  if (props.readonly)
    return

  const next = tagList.value.filter((_, idx) => idx !== index)

  updateValue(next)
}

function addObjectRow() {
  if (props.readonly)
    return

  const maxItems = Number(props.spec?.max_items || 10)
  if (objectList.value.length >= maxItems)
    return

  const itemFields = props.spec?.item_fields || {}
  const emptyRow = {}
  for (const [k, fSpec] of Object.entries(itemFields))
    emptyRow[k] = fSpec?.type === 'integer' || fSpec?.type === 'number' ? 0 : ''

  updateValue([...objectList.value, emptyRow])
}

function updateObjectRow(idx, key, val) {
  if (props.readonly)
    return

  const next = objectList.value.map((row, rIdx) => (
    rIdx === idx ? { ...(row || {}), [key]: val } : row
  ))

  updateValue(next)
}

function removeObjectRow(idx) {
  if (props.readonly)
    return

  updateValue(objectList.value.filter((_, rIdx) => rIdx !== idx))
}
</script>

<template>
  <div class="dna-field-card border rounded pa-3 h-100">
    <!-- Header nhãn field + trạng thái tin cậy -->
    <div class="d-flex flex-wrap align-center justify-space-between gap-2 mb-2">
      <div class="d-flex align-center flex-wrap gap-2">
        <span class="text-body-2 font-weight-semibold">
          {{ spec.label || fieldKey }}
        </span>

        <VChip
          v-if="meta?.overridden"
          size="x-small"
          color="warning"
          variant="tonal"
          prepend-icon="tabler-edit"
          class="writing-wrap-chip"
        >
          Đã chỉnh tay
        </VChip>
      </div>

      <div class="d-flex align-center flex-wrap gap-1">
        <VChip
          v-if="meta?.supportsState"
          size="x-small"
          :color="stateBadge.color"
          variant="tonal"
          :prepend-icon="stateBadge.icon"
          class="writing-wrap-chip"
        >
          {{ stateBadge.shortLabel }}
        </VChip>

        <VChip
          v-if="meta?.supportsState && meta?.state !== 'unknown' && meta?.scope === 'cross_sample'"
          size="x-small"
          :color="scopeBadge.color"
          variant="tonal"
          class="writing-wrap-chip"
        >
          {{ scopeBadge.label }}
        </VChip>

        <VBtn
          v-if="linkedEvidence.length"
          size="x-small"
          variant="text"
          color="primary"
          prepend-icon="tabler-quote"
          @click="showEvidence = !showEvidence"
        >
          {{ linkedEvidence.length }}
        </VBtn>

        <IconBtn
          v-if="meta?.overridden && !readonly"
          size="x-small"
          aria-label="Khôi phục theo AI"
          title="Khôi phục giá trị AI gốc"
          @click="emit('reset')"
        >
          <VIcon
            icon="tabler-rotate-clockwise"
            size="15"
          />
        </IconBtn>
      </div>
    </div>

    <!-- Chế độ chỉ đọc (dùng trong Dialog chi tiết) -->
    <template v-if="readonly">
      <div
        v-if="fieldType === 'tags' || fieldType === 'multi_enum'"
        class="d-flex flex-wrap gap-1"
      >
        <VChip
          v-for="(item, idx) in (Array.isArray(modelValue) ? modelValue : [])"
          :key="idx"
          size="small"
          variant="tonal"
          color="primary"
          class="writing-wrap-chip"
        >
          {{ spec?.option_labels?.[item] || item }}
        </VChip>
        <span
          v-if="!Array.isArray(modelValue) || modelValue.length === 0"
          class="text-caption text-medium-emphasis"
        >
          Chưa có dữ liệu
        </span>
      </div>

      <div
        v-else-if="fieldType === 'bipolar_scale'"
        class="pt-1"
      >
        <div class="d-flex justify-space-between text-caption text-medium-emphasis mb-1">
          <span>{{ spec.left_label }}</span>
          <strong class="text-primary">{{ bipolarValue > 0 ? `+${bipolarValue}` : bipolarValue }}</strong>
          <span>{{ spec.right_label }}</span>
        </div>
        <VSlider
          :model-value="bipolarValue"
          :min="Number(spec.min ?? -2)"
          :max="Number(spec.max ?? 2)"
          :step="1"
          show-ticks="always"
          tick-size="4"
          readonly
          hide-details
          density="compact"
          color="primary"
        />
      </div>

      <div
        v-else-if="fieldType === 'object_list'"
        class="d-flex flex-column gap-2"
      >
        <div
          v-for="(row, rIdx) in objectList"
          :key="rIdx"
          class="bg-var-theme-background rounded pa-2 text-body-2"
        >
          <div
            v-for="(fSpec, fKey) in (spec.item_fields || {})"
            :key="fKey"
            class="mb-1"
          >
            <span class="text-caption text-medium-emphasis me-1">{{ fSpec.label || fKey }}:</span>
            <span>{{ row?.[fKey] ?? '—' }}</span>
          </div>
        </div>
        <span
          v-if="objectList.length === 0"
          class="text-caption text-medium-emphasis"
        >
          Chưa có dữ liệu
        </span>
      </div>

      <div
        v-else
        class="text-body-2"
      >
        {{ formatFieldDisplay(spec, modelValue) }}
      </div>
    </template>

    <!-- Chế độ chỉnh sửa (tạo mới / cập nhật overrides_json) -->
    <template v-else>
      <AppSelect
        v-if="fieldType === 'enum'"
        :model-value="modelValue || null"
        :items="selectItems"
        clearable
        density="compact"
        placeholder="Chọn giá trị..."
        hide-details
        @update:model-value="updateValue"
      />

      <AppSelect
        v-else-if="fieldType === 'multi_enum'"
        :model-value="Array.isArray(modelValue) ? modelValue : []"
        :items="selectItems"
        multiple
        chips
        closable-chips
        density="compact"
        placeholder="Chọn một hoặc nhiều..."
        hide-details
        class="writing-wrap-select-chips"
        @update:model-value="updateValue"
      />

      <div v-else-if="fieldType === 'tags'">
        <div
          v-if="tagList.length"
          class="d-flex flex-wrap gap-1 mb-2"
        >
          <VChip
            v-for="(tag, tIdx) in tagList"
            :key="`${tag}-${tIdx}`"
            size="small"
            color="primary"
            variant="tonal"
            closable
            class="writing-wrap-chip"
            @click:close="removeTag(tIdx)"
          >
            {{ tag }}
          </VChip>
        </div>
        <div class="d-flex align-center gap-2">
          <AppTextField
            v-model="newTagText"
            density="compact"
            :placeholder="spec?.ui?.placeholder || 'Nhập giá trị rồi nhấn Enter...'"
            hide-details
            @keyup.enter.prevent="addTag"
          />
          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            @click="addTag"
          >
            Thêm
          </VBtn>
        </div>
      </div>

      <div v-else-if="fieldType === 'bipolar_scale'">
        <div class="d-flex justify-space-between text-caption text-medium-emphasis mb-1">
          <span>{{ spec.left_label }}</span>
          <VChip
            size="x-small"
            color="primary"
            variant="tonal"
            class="flex-shrink-0"
          >
            {{ bipolarValue > 0 ? `+${bipolarValue}` : bipolarValue }}
          </VChip>
          <span>{{ spec.right_label }}</span>
        </div>
        <VSlider
          :model-value="bipolarValue"
          :min="Number(spec.min ?? -2)"
          :max="Number(spec.max ?? 2)"
          :step="1"
          show-ticks="always"
          tick-size="4"
          hide-details
          density="compact"
          color="primary"
          @update:model-value="updateValue"
        />
      </div>

      <AppTextarea
        v-else-if="fieldType === 'textarea'"
        :model-value="modelValue || ''"
        :rows="Number(spec?.ui?.rows || 2)"
        density="compact"
        placeholder="Nhập nội dung mô tả..."
        hide-details
        @update:model-value="updateValue"
      />

      <AppTextField
        v-else-if="fieldType === 'number'"
        :model-value="modelValue"
        type="number"
        step="0.01"
        density="compact"
        hide-details
        @update:model-value="val => updateValue(val === '' ? null : Number(val))"
      />

      <VSwitch
        v-else-if="fieldType === 'boolean'"
        :model-value="Boolean(modelValue)"
        color="primary"
        hide-details
        @update:model-value="updateValue"
      />

      <div
        v-else-if="fieldType === 'object_list'"
        class="d-flex flex-column gap-2"
      >
        <div
          v-for="(row, rIdx) in objectList"
          :key="rIdx"
          class="border rounded pa-2 position-relative"
        >
          <VRow dense>
            <VCol
              v-for="(fSpec, fKey) in (spec.item_fields || {})"
              :key="fKey"
              cols="12"
              :sm="Object.keys(spec.item_fields || {}).length <= 2 ? 6 : 4"
            >
              <AppTextField
                :model-value="row?.[fKey] ?? ''"
                :label="fSpec.label || fKey"
                density="compact"
                hide-details
                @update:model-value="val => updateObjectRow(rIdx, fKey, val)"
              />
            </VCol>
          </VRow>
          <div class="d-flex justify-end mt-2">
            <VBtn
              size="x-small"
              variant="text"
              color="error"
              prepend-icon="tabler-trash"
              @click="removeObjectRow(rIdx)"
            >
              Xóa dòng
            </VBtn>
          </div>
        </div>

        <div>
          <VBtn
            size="small"
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-plus"
            @click="addObjectRow"
          >
            Thêm mục
          </VBtn>
        </div>
      </div>

      <AppTextField
        v-else
        :model-value="modelValue || ''"
        density="compact"
        placeholder="Nhập giá trị..."
        hide-details
        @update:model-value="updateValue"
      />
    </template>

    <!-- Trích dẫn nguyên văn từ bài mẫu nguồn -->
    <VExpandTransition>
      <div
        v-if="showEvidence && linkedEvidence.length"
        class="mt-3 pt-2 border-t"
      >
        <div class="text-caption font-weight-medium text-medium-emphasis mb-1">
          Bằng chứng nguyên văn từ bài mẫu:
        </div>
        <div
          v-for="ev in linkedEvidence"
          :key="ev.id"
          class="text-caption bg-var-theme-background rounded pa-2 mb-1"
        >
          <strong class="me-1">[{{ ev.id }} • Mẫu #{{ Number(ev.sample_index ?? 0) + 1 }}]</strong>
          "{{ ev.excerpt }}"
        </div>
      </div>
    </VExpandTransition>
  </div>
</template>
