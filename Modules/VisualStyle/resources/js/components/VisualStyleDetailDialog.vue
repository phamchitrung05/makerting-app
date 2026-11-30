<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xem chi tiết hồ sơ Visual Style.
  =====================================================================

  Tuân thủ chuẩn kiến trúc Dialog 3 vùng bắt buộc `AppDialogLayout`
  (`docs/architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` §2, §3.5, §4):
  - Rộng `max-width="1440"`, Header cố định + nút đóng nổi `DialogCloseBtn`,
  Body cuộn duy nhất, Footer cố định.
  - Bố cục 2 cột tỷ lệ 3 / 9:
  + Cột trái (`lg="3"`): Ảnh tham chiếu + 5 phân vùng DNA thị giác xếp gọn.
  + Cột phải (`lg="9"`): Thông tin tổng quan, danh mục/thẻ, danh sách
  Định dạng theo kênh (shots), Quy tắc chủ thể, Negative Prompt và
  Prompt tham chiếu (nếu có).

  CÁC HÀM/COMPUTED TRONG FILE:
  - requestClose(): Đóng dialog.
  - copyText(): Sao chép chuỗi prompt vào clipboard kèm snackbar phản hồi.
  - Computed: statusMeta, shotsList, sectionLabel.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), prop `styleItem` (Object card đã map), `dnaFields`.
  - OUTPUT: Emit `update:modelValue`, `edit(styleItem)`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { dnaSectionLabel } from '../utils/visualDna'

const props = defineProps({
  styleItem: {
    type: Object,
    default: null,
  },
  dnaFields: {
    type: Object,
    default: () => ({}),
  },
})

const emit = defineEmits(['edit'])

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()

const STATUS_META_MAP = {
  active: { label: 'Hoạt động', color: 'success' },
  analyzed: { label: 'Đã giải mã', color: 'info' },
  analyzing: { label: 'Đang giải mã', color: 'warning' },
  draft: { label: 'Nháp', color: 'secondary' },
  archived: { label: 'Lưu trữ', color: 'secondary' },
  failed: { label: 'Thất bại', color: 'error' },
}

const statusMeta = computed(() => {
  return STATUS_META_MAP[props.styleItem?.status] || { label: 'Nháp', color: 'secondary' }
})

const shotsList = computed(() => {
  return Array.isArray(props.styleItem?.shots) ? props.styleItem.shots : []
})

const sectionLabel = (section, fallback) => dnaSectionLabel(props.dnaFields, section, fallback)

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng dialog chi tiết
 * =====================================================================
 * INPUT: không.
 * OUTPUT: void.
 * =====================================================================
 */
function requestClose() {
  isOpen.value = false
}

/**
 * =====================================================================
 * CHỨC NĂNG: Sao chép văn bản vào clipboard và báo snackbar
 * =====================================================================
 * INPUT: text (string), label (string).
 * OUTPUT: Promise<void>.
 * =====================================================================
 */
async function copyText(text, label = 'Prompt') {
  const clean = String(text || '').trim()
  if (!clean)
    return

  try {
    await navigator.clipboard.writeText(clean)
    snackbar.success(`Đã sao chép ${label} vào bộ nhớ tạm.`)
  } catch {
    snackbar.warning('Trình duyệt không cho phép sao chép tự động.')
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="1440"
    width="95vw"
    scrollable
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
              <span class="text-subtitle-1 font-weight-medium">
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
            </div>
          </template>

          <template #subtitle>
            <div class="text-body-2 text-medium-emphasis">
              Độ tin cậy {{ styleItem.confidence }}% • {{ styleItem.shotsCount }} định dạng theo kênh
              <span v-if="styleItem.analysisModel"> • Model giải mã: {{ styleItem.analysisModel }}</span>
            </div>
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

              <!-- 5 Vùng DNA thị giác -->
              <div>
                <div class="d-flex align-center gap-2 mb-3">
                  <VIcon
                    icon="tabler-dna"
                    size="18"
                    color="primary"
                  />
                  <span class="text-subtitle-1 font-weight-medium">
                    5 Vùng DNA thị giác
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
                </div>
              </div>
            </div>
          </VCol>

          <!-- CỘT PHẢI (9/12): Thông tin hồ sơ -->
          <VCol
            cols="12"
            lg="9"
          >
            <VAlert
              v-if="styleItem.status === 'failed' && styleItem.lastError"
              type="error"
              variant="tonal"
              class="mb-5"
            >
              <div class="text-body-2 font-weight-medium mb-1">
                Lần giải mã gần nhất thất bại
              </div>
              <div class="text-body-2">
                {{ styleItem.lastError }}
              </div>
            </VAlert>

            <!-- 1. Mô tả & Phân loại -->
            <div class="border rounded pa-4 mb-5">
              <div class="text-subtitle-1 font-weight-medium mb-2">
                Tổng quan phong cách
              </div>
              <div class="text-body-1 mb-3">
                {{ styleItem.description }}
              </div>
              <div class="text-caption text-medium-emphasis mb-3">
                <span v-if="styleItem.slug">Slug: {{ styleItem.slug }} • </span>
                Cập nhật: {{ styleItem.updatedAt }}
              </div>
              <div class="d-flex flex-wrap gap-2">
                <VChip
                  v-for="ratio in styleItem.aspectRatios"
                  :key="ratio"
                  size="small"
                  variant="tonal"
                  color="primary"
                >
                  {{ ratio }}
                </VChip>
                <VChip
                  v-for="tag in styleItem.taxonomyTags"
                  :key="tag"
                  size="small"
                  variant="tonal"
                  color="secondary"
                >
                  #{{ tag }}
                </VChip>
              </div>
            </div>

            <!-- 2. Định dạng theo kênh (Shots) -->
            <div class="mb-5">
              <div class="d-flex align-center gap-2 mb-3">
                <VIcon
                  icon="tabler-frame"
                  size="18"
                  color="primary"
                />
                <span class="text-subtitle-1 font-weight-medium">
                  Định dạng theo kênh ({{ shotsList.length }})
                </span>
              </div>

              <VRow v-if="shotsList.length">
                <VCol
                  v-for="shot in shotsList"
                  :key="shot.id || shot.code"
                  cols="12"
                  md="6"
                >
                  <div class="border rounded pa-3 h-100">
                    <div class="d-flex align-center flex-wrap gap-2">
                      <span class="text-body-2 font-weight-medium">
                        {{ shot.name }}
                      </span>
                      <VChip
                        size="x-small"
                        variant="tonal"
                        color="primary"
                      >
                        {{ shot.suggested_aspect_ratio || '16:9' }}
                      </VChip>
                      <VChip
                        size="x-small"
                        variant="tonal"
                        color="secondary"
                      >
                        {{ shot.code }}
                      </VChip>
                    </div>
                    <div
                      v-if="shot.prompt_suffix || shot.description"
                      class="text-caption text-medium-emphasis mt-1"
                    >
                      {{ shot.prompt_suffix || shot.description }}
                    </div>
                  </div>
                </VCol>
              </VRow>

              <div
                v-else
                class="border rounded pa-3 text-body-2 text-medium-emphasis"
              >
                Chưa cấu hình định dạng kênh riêng — Agent sẽ áp dụng trực tiếp DNA gốc.
              </div>
            </div>

            <!-- 3. Quy tắc chủ thể & Loại trừ -->
            <div class="border rounded pa-4 mb-5">
              <div class="text-subtitle-1 font-weight-medium mb-3">
                Quy tắc chủ thể &amp; Loại trừ
              </div>

              <VRow>
                <VCol
                  cols="12"
                  md="6"
                >
                  <div class="text-caption text-success font-weight-medium mb-2">
                    Yếu tố cần bảo toàn
                  </div>
                  <div
                    v-if="styleItem.dna.subjectRules.preserve.length"
                    class="d-flex flex-wrap gap-2 mb-3"
                  >
                    <VChip
                      v-for="rule in styleItem.dna.subjectRules.preserve"
                      :key="`p-${rule}`"
                      size="small"
                      color="success"
                      variant="tonal"
                    >
                      {{ rule }}
                    </VChip>
                  </div>
                  <div
                    v-else
                    class="text-body-2 text-medium-emphasis mb-3"
                  >
                    Chưa thiết lập quy tắc bảo toàn.
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <div class="text-caption text-error font-weight-medium mb-2">
                    Yếu tố cấm xuất hiện
                  </div>
                  <div
                    v-if="styleItem.dna.subjectRules.forbidden.length"
                    class="d-flex flex-wrap gap-2 mb-3"
                  >
                    <VChip
                      v-for="rule in styleItem.dna.subjectRules.forbidden"
                      :key="`f-${rule}`"
                      size="small"
                      color="error"
                      variant="tonal"
                    >
                      {{ rule }}
                    </VChip>
                  </div>
                  <div
                    v-else
                    class="text-body-2 text-medium-emphasis mb-3"
                  >
                    Chưa thiết lập quy tắc cấm xuất hiện.
                  </div>
                </VCol>
              </VRow>

              <VDivider class="my-3" />

              <VRow>
                <VCol
                  cols="12"
                  md="6"
                >
                  <div class="text-caption text-medium-emphasis mb-1">
                    Ràng buộc chất ảnh tổng thể
                  </div>
                  <div class="text-body-2">
                    {{ styleItem.dna.styleConstraints || 'Chưa thiết lập ràng buộc bổ sung.' }}
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <div class="text-caption text-medium-emphasis mb-1">
                    Negative Prompt mặc định
                  </div>
                  <div class="text-body-2 text-medium-emphasis">
                    {{ styleItem.negativePrompt || 'Chưa thiết lập Negative Prompt riêng.' }}
                  </div>
                </VCol>
              </VRow>
            </div>

            <!-- 4. Prompt tham chiếu (nếu hồ sơ đã có) -->
            <div
              v-if="styleItem.compiledPromptPreview"
              class="border rounded pa-4"
            >
              <div class="d-flex align-center justify-space-between gap-2 mb-2">
                <span class="text-subtitle-1 font-weight-medium">
                  Prompt tham chiếu
                </span>
                <VBtn
                  size="small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-copy"
                  @click="copyText(styleItem.compiledPromptPreview, 'Prompt tham chiếu')"
                >
                  Sao chép
                </VBtn>
              </div>
              <div class="text-body-2 prompt-block">
                {{ styleItem.compiledPromptPreview }}
              </div>
            </div>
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

.prompt-block {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
