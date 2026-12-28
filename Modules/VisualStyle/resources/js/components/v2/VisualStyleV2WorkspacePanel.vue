<!--
  =====================================================================
  CHỨC NĂNG FILE: Khung điều phối Visual Style V2 Studio nhúng trong
  `VisualStyleEdit.vue` — gom 4 khối:
  1. 8 DNA & Preset + Khóa trường (`VisualStyleDna8EditorCard`)
  2. Đa ảnh tham chiếu & Crop (`VisualStyleReferencesPanel`)
  3. Tổng hợp Diff & Phát hành (`VisualStyleDiffPublishPanel`)
  4. Lịch sử phiên bản & Rollback (`VisualStyleVersionsPanel`)
  =====================================================================
-->
<script setup>
import { ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { visualStyleV2Api } from '../../services/visualStyleV2Api'
import VisualStyleDiffPublishPanel from './VisualStyleDiffPublishPanel.vue'
import VisualStyleDna8EditorCard from './VisualStyleDna8EditorCard.vue'
import VisualStyleReferencesPanel from './VisualStyleReferencesPanel.vue'
import VisualStyleVersionsPanel from './VisualStyleVersionsPanel.vue'

const props = defineProps({
  styleId: {
    type: Number,
    required: true,
  },
  initialDna: {
    type: Object,
    default: () => ({}),
  },
  initialDesignType: {
    type: String,
    default: 'product_photo',
  },
  initialFieldLocks: {
    type: Object,
    default: () => ({}),
  },
  hasDraft: {
    type: Boolean,
    default: false,
  },
  dnaFieldsV2: {
    type: Object,
    default: () => ({}),
  },
  designTypePresets: {
    type: Object,
    default: () => ({}),
  },
})

const emit = defineEmits(['styleReloaded'])

const snackbar = useSnackbar()
const subTab = shallowRef('dna8')
const versionsRef = ref(null)
const savingDna = shallowRef(false)

const dna = ref(structuredClone(props.initialDna || {}))
const designType = ref(props.initialDesignType || 'product_photo')
const fieldLocks = ref({ ...(props.initialFieldLocks || {}) })
const localHasDraft = shallowRef(Boolean(props.hasDraft))

async function persistLocksAndPreset(patch) {
  try {
    await visualStyleV2Api.updateLocksAndPreset(props.styleId, patch)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleDesignTypeChange(nextType) {
  designType.value = nextType
  await persistLocksAndPreset({ design_type: nextType })
  snackbar.success('Đã đổi preset hiển thị (dữ liệu DNA gốc vẫn được giữ nguyên).')
}

async function handleToggleLock(sectionKey) {
  const next = {
    ...fieldLocks.value,
    [sectionKey]: !fieldLocks.value?.[sectionKey],
  }
  fieldLocks.value = next
  await persistLocksAndPreset({ field_locks_json: next })
  snackbar.info(next[sectionKey]
    ? `Đã khóa nhóm "${sectionKey}" (chống ghi đè khi tổng hợp lại).`
    : `Đã mở khóa nhóm "${sectionKey}".`)
}

async function handleSaveDna8AsPublished() {
  savingDna.value = true
  try {
    const res = await visualStyleV2Api.publish(props.styleId, {
      dna_json: dna.value,
      change_note: 'Cập nhật thủ công từ trình biên tập 8 DNA V2',
    })
    snackbar.success(`Đã lưu & phát hành phiên bản v${res?.version?.version_number}.`)
    localHasDraft.value = false
    versionsRef.value?.loadVersions?.()
    emit('styleReloaded')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    savingDna.value = false
  }
}

function onAggregated(res) {
  if (res?.draft_dna)
    dna.value = res.draft_dna
  localHasDraft.value = true
}

function onPublishedOrRolledBack() {
  localHasDraft.value = false
  versionsRef.value?.loadVersions?.()
  emit('styleReloaded')
}
</script>

<template>
  <div>
    <div class="d-flex justify-space-between align-center flex-wrap gap-3 mb-4">
      <VTabs v-model="subTab">
        <VTab
          value="dna8"
          prepend-icon="tabler-dna-2"
        >
          8 DNA &amp; Preset
        </VTab>
        <VTab
          value="references"
          prepend-icon="tabler-photos"
        >
          Ảnh tham chiếu &amp; Crop
        </VTab>
        <VTab
          value="diff"
          prepend-icon="tabler-git-compare"
        >
          Tổng hợp Diff &amp; Duyệt
        </VTab>
        <VTab
          value="versions"
          prepend-icon="tabler-history"
        >
          Lịch sử &amp; Rollback
        </VTab>
      </VTabs>

      <VBtn
        v-if="subTab === 'dna8'"
        color="success"
        prepend-icon="tabler-device-floppy"
        :loading="savingDna"
        @click="handleSaveDna8AsPublished"
      >
        Lưu &amp; Phát hành 8 DNA
      </VBtn>
    </div>

    <VisualStyleDna8EditorCard
      v-if="subTab === 'dna8'"
      :dna="dna"
      :design-type="designType"
      :field-locks="fieldLocks"
      :dna-fields-v2="dnaFieldsV2"
      :design-type-presets="designTypePresets"
      @update:dna="v => { dna = v }"
      @update:design-type="handleDesignTypeChange"
      @toggle-lock="handleToggleLock"
    />

    <VisualStyleReferencesPanel
      v-else-if="subTab === 'references'"
      :style-id="styleId"
      :design-type="designType"
    />

    <VisualStyleDiffPublishPanel
      v-else-if="subTab === 'diff'"
      :style-id="styleId"
      :has-draft="localHasDraft"
      @aggregated="onAggregated"
      @published="onPublishedOrRolledBack"
    />

    <VisualStyleVersionsPanel
      v-else-if="subTab === 'versions'"
      ref="versionsRef"
      :style-id="styleId"
      @rolled-back="onPublishedOrRolledBack"
    />
  </div>
</template>
