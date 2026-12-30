<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel Quản lý Đa ảnh tham chiếu (`References`), chọn
  vùng **Crop** nhãn thiết kế, chọn vai trò học (`overall`,
  `typography_only`, `color_only`, `negative_example`...), kiểm tra ảnh
  trùng qua Python & chạy phân tích 8 DNA V2.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase -- tên trường theo API backend */
import { onMounted, ref, shallowRef } from 'vue'
import MediaPickerDialog from '@modules/Media/resources/js/components/dialogs/MediaPickerDialog.vue'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import VisualIngredientPickerDialog from '../dialogs/VisualIngredientPickerDialog.vue'
import VisualReferenceAttachDialog from '../dialogs/VisualReferenceAttachDialog.vue'
import VisualReferenceCropDialog from '../dialogs/VisualReferenceCropDialog.vue'
import { visualStyleV2Api } from '../../services/visualStyleV2Api'

const props = defineProps({
  styleId: {
    type: Number,
    required: true,
  },
  designType: {
    type: String,
    default: 'print_label',
  },
})

const emit = defineEmits(['updated'])

const snackbar = useSnackbar()
const taskCenterStore = useTaskCenterStore()
const mediaPickerRef = ref(null)

const loading = shallowRef(false)
const busyId = shallowRef(null)
const items = ref([])
const duplicateResult = ref({})

const attachDialogOpen = shallowRef(false)

const attachForm = ref({
  media_asset_id: null,
  media_preview: '',
  source_type: 'upload',
  role: 'overall',
  duplicate_family_key: '',
  run_analysis: true,
})

const cropDialogOpen = shallowRef(false)
const ingredientPickerOpen = shallowRef(false)
const croppingRef = ref(null)
const cropForm = ref({ x: 0, y: 0, width: 1, height: 1 })

const roleOptions = [
  { title: 'Học tổng thể', value: 'overall' },
  { title: 'Chỉ học kiểu chữ', value: 'typography_only' },
  { title: 'Chỉ học bố cục', value: 'layout_only' },
  { title: 'Chỉ học chất liệu nền & khung', value: 'background_only' },
  { title: 'Chỉ học họa tiết trang trí / hoa lá', value: 'decoration_only' },
  { title: 'Chỉ học bảng màu', value: 'color_only' },
  { title: 'Chỉ học minh họa / nét vẽ', value: 'illustration_only' },
  { title: 'Phản ví dụ (không học)', value: 'negative_example' },
]

const sourceOptions = [
  { title: 'Nhân viên tải lên', value: 'upload' },
  { title: 'Mẫu thiết kế khách đã chốt', value: 'approved_order' },
  { title: 'Ảnh khách gửi (mặc định case_only)', value: 'customer' },
  { title: 'Nguồn Pinterest', value: 'pinterest' },
  { title: 'Tìm kiếm Web thiết kế', value: 'web_search' },
]

function roleLabel(role) {
  return roleOptions.find(r => r.value === role)?.title || role
}

function roleColor(role) {
  if (role === 'negative_example')
    return 'error'
  if (role === 'typography_only')
    return 'info'
  if (role === 'color_only' || role === 'background_only')
    return 'warning'
  if (role === 'illustration_only' || role === 'decoration_only')
    return 'success'

  return 'primary'
}

async function loadRefs() {
  loading.value = true
  try {
    const res = await visualStyleV2Api.listStyleReferences(props.styleId)

    items.value = Array.isArray(res?.items) ? res.items : []
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    loading.value = false
  }
}

function openAddDialog() {
  mediaPickerRef.value?.open()
}

function onMediaPicked(selected) {
  const asset = Array.isArray(selected) ? selected[0] : selected
  if (!asset?.id)
    return

  attachForm.value = {
    media_asset_id: Number(asset.id),
    media_preview: asset.url || asset.thumb_url || '',
    source_type: 'upload',
    role: 'overall',
    duplicate_family_key: '',
    run_analysis: true,
  }
  attachDialogOpen.value = true
}

async function confirmAttach() {
  if (!attachForm.value.media_asset_id)
    return

  busyId.value = 'new'
  try {
    const created = await visualStyleV2Api.createReference({
      media_asset_id: attachForm.value.media_asset_id,
      source_type: attachForm.value.source_type,
      duplicate_family_key: attachForm.value.duplicate_family_key.trim() || null,
      run_analysis: attachForm.value.run_analysis,
      design_type: props.designType,
    })

    const refId = created?.reference?.id
    if (refId) {
      await visualStyleV2Api.attachReference(props.styleId, {
        visual_reference_id: refId,
        role: attachForm.value.role,
      })
    }

    attachDialogOpen.value = false
    if (attachForm.value.run_analysis)
      taskCenterStore.startPolling(4000, false)
    snackbar.success('Đã thêm ảnh tham chiếu vào Visual Style.')
    await loadRefs()
    emit('updated')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

function openCropDialog(refObj) {
  croppingRef.value = refObj

  const r = refObj?.crop_rect_json

  cropForm.value = r
    ? { x: Number(r.x ?? 0), y: Number(r.y ?? 0), width: Number(r.width ?? 1), height: Number(r.height ?? 1) }
    : { x: 0, y: 0, width: 1, height: 1 }
  cropDialogOpen.value = true
}

async function saveCrop(reanalyze = true) {
  if (!croppingRef.value?.id)
    return

  busyId.value = croppingRef.value.id
  try {
    await visualStyleV2Api.updateCrop(croppingRef.value.id, {
      crop_rect: {
        x: Number(cropForm.value.x),
        y: Number(cropForm.value.y),
        width: Number(cropForm.value.width),
        height: Number(cropForm.value.height),
      },
      reanalyze,
      design_type: props.designType,
    })
    cropDialogOpen.value = false
    if (reanalyze)
      taskCenterStore.startPolling(4000, false)
    snackbar.success(reanalyze
      ? 'Đã lưu vùng crop (tăng revision) & xếp hàng phân tích lại 8 DNA.'
      : 'Đã cập nhật vùng crop mới.')
    await loadRefs()
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function handleAnalyze(refObj) {
  busyId.value = refObj.id
  try {
    await visualStyleV2Api.analyzeReference(refObj.id, props.designType)
    taskCenterStore.startPolling(4000, false)
    snackbar.success(`Đã đưa ảnh #${refObj.id} vào hàng đợi phân tích 8 DNA V2.`)
    await loadRefs()
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function handleCheckDuplicates(refObj) {
  busyId.value = refObj.id
  try {
    const res = await visualStyleV2Api.checkDuplicates(refObj.id)

    duplicateResult.value = {
      ...duplicateResult.value,
      [refObj.id]: res,
    }

    const exactCount = res?.exact_duplicates?.length ?? 0
    const nearCount = res?.near_duplicates?.length ?? 0
    if (exactCount === 0 && nearCount === 0)
      snackbar.success('Không phát hiện ảnh trùng hoặc gần trùng trong kho.')
    else
      snackbar.warning(`Phát hiện ${exactCount} ảnh trùng chính xác và ${nearCount} ảnh gần trùng.`)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function handleDetach(link) {
  busyId.value = link.visual_reference_id
  try {
    await visualStyleV2Api.detachReference(props.styleId, link.visual_reference_id)
    snackbar.success('Đã gỡ ảnh khỏi Style (ảnh gốc vẫn được giữ nguyên trong kho).')
    await loadRefs()
    emit('updated')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function handleIngredientPicked({ reference, role }) {
  if (!reference?.id)
    return

  busyId.value = reference.id
  try {
    await visualStyleV2Api.attachReference(props.styleId, {
      visual_reference_id: Number(reference.id),
      role: role || reference.default_role || 'overall',
    })
    snackbar.success(`Đã gắn chất liệu #${reference.id} (${roleLabel(role)}) vào Visual Style.`)
    await loadRefs()
    emit('updated')
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
  finally {
    busyId.value = null
  }
}

onMounted(loadRefs)
</script>

<template>
  <div>
    <VCard>
      <VCardItem>
        <VCardTitle>Đa ảnh tham chiếu ({{ items.length }} ảnh)</VCardTitle>
        <VCardSubtitle>
          Mỗi ảnh có thể chỉ học kiểu chữ, bảng màu, bố cục hoặc đánh dấu phản ví dụ — không làm mất ảnh gốc khi gỡ.
        </VCardSubtitle>
        <template #append>
          <div class="d-flex gap-2">
            <VBtn
              size="small"
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-refresh"
              :loading="loading"
              @click="loadRefs"
            >
              Làm mới
            </VBtn>
            <VBtn
              size="small"
              variant="tonal"
              color="info"
              prepend-icon="tabler-box-multiple"
              @click="ingredientPickerOpen = true"
            >
              Chọn từ Kho Chất liệu
            </VBtn>
            <VBtn
              size="small"
              color="primary"
              prepend-icon="tabler-photo-plus"
              @click="openAddDialog"
            >
              Thêm ảnh tham chiếu
            </VBtn>
          </div>
        </template>
      </VCardItem>

      <VCardText>
        <div
          v-if="!loading && items.length === 0"
          class="text-center py-8 text-medium-emphasis"
        >
          Chưa gắn ảnh tham chiếu nào. Bấm <strong>Thêm ảnh tham chiếu</strong> để bắt đầu.
        </div>

        <VRow v-else>
          <VCol
            v-for="link in items"
            :key="link.id"
            cols="12"
            md="6"
          >
            <VCard
              variant="outlined"
              class="h-100"
            >
              <VCardText>
                <div class="d-flex gap-3">
                  <div class="ref-thumb rounded overflow-hidden flex-shrink-0">
                    <img
                      v-if="link.reference?.media?.thumb_url || link.reference?.media?.url"
                      :src="link.reference.media.thumb_url || link.reference.media.url"
                      alt="Reference"
                      class="w-100 h-100 object-cover"
                    >
                    <div
                      v-else
                      class="w-100 h-100 d-flex align-center justify-center bg-var-theme-background"
                    >
                      <VIcon icon="tabler-photo" />
                    </div>
                  </div>

                  <div class="flex-grow-1 min-width-0">
                    <div class="d-flex flex-wrap gap-1 mb-1">
                      <VChip
                        size="x-small"
                        :color="roleColor(link.role)"
                        variant="flat"
                      >
                        {{ roleLabel(link.role) }}
                      </VChip>
                      <VChip
                        size="x-small"
                        variant="tonal"
                        color="secondary"
                      >
                        #{{ link.visual_reference_id }} · r{{ link.reference?.revision ?? 1 }}
                      </VChip>
                      <VChip
                        v-if="link.reference?.usage_scope === 'case_only'"
                        size="x-small"
                        color="warning"
                        variant="tonal"
                      >
                        Chỉ dùng cho case
                      </VChip>
                    </div>

                    <div class="text-caption text-medium-emphasis mb-2">
                      Nguồn: {{ link.reference?.source_type }}
                      <template v-if="link.reference?.duplicate_family_key">
                        · Họ: <strong>{{ link.reference.duplicate_family_key }}</strong>
                      </template>
                    </div>

                    <!-- Bảng màu Python đo thật -->
                    <div
                      v-if="link.reference?.python_metrics_json?.palette?.length"
                      class="d-flex flex-wrap gap-1 mb-2"
                    >
                      <VChip
                        v-for="sw in link.reference.python_metrics_json.palette.slice(0, 5)"
                        :key="sw.hex"
                        size="x-small"
                        variant="outlined"
                      >
                        <span
                          class="swatch-mini me-1"
                          :style="{ backgroundColor: sw.hex }"
                        />
                        {{ sw.hex }} ({{ Math.round(sw.ratio * 100) }}%)
                      </VChip>
                    </div>

                    <div
                      v-if="duplicateResult[link.visual_reference_id]"
                      class="text-caption mb-2"
                    >
                      Trùng chính xác: {{ duplicateResult[link.visual_reference_id].exact_duplicates.length }}
                      · Gần trùng: {{ duplicateResult[link.visual_reference_id].near_duplicates.length }}
                    </div>

                    <div class="d-flex flex-wrap gap-1 mt-2">
                      <VBtn
                        size="x-small"
                        variant="tonal"
                        color="info"
                        prepend-icon="tabler-crop"
                        @click="openCropDialog(link.reference)"
                      >
                        Crop
                      </VBtn>
                      <VBtn
                        size="x-small"
                        variant="tonal"
                        color="primary"
                        prepend-icon="tabler-sparkles"
                        :loading="busyId === link.visual_reference_id"
                        @click="handleAnalyze(link.reference)"
                      >
                        Phân tích 8 DNA
                      </VBtn>
                      <VBtn
                        size="x-small"
                        variant="tonal"
                        color="secondary"
                        prepend-icon="tabler-copy-check"
                        @click="handleCheckDuplicates(link.reference)"
                      >
                        Check trùng
                      </VBtn>
                      <VBtn
                        size="x-small"
                        variant="text"
                        color="error"
                        prepend-icon="tabler-unlink"
                        @click="handleDetach(link)"
                      >
                        Gỡ
                      </VBtn>
                    </div>
                  </div>
                </div>
              </VCardText>
            </VCard>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <MediaPickerDialog
      ref="mediaPickerRef"
      :allowed-kinds="['image']"
      title="Chọn ảnh tham chiếu cho Visual Style"
      @select="onMediaPicked"
    />

    <VisualReferenceAttachDialog
      v-model="attachDialogOpen"
      :form="attachForm"
      :role-options="roleOptions"
      :source-options="sourceOptions"
      :loading="busyId === 'new'"
      @confirm="confirmAttach"
    />

    <VisualReferenceCropDialog
      v-model="cropDialogOpen"
      :reference="croppingRef"
      :form="cropForm"
      :loading="Boolean(croppingRef?.id && busyId === croppingRef.id)"
      @save="saveCrop"
    />

    <VisualIngredientPickerDialog
      v-model="ingredientPickerOpen"
      title="Gắn chất liệu từ Kho Chất liệu & Pinterest vào Visual Style"
      @select="handleIngredientPicked"
    />
  </div>
</template>

<style scoped>
.ref-thumb {
  block-size: 92px;
  inline-size: 92px;
}

.object-cover {
  object-fit: cover;
}

.swatch-mini {
  display: inline-block;
  border-radius: 50%;
  block-size: 10px;
  inline-size: 10px;
}
</style>
