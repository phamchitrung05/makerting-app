<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab hiển thị và chỉnh sửa động 1 trục DNA trong
  `WritingProfileResultCard.vue` theo cấu hình `blueprint.sections`.
  =====================================================================

  Render các trường của 1 trục DNA qua `DnaFieldRenderer`, đọc giá trị
  đã trộn `overrides` + metadata kiểm chứng, và phát sự kiện cập nhật/reset.

  CÁC HÀM/COMPUTED TRONG FILE:
  - sectionValue(), sectionMeta(): Đọc giá trị & metadata field từ `writingDna`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `sectionKey`, `section`, `dna`, `overrides`, `evidenceMap`, `readonly`.
  - OUTPUT: Emit `changeField(sectionKey, fieldKey, value)` và `resetField(sectionKey, fieldKey)`.
  =====================================================================
-->
<script setup>
import { readFieldMeta, readSectionFieldValue } from '../../utils/writingDna'
import DnaFieldRenderer from '../DnaFieldRenderer.vue'

const props = defineProps({
  sectionKey: {
    type: String,
    required: true,
  },
  section: {
    type: Object,
    required: true,
  },
  dna: {
    type: Object,
    required: true,
  },
  overrides: {
    type: Object,
    default: () => ({}),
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

const emit = defineEmits(['changeField', 'resetField'])

function sectionValue(fieldKey, spec) {
  return readSectionFieldValue(props.dna, props.sectionKey, fieldKey, spec, props.overrides)
}

function sectionMeta(fieldKey, spec) {
  return readFieldMeta(props.dna, props.sectionKey, fieldKey, spec, props.overrides)
}
</script>

<template>
  <div>
    <div class="text-subtitle-1 font-weight-medium mb-1">
      {{ section.label }}
    </div>
    <div
      v-if="section.description"
      class="text-body-2 text-medium-emphasis mb-4"
    >
      {{ section.description }}
    </div>

    <VRow>
      <VCol
        v-for="(spec, fieldKey) in (section.fields || {})"
        :key="fieldKey"
        cols="12"
        :md="Number(spec?.ui?.cols || 12)"
      >
        <DnaFieldRenderer
          :field-key="fieldKey"
          :spec="spec"
          :model-value="sectionValue(fieldKey, spec)"
          :meta="sectionMeta(fieldKey, spec)"
          :evidence-map="evidenceMap"
          :readonly="readonly"
          @update:model-value="val => emit('changeField', sectionKey, fieldKey, val)"
          @reset="emit('resetField', sectionKey, fieldKey)"
        />
      </VCol>
    </VRow>
  </div>
</template>
