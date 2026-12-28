<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Playground Tìm Style & Phối DNA 3 lớp (0 tốn tiền
  tạo ảnh) — shell gọn điều phối `useVisualStylePlayground`,
  `VisualStylePlaygroundFormCard`, `VisualStylePlaygroundResultsPanel`
  và `MediaPickerDialog`.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import MediaPickerDialog from '@modules/Media/resources/js/components/dialogs/MediaPickerDialog.vue'
import { useVisualStylePlayground } from '../../composables/useVisualStylePlayground'
import VisualStylePlaygroundFormCard from './VisualStylePlaygroundFormCard.vue'
import VisualStylePlaygroundResultsPanel from './VisualStylePlaygroundResultsPanel.vue'

defineProps({
  designTypePresets: {
    type: Object,
    default: () => ({}),
  },
})

const mediaPickerRef = ref(null)

const {
  caseId,
  queryText,
  designType,
  widthMm,
  heightMm,
  bleedMm,
  maxColors,
  brandName,
  productName,
  phone,
  queryReferenceId,
  queryReferencePreview,
  referenceBusy,
  matching,
  resolvingMix,
  lockingMix,
  submittingFeedback,
  matchResult,
  mixResult,
  mixHistory,
  selectedStyleId,
  lastFeedback,
  hasQueryInput,
  openMediaPicker,
  handleMediaPicked,
  clearReference,
  runMatch,
  runResolveMix,
  lockCurrentMix,
  submitMatchFeedback,
  loadChutSample,
  resetPlayground,
} = useVisualStylePlayground({ mediaPickerRef })
</script>

<template>
  <div>
    <VRow>
      <VCol
        cols="12"
        lg="5"
      >
        <VisualStylePlaygroundFormCard
          v-model:case-id="caseId"
          v-model:query-text="queryText"
          v-model:design-type="designType"
          v-model:width-mm="widthMm"
          v-model:height-mm="heightMm"
          v-model:bleed-mm="bleedMm"
          v-model:max-colors="maxColors"
          v-model:brand-name="brandName"
          v-model:product-name="productName"
          v-model:phone="phone"
          :query-reference-id="queryReferenceId"
          :query-reference-preview="queryReferencePreview"
          :reference-busy="referenceBusy"
          :matching="matching"
          :resolving-mix="resolvingMix"
          :can-match="hasQueryInput"
          :design-type-presets="designTypePresets"
          @pick-reference="openMediaPicker"
          @clear-reference="clearReference"
          @run-match="runMatch"
          @run-resolve-mix="runResolveMix"
          @load-chut-sample="loadChutSample"
          @reset="resetPlayground"
        />
      </VCol>

      <VCol
        cols="12"
        lg="7"
      >
        <VisualStylePlaygroundResultsPanel
          :match-result="matchResult"
          :mix-result="mixResult"
          :mix-history="mixHistory"
          :selected-style-id="selectedStyleId"
          :resolving-mix="resolvingMix"
          :locking-mix="lockingMix"
          :submitting-feedback="submittingFeedback"
          :saved-feedback="lastFeedback"
          @select-and-mix="runResolveMix"
          @lock-mix="lockCurrentMix"
          @submit-feedback="submitMatchFeedback"
        />
      </VCol>
    </VRow>

    <MediaPickerDialog
      ref="mediaPickerRef"
      :allowed-kinds="['image']"
      title="Chọn ảnh tham khảo cho Playground (case_only)"
      @select="handleMediaPicked"
    />
  </div>
</template>
