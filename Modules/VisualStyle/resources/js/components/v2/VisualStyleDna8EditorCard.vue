<!--
  =====================================================================
  CHỨC NĂNG FILE: Bộ chỉnh sửa **8 DNA V2 + Preset Loại thiết kế + Khóa
  trường (`Lock`) + Quy tắc chủ thể độc lập** (`VisualStyleDna8EditorCard.vue`).
  =====================================================================
  - Đổi Preset chỉ sắp xếp lại thứ tự nhóm mở & ẩn trường ống kính thừa
  cho thiết kế 2D — TUYỆT ĐỐI không xóa dữ liệu đã nhập.
  - Có nút "Hiện tất cả 8 DNA" để xem/chỉnh toàn bộ.
  - Có nút Khóa (`Lock`) trên từng nhóm DNA để bảo vệ khi tổng hợp lại.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase -- tên trường theo API backend */
import { computed, ref, shallowRef } from 'vue'

const props = defineProps({
  dna: {
    type: Object,
    default: () => ({}),
  },
  dnaFieldsV2: {
    type: Object,
    default: () => ({}),
  },
  designType: {
    type: String,
    default: 'product_photo',
  },
  designTypePresets: {
    type: Object,
    default: () => ({}),
  },
  fieldLocks: {
    type: Object,
    default: () => ({}),
  },
  preserveSuggestions: {
    type: Array,
    default: () => [],
  },
  forbiddenSuggestions: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:dna', 'update:designType', 'toggleLock'])

const showAllSections = shallowRef(true)
const activeTab = ref('composition')

const presetOptions = computed(() =>
  Object.entries(props.designTypePresets || {}).map(([value, meta]) => ({
    title: meta?.label || value,
    value,
    is_flat_2d: Boolean(meta?.is_flat_2d),
  })),
)

const activePreset = computed(() => props.designTypePresets?.[props.designType] || {
  label: props.designType,
  open_sections: ['composition', 'camera', 'lighting', 'environment', 'color_mood'],
  optional_sections: ['typography', 'illustration', 'decoration'],
  hidden_fields: [],
  is_flat_2d: false,
})

const visibleSections = computed(() => {
  const all = Object.keys(props.dnaFieldsV2 || {})
  if (showAllSections.value) {
    const ordered = [
      ...(activePreset.value.open_sections || []),
      ...(activePreset.value.optional_sections || []),
      ...all,
    ]

    return Array.from(new Set(ordered)).filter(k => Boolean(props.dnaFieldsV2?.[k]))
  }

  return (activePreset.value.open_sections || all).filter(k => Boolean(props.dnaFieldsV2?.[k]))
})

const hiddenFieldSet = computed(() => new Set(showAllSections.value ? [] : (activePreset.value.hidden_fields || [])))

const decorationConflicts = computed(() => {
  const req = (props.dna?.decoration?.required_motifs || []).map(s => String(s).trim().toLowerCase()).filter(Boolean)
  const exc = (props.dna?.decoration?.excluded_motifs || []).map(s => String(s).trim().toLowerCase()).filter(Boolean)

  return req.filter(item => exc.includes(item))
})

function sectionMeta(key) {
  return props.dnaFieldsV2?.[key] || { label: key, fields: {} }
}

function visibleFieldsOf(sectionKey) {
  const fields = sectionMeta(sectionKey).fields || {}

  return Object.entries(fields).filter(([fieldKey, meta]) => {
    if (hiddenFieldSet.value.has(`${sectionKey}.${fieldKey}`))
      return false

    return !['object', 'color_roles', 'typography_roles'].includes(meta?.type)
  })
}

function selectItemsOf(meta) {
  const values = Array.isArray(meta?.values) ? meta.values : []
  const labels = meta?.value_labels || {}

  return values.map(v => ({
    title: labels[v] || v,
    value: v,
  }))
}

function fieldValue(sectionKey, fieldKey) {
  return props.dna?.[sectionKey]?.[fieldKey] ?? null
}

function updateField(sectionKey, fieldKey, val) {
  const nextDna = {
    ...(props.dna || {}),
    [sectionKey]: {
      ...(props.dna?.[sectionKey] || {}),
      [fieldKey]: val,
    },
  }

  emit('update:dna', nextDna)
}

function updateRootField(fieldKey, val) {
  emit('update:dna', {
    ...(props.dna || {}),
    [fieldKey]: val,
  })
}

function toggleSubjectRuleSuggestion(bucket, item) {
  if (isSectionLocked('subject_rules'))
    return

  const current = Array.isArray(props.dna?.subject_rules?.[bucket]) ? props.dna.subject_rules[bucket] : []

  const next = current.includes(item)
    ? current.filter(v => v !== item)
    : [...current, item]

  updateField('subject_rules', bucket, next)
}

const paletteHexPreview = computed(() => (
  Array.isArray(props.dna?.color_mood?.palette_hex)
    ? props.dna.color_mood.palette_hex.filter(h => /^#[0-9a-f]{6}$/i.test(String(h || '').trim()))
    : []
))

function parseListInput(raw) {
  if (Array.isArray(raw))
    return raw.map(s => String(s).trim()).filter(Boolean)

  return String(raw || '').split(/[\r\n,]+/).map(s => s.trim()).filter(Boolean)
}

function isSectionLocked(sectionKey) {
  return Boolean(props.fieldLocks?.[sectionKey])
}

function handlePresetChange(nextType) {
  emit('update:designType', nextType)

  const preset = props.designTypePresets?.[nextType]
  if (preset?.open_sections?.length && !preset.open_sections.includes(activeTab.value) && !showAllSections.value)
    activeTab.value = preset.open_sections[0]
}
</script>

<template>
  <VCard>
    <VCardItem>
      <VCardTitle>Cấu hình 8 nhóm DNA &amp; Preset Loại thiết kế</VCardTitle>
      <VCardSubtitle>
        Đổi loại thiết kế tự sắp xếp ưu tiên nhóm &amp; ẩn thông số ống kính thừa cho 2D — KHÔNG xóa dữ liệu đã nhập.
      </VCardSubtitle>
      <template #append>
        <div class="d-flex align-center gap-3 flex-wrap">
          <VSwitch
            v-model="showAllSections"
            density="compact"
            color="primary"
            inset
            hide-details
            label="Hiện tất cả 8 DNA"
          />
        </div>
      </template>
    </VCardItem>

    <VCardText>
      <VRow
        align="center"
        class="mb-4"
      >
        <VCol
          cols="12"
          md="6"
        >
          <AppSelect
            :model-value="designType"
            :items="presetOptions"
            item-title="title"
            item-value="value"
            label="Loại thiết kế (Preset)"
            @update:model-value="handlePresetChange"
          />
        </VCol>
        <VCol
          cols="12"
          md="6"
        >
          <div class="d-flex flex-wrap gap-2">
            <VChip
              size="small"
              :color="activePreset.is_flat_2d ? 'info' : 'secondary'"
              variant="tonal"
            >
              {{ activePreset.is_flat_2d ? 'Đồ họa phẳng 2D (tự ẩn ống kính khi xuất prompt)' : 'Ảnh chụp / Mockup' }}
            </VChip>
            <VChip
              v-for="sec in (activePreset.optional_sections || [])"
              v-show="!showAllSections"
              :key="`opt-${sec}`"
              size="small"
              variant="outlined"
              color="secondary"
            >
              Ẩn: {{ sectionMeta(sec).label }}
            </VChip>
          </div>
        </VCol>
      </VRow>

      <VAlert
        v-if="decorationConflicts.length"
        type="error"
        variant="tonal"
        density="compact"
        class="mb-4"
      >
        Xung đột họa tiết: <strong>{{ decorationConflicts.join(', ') }}</strong> đang nằm ở cả danh sách bắt buộc và loại trừ!
      </VAlert>

      <VTabs
        v-model="activeTab"
        show-arrows
        class="mb-4"
      >
        <VTab
          v-for="sec in visibleSections"
          :key="sec"
          :value="sec"
        >
          <VIcon
            v-if="isSectionLocked(sec)"
            icon="tabler-lock"
            color="warning"
            size="15"
            class="me-1"
          />
          <span>{{ sectionMeta(sec).label }}</span>
        </VTab>
        <VTab value="subject_rules">
          <VIcon
            v-if="isSectionLocked('subject_rules')"
            icon="tabler-lock"
            color="warning"
            size="15"
            class="me-1"
          />
          Quy tắc chủ thể
        </VTab>
      </VTabs>

      <VWindow v-model="activeTab">
        <VWindowItem
          v-for="sec in visibleSections"
          :key="`pane-${sec}`"
          :value="sec"
        >
          <div class="d-flex justify-space-between align-center flex-wrap gap-2 mb-3">
            <div class="text-subtitle-2 font-weight-medium">
              {{ sectionMeta(sec).label }}
            </div>
            <VBtn
              size="small"
              :variant="isSectionLocked(sec) ? 'flat' : 'tonal'"
              :color="isSectionLocked(sec) ? 'warning' : 'secondary'"
              :prepend-icon="isSectionLocked(sec) ? 'tabler-lock' : 'tabler-lock-open'"
              @click="emit('toggleLock', sec)"
            >
              {{ isSectionLocked(sec) ? 'Đã khóa nhóm này' : 'Khóa nhóm (chống ghi đè)' }}
            </VBtn>
          </div>

          <!-- Xem trước bảng màu hex trực tiếp -->
          <div
            v-if="sec === 'color_mood' && paletteHexPreview.length"
            class="d-flex flex-wrap gap-2 mb-3"
          >
            <VChip
              v-for="hex in paletteHexPreview"
              :key="`hex-${hex}`"
              size="small"
              variant="outlined"
            >
              <span
                class="swatch-dot me-2"
                :style="{ backgroundColor: hex }"
              />
              {{ hex }}
            </VChip>
          </div>

          <!-- Bảng màu có tỷ lệ từ Python nếu có -->
          <div
            v-if="sec === 'color_mood' && Array.isArray(dna?.color_mood?.color_roles) && dna.color_mood.color_roles.length"
            class="d-flex flex-wrap gap-2 mb-4"
          >
            <VChip
              v-for="(sw, idx) in dna.color_mood.color_roles"
              :key="`role-${idx}`"
              size="small"
              variant="outlined"
            >
              <span
                class="swatch-dot me-2"
                :style="{ backgroundColor: sw.hex }"
              />
              {{ sw.role }} · {{ sw.hex }}
              <template v-if="sw.ratio">
                ({{ Math.round(sw.ratio * 100) }}%)
              </template>
            </VChip>
          </div>

          <VRow>
            <VCol
              v-for="[fieldKey, meta] in visibleFieldsOf(sec)"
              :key="`${sec}.${fieldKey}`"
              cols="12"
              md="6"
            >
              <VSwitch
                v-if="meta?.type === 'boolean'"
                :model-value="Boolean(fieldValue(sec, fieldKey))"
                :label="meta?.label || fieldKey"
                color="primary"
                inset
                :disabled="isSectionLocked(sec)"
                @update:model-value="v => updateField(sec, fieldKey, Boolean(v))"
              />

              <AppTextarea
                v-else-if="meta?.type === 'string_list' || fieldKey === 'palette_hex'"
                :model-value="Array.isArray(fieldValue(sec, fieldKey)) ? fieldValue(sec, fieldKey).join(', ') : ''"
                :label="meta?.label || fieldKey"
                :hint="meta?.hint || 'Phân cách bằng dấu phẩy'"
                persistent-hint
                rows="2"
                auto-grow
                :disabled="isSectionLocked(sec)"
                @update:model-value="v => updateField(sec, fieldKey, parseListInput(v))"
              />

              <AppSelect
                v-else-if="Array.isArray(meta?.values) && meta.values.length"
                :model-value="fieldValue(sec, fieldKey)"
                :items="selectItemsOf(meta)"
                item-title="title"
                item-value="value"
                :label="meta?.label || fieldKey"
                :hint="meta?.hint || ''"
                persistent-hint
                clearable
                :disabled="isSectionLocked(sec)"
                @update:model-value="v => updateField(sec, fieldKey, v)"
              />

              <AppTextField
                v-else
                :model-value="fieldValue(sec, fieldKey) ?? ''"
                :label="meta?.label || fieldKey"
                :hint="meta?.hint || ''"
                persistent-hint
                :disabled="isSectionLocked(sec)"
                @update:model-value="v => updateField(sec, fieldKey, v || null)"
              />
            </VCol>
          </VRow>
        </VWindowItem>

        <!-- Quy tắc chủ thể độc lập (Tab 6 cũ — KHÔNG phải DNA thứ 9) -->
        <VWindowItem value="subject_rules">
          <div class="d-flex justify-space-between align-center flex-wrap gap-2 mb-3">
            <div class="text-subtitle-2 font-weight-medium">
              Quy tắc chủ thể (độc lập — không tính là DNA thứ 9)
            </div>
            <VBtn
              size="small"
              :variant="isSectionLocked('subject_rules') ? 'flat' : 'tonal'"
              :color="isSectionLocked('subject_rules') ? 'warning' : 'secondary'"
              :prepend-icon="isSectionLocked('subject_rules') ? 'tabler-lock' : 'tabler-lock-open'"
              @click="emit('toggleLock', 'subject_rules')"
            >
              {{ isSectionLocked('subject_rules') ? 'Đã khóa' : 'Khóa quy tắc chủ thể' }}
            </VBtn>
          </div>
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextarea
                :model-value="(dna?.subject_rules?.preserve || []).join('\n')"
                label="Cần bảo toàn (mỗi dòng 1 ý)"
                rows="4"
                auto-grow
                :disabled="isSectionLocked('subject_rules')"
                @update:model-value="v => updateField('subject_rules', 'preserve', String(v || '').split(/[\r\n]+/).map(s => s.trim()).filter(Boolean))"
              />
              <div
                v-if="preserveSuggestions.length"
                class="d-flex flex-wrap gap-1 mt-2"
              >
                <VChip
                  v-for="item in preserveSuggestions"
                  :key="`ps-${item}`"
                  size="x-small"
                  :color="(dna?.subject_rules?.preserve || []).includes(item) ? 'info' : 'secondary'"
                  :variant="(dna?.subject_rules?.preserve || []).includes(item) ? 'flat' : 'tonal'"
                  class="cursor-pointer"
                  @click="toggleSubjectRuleSuggestion('preserve', item)"
                >
                  {{ item }}
                </VChip>
              </div>
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextarea
                :model-value="(dna?.subject_rules?.forbidden || []).join('\n')"
                label="Cấm xuất hiện (mỗi dòng 1 ý)"
                rows="4"
                auto-grow
                :disabled="isSectionLocked('subject_rules')"
                @update:model-value="v => updateField('subject_rules', 'forbidden', String(v || '').split(/[\r\n]+/).map(s => s.trim()).filter(Boolean))"
              />
              <div
                v-if="forbiddenSuggestions.length"
                class="d-flex flex-wrap gap-1 mt-2"
              >
                <VChip
                  v-for="item in forbiddenSuggestions"
                  :key="`fs-${item}`"
                  size="x-small"
                  :color="(dna?.subject_rules?.forbidden || []).includes(item) ? 'error' : 'secondary'"
                  :variant="(dna?.subject_rules?.forbidden || []).includes(item) ? 'flat' : 'tonal'"
                  class="cursor-pointer"
                  @click="toggleSubjectRuleSuggestion('forbidden', item)"
                >
                  {{ item }}
                </VChip>
              </div>
            </VCol>
            <VCol cols="12">
              <AppTextarea
                :model-value="dna?.style_constraints || ''"
                label="Ràng buộc chất ảnh & bề mặt (style_constraints)"
                placeholder="VD: Bề mặt giấy mỹ thuật mịn, đường nét sạch, sắc độ ấm dịu, không lẫn chữ mẫu cũ..."
                rows="2"
                auto-grow
                :disabled="isSectionLocked('subject_rules')"
                @update:model-value="v => updateRootField('style_constraints', String(v || ''))"
              />
            </VCol>
          </VRow>
        </VWindowItem>
      </VWindow>
    </VCardText>
  </VCard>
</template>

<style scoped>
.swatch-dot {
  display: inline-block;
  border-radius: 50%;
  block-size: 12px;
  inline-size: 12px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
