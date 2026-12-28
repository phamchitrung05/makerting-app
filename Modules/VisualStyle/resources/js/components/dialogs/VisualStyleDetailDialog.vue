<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xem chi tiết hồ sơ Visual Style (Shell gọn).
  =====================================================================

  Tuân thủ chuẩn kiến trúc Dialog 3 vùng bắt buộc `AppDialogLayout`
  (`docs/architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` §2, §3.5, §4)
  và chuẩn thư mục `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
  - Rộng `max-width="1440"`, Header cố định + nút đóng nổi `DialogCloseBtn`,
  Body cuộn duy nhất, Footer cố định.
  - Bố cục 2 cột tỷ lệ 3 / 9:
  + Cột trái (`lg="3"`): Ảnh tham chiếu + 5 phân vùng DNA thị giác.
  + Cột phải (`lg="9"`): 2 tab `VisualStyleDetailInfoTab` & `VisualStyleDetailLabTab`,
  dùng composable `useVisualStyleLab` cho logic Phòng thử DNA.

  CÁC HÀM/COMPUTED TRONG FILE:
  - requestClose(): Đóng dialog.
  - resetAfterLeave(): Đặt lại tab & dừng polling tạm khi dialog đóng hẳn.
  - Computed: statusMeta, sectionLabel.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), prop `styleItem` (Object card đã map),
  `dnaFields`, `aspectRatios`.
  - OUTPUT: Emit `update:modelValue`, `edit(styleItem)`.
  =====================================================================
-->
<script setup>
import { computed, ref } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useVisualStyleLab } from '../../composables/useVisualStyleLab'
import { VISUAL_STYLE_STATUS_META_MAP } from '../../data/visualStyleStaticData'
import { dnaSectionLabel } from '../../utils/visualDna'
import VisualStyleDetailInfoTab from '../tabs/VisualStyleDetailInfoTab.vue'
import VisualStyleDetailLabTab from '../tabs/VisualStyleDetailLabTab.vue'

const props = defineProps({
  styleItem: {
    type: Object,
    default: null,
  },
  dnaFields: {
    type: Object,
    default: () => ({}),
  },
  aspectRatios: {
    type: Array,
    default: () => ['1:1', '4:3', '3:4', '16:9', '9:16'],
  },
})

const emit = defineEmits(['edit'])

const isOpen = defineModel({ type: Boolean, default: false })

const activeTab = ref('info') // 'info' | 'lab'

const {
  labForm,
  labSubmitting,
  pendingLabRuns,
  labError,
  labWarning,
  labResult,
  isUsable,
  hasReferenceImage,
  aspectRatioItems,
  imageModelItems,
  shotItems,
  currentStyleHistory,
  activeGenerated,
  hasPendingLabRuns,
  latestPendingStatus,
  canRunLab,
  labBriefPreview,
  updateLabField,
  resetLabStateOnLeave,
  handleTriggerLab,
  selectHistoryRun,
  copyText,
} = useVisualStyleLab({
  styleItem: () => props.styleItem,
  aspectRatios: () => props.aspectRatios,
  isOpen,
  onStyleSwitch: () => {
    activeTab.value = 'info'
  },
})

const statusMeta = computed(() => {
  return VISUAL_STYLE_STATUS_META_MAP[props.styleItem?.status] || { label: 'Nháp', color: 'secondary' }
})

const sectionLabel = (section, fallback) => dnaSectionLabel(props.dnaFields, section, fallback)

/**
 * CHỨC NĂNG: Đóng dialog chi tiết (cho phép đóng ngay cả khi đang có tác vụ chạy nền trong TaskCenter).
 */
function requestClose() {
  isOpen.value = false
}

/**
 * CHỨC NĂNG: Đặt lại trạng thái tạm sau khi dialog đóng hẳn (các tác vụ đã gửi vẫn chạy nền trong TaskCenter).
 */
function resetAfterLeave() {
  resetLabStateOnLeave()
  activeTab.value = 'info'
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="1440"
    width="95vw"
    scrollable
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      v-if="styleItem"
      close-label="Đóng chi tiết Visual Style"
      @close="requestClose"
    >
      <!-- Header cố định chuẩn AppDialogLayout -->
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              :color="styleItem.accentColor || 'primary'"
              variant="tonal"
              size="44"
              rounded
            >
              <VIcon
                :icon="styleItem.icon || 'tabler-photo-spark'"
                size="22"
              />
            </VAvatar>
          </template>

          <template #title>
            <div class="d-flex align-center flex-wrap gap-2">
              <span class="text-h5 font-weight-medium">
                {{ styleItem.name }}
              </span>
              <VChip
                size="x-small"
                variant="tonal"
                :color="statusMeta.color"
              >
                {{ statusMeta.label }}
              </VChip>
              <VChip
                size="x-small"
                variant="tonal"
                color="secondary"
              >
                v{{ styleItem.version }}
              </VChip>
              <VChip
                v-if="styleItem.designType"
                size="x-small"
                variant="tonal"
                color="info"
              >
                {{ styleItem.designType }}
              </VChip>
            </div>
          </template>

          <template #subtitle>
            <div class="mt-1">
              <div class="text-body-2 text-medium-emphasis">
                <span v-if="styleItem.slug">Slug: {{ styleItem.slug }}</span>
                <span v-else>Chưa có slug</span>
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                Cập nhật: {{ styleItem.updatedAt }}
              </div>
            </div>
          </template>

          <template
            v-if="styleItem.analysisModel"
            #append
          >
            <VChip
              size="small"
              variant="tonal"
              color="info"
              prepend-icon="tabler-cpu"
              class="me-4"
            >
              {{ styleItem.analysisModel }}
            </VChip>
          </template>
        </VCardItem>
      </template>

      <!-- Body cuộn duy nhất: chia 2 cột tỷ lệ 3 / 9 -->
      <VCardText class="pa-6">
        <VRow>
          <!-- CỘT TRÁI (3/12): Ảnh thumbnail + 5 vùng DNA thị giác -->
          <VCol
            cols="12"
            lg="3"
          >
            <div class="dna-sidebar d-flex flex-column gap-4">
              <!-- Ảnh thumbnail tham chiếu -->
              <div class="border rounded overflow-hidden">
                <VImg
                  v-if="styleItem.thumbnailUrl"
                  :src="styleItem.thumbnailUrl"
                  :alt="styleItem.name"
                  :aspect-ratio="1"
                  cover
                />
                <div
                  v-else
                  class="detail-thumb-placeholder d-flex flex-column align-center justify-center gap-2 text-medium-emphasis"
                >
                  <VIcon
                    icon="tabler-photo-off"
                    size="32"
                  />
                  <span class="text-caption">Chưa gắn ảnh tham chiếu</span>
                </div>
              </div>

              <!-- 8 Nhóm DNA thị giác -->
              <div>
                <div class="d-flex align-center gap-2 mb-3">
                  <VIcon
                    icon="tabler-dna-2"
                    size="18"
                    color="primary"
                  />
                  <span class="text-subtitle-1 font-weight-medium">
                    8 Nhóm DNA thị giác
                  </span>
                </div>

                <div class="d-flex flex-column gap-3">
                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      1. {{ sectionLabel('composition', 'Bố cục mặc định') }}
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.composition.label }}
                    </div>
                  </div>

                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      2. {{ sectionLabel('camera', 'Ống kính & Chất ảnh') }}
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.camera.summaryLabel }}
                    </div>
                  </div>

                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      3. {{ sectionLabel('lighting', 'Ánh sáng') }}
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.lighting.summaryLabel }}
                    </div>
                  </div>

                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      4. {{ sectionLabel('environment', 'Bối cảnh') }}
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.environment.settingLabel }}
                    </div>
                  </div>

                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      5. {{ sectionLabel('color_mood', 'Màu sắc & Hơi hướng ảnh') }}
                    </div>
                    <div
                      v-if="styleItem.dna.colorMood.paletteHex.length"
                      class="d-flex flex-wrap align-center gap-2 mb-2"
                    >
                      <span
                        v-for="hex in styleItem.dna.colorMood.paletteHex"
                        :key="hex"
                        class="d-inline-flex align-center gap-1 text-caption"
                      >
                        <span
                          class="detail-swatch"
                          :style="{ backgroundColor: hex }"
                        />
                        {{ hex }}
                      </span>
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.colorMood.moodLabel }}
                    </div>
                  </div>

                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      6. {{ sectionLabel('typography', 'Kiểu chữ (Typography)') }}
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.typography?.summaryLabel || 'Chưa thiết lập' }}
                    </div>
                  </div>

                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      7. {{ sectionLabel('illustration', 'Minh họa & Tạo hình') }}
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.illustration?.summaryLabel || 'Chưa thiết lập' }}
                    </div>
                  </div>

                  <div class="border rounded pa-3">
                    <div class="text-caption text-medium-emphasis mb-1">
                      8. {{ sectionLabel('decoration', 'Họa tiết & Trang trí') }}
                    </div>
                    <div class="text-body-2 font-weight-medium">
                      {{ styleItem.dna.decoration?.summaryLabel || 'Chưa thiết lập' }}
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </VCol>

          <!-- CỘT PHẢI (9/12): 2 tab Thông tin & Phòng thử DNA -->
          <VCol
            cols="12"
            lg="9"
          >
            <VTabs
              v-model="activeTab"
              class="mb-5"
            >
              <VTab
                value="info"
                prepend-icon="tabler-info-circle"
              >
                Thông tin
              </VTab>
              <VTab
                value="lab"
                prepend-icon="tabler-flask"
              >
                Phòng thử DNA
              </VTab>
            </VTabs>

            <VWindow v-model="activeTab">
              <VWindowItem value="info">
                <VisualStyleDetailInfoTab
                  :style-item="styleItem"
                  @copy="copyText"
                />
              </VWindowItem>

              <VWindowItem value="lab">
                <VisualStyleDetailLabTab
                  :style-item="styleItem"
                  :lab-form="labForm"
                  :lab-submitting="labSubmitting"
                  :pending-lab-runs="pendingLabRuns"
                  :lab-error="labError"
                  :lab-warning="labWarning"
                  :lab-result="labResult"
                  :is-usable="isUsable"
                  :has-reference-image="hasReferenceImage"
                  :aspect-ratio-items="aspectRatioItems"
                  :image-model-items="imageModelItems"
                  :shot-items="shotItems"
                  :current-style-history="currentStyleHistory"
                  :active-generated="activeGenerated"
                  :has-pending-lab-runs="hasPendingLabRuns"
                  :latest-pending-status="latestPendingStatus"
                  :can-run-lab="canRunLab"
                  :lab-brief-preview="labBriefPreview"
                  @update-form="updateLabField"
                  @run-lab="handleTriggerLab"
                  @select-history="selectHistoryRun"
                  @copy="copyText"
                />
              </VWindowItem>
            </VWindow>
          </VCol>
        </VRow>
      </VCardText>

      <!-- Footer cố định chuẩn AppDialogLayout -->
      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="requestClose"
          >
            Đóng
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-pencil"
            @click="emit('edit', styleItem)"
          >
            Chỉnh sửa hồ sơ
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.dna-sidebar {
  position: sticky;
  inset-block-start: 0;
}

.detail-thumb-placeholder {
  aspect-ratio: 1;
}

.detail-swatch {
  display: inline-block;
  inline-size: 14px;
  block-size: 14px;
  border-radius: 50%;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
