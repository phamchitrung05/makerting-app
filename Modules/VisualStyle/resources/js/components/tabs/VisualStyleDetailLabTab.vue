<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Phòng thử DNA" bên trong `VisualStyleDetailDialog.vue`.
  =====================================================================

  Hiển thị giao diện thử nghiệm sinh ảnh theo DNA của Visual Style:
  - Cột trái (`md="5"`): Chọn gợi ý chủ thể nhanh, cấu hình tỷ lệ khung
  hình, model sinh ảnh, góc chụp, cờ dùng ảnh tham chiếu và chỉ dẫn thêm.
  - Cột phải (`md="7"`): Hiển thị kết quả ảnh sinh từ `visual_style.art_director`,
  trạng thái hàng đợi TaskCenter, prompt đầy đủ, negative prompt và lịch sử
  đối chiếu trong phiên.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Component trình bày thuần theo props từ `useVisualStyleLab`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `styleItem`, `labForm`, `labSubmitting`, `pendingLabRuns`,
  `labError`, `labWarning`, `labResult`, `isUsable`, `hasReferenceImage`,
  `aspectRatioItems`, `imageModelItems`, `shotItems`, `currentStyleHistory`,
  `activeGenerated`, `hasPendingLabRuns`, `latestPendingStatus`,
  `canRunLab`, `labBriefPreview`.
  - OUTPUT: Emit `updateForm(field, value)`, `runLab()`,
  `selectHistory(item)`, `copy(text, label)`.
  =====================================================================
-->
<script setup>
import { VISUAL_STYLE_SUBJECT_PRESETS } from '../../data/visualStyleStaticData'

defineProps({
  styleItem: {
    type: Object,
    required: true,
  },
  labForm: {
    type: Object,
    required: true,
  },
  labSubmitting: {
    type: Boolean,
    default: false,
  },
  pendingLabRuns: {
    type: Array,
    default: () => [],
  },
  labError: {
    type: String,
    default: '',
  },
  labWarning: {
    type: String,
    default: '',
  },
  labResult: {
    type: Object,
    default: null,
  },
  isUsable: {
    type: Boolean,
    default: false,
  },
  hasReferenceImage: {
    type: Boolean,
    default: false,
  },
  aspectRatioItems: {
    type: Array,
    default: () => [],
  },
  imageModelItems: {
    type: Array,
    default: () => [],
  },
  shotItems: {
    type: Array,
    default: () => [],
  },
  currentStyleHistory: {
    type: Array,
    default: () => [],
  },
  activeGenerated: {
    type: Object,
    default: null,
  },
  hasPendingLabRuns: {
    type: Boolean,
    default: false,
  },
  latestPendingStatus: {
    type: String,
    default: 'queued',
  },
  canRunLab: {
    type: Boolean,
    default: false,
  },
  labBriefPreview: {
    type: String,
    default: '',
  },
})

const emit = defineEmits(['updateForm', 'runLab', 'selectHistory', 'copy'])
</script>

<template>
  <div>
    <VAlert
      v-if="!isUsable"
      type="warning"
      variant="tonal"
      class="mb-5"
    >
      Hồ sơ cần ở trạng thái <strong>Đã giải mã</strong> hoặc <strong>Hoạt động</strong> và đang bật để chạy Phòng thử DNA.
    </VAlert>

    <VRow>
      <VCol
        cols="12"
        md="5"
      >
        <div class="border rounded pa-5 h-100">
          <div class="text-subtitle-1 font-weight-medium mb-1">
            Thiết lập kịch bản thử nghiệm
          </div>
          <div class="text-body-2 text-medium-emphasis mb-4">
            Nhập chủ thể bất kỳ để kiểm chứng DNA 5 phân vùng ở cột trái
          </div>

          <div class="mb-3">
            <div class="text-caption text-medium-emphasis mb-2">
              Gợi ý chủ thể thử nhanh:
            </div>
            <div class="d-flex flex-wrap gap-2">
              <VChip
                v-for="preset in VISUAL_STYLE_SUBJECT_PRESETS"
                :key="preset"
                size="small"
                variant="tonal"
                color="primary"
                class="cursor-pointer"
                :disabled="labSubmitting || !isUsable"
                @click="emit('updateForm', 'subject', preset)"
              >
                {{ preset }}
              </VChip>
            </div>
          </div>

          <AppTextarea
            :model-value="labForm.subject"
            label="Chủ thể muốn tạo ảnh *"
            placeholder="Mô tả chủ thể, hành động hoặc cảnh vật bạn muốn áp phong cách DNA này..."
            rows="3"
            :disabled="!isUsable || labSubmitting"
            class="mb-4"
            @update:model-value="emit('updateForm', 'subject', $event)"
          />

          <VRow class="mb-1">
            <VCol
              cols="12"
              sm="6"
            >
              <AppSelect
                :model-value="labForm.aspectRatio"
                label="Tỷ lệ khung hình"
                :items="aspectRatioItems"
                :disabled="!isUsable || labSubmitting"
                @update:model-value="emit('updateForm', 'aspectRatio', $event)"
              />
            </VCol>
            <VCol
              cols="12"
              sm="6"
            >
              <AppSelect
                :model-value="labForm.aiModelId"
                label="Model sinh ảnh"
                placeholder="Mặc định hệ thống"
                :items="imageModelItems"
                clearable
                :disabled="!isUsable || labSubmitting"
                @update:model-value="emit('updateForm', 'aiModelId', $event)"
              />
            </VCol>
          </VRow>

          <AppSelect
            v-if="shotItems.length"
            :model-value="labForm.shotCode"
            label="Góc chụp theo kênh (tùy chọn)"
            placeholder="Để Agent tự chọn phù hợp"
            :items="shotItems"
            clearable
            :disabled="!isUsable || labSubmitting"
            class="mb-4"
            @update:model-value="emit('updateForm', 'shotCode', $event)"
          />

          <div class="mb-4">
            <VSwitch
              :model-value="labForm.useReference"
              label="Giữ ảnh tham chiếu mẫu khi sinh ảnh"
              color="primary"
              density="compact"
              hide-details
              :disabled="!isUsable || labSubmitting || !hasReferenceImage"
              @update:model-value="emit('updateForm', 'useReference', $event)"
            />
            <div class="text-caption text-medium-emphasis mt-1">
              {{ hasReferenceImage ? 'Bật để AI tham khảo bố cục/ánh sáng trực tiếp từ ảnh mẫu.' : 'Hồ sơ chưa gắn ảnh tham chiếu — Agent sẽ chỉ dùng DNA văn bản.' }}
            </div>
          </div>

          <AppTextarea
            :model-value="labForm.instructions"
            label="Chỉ dẫn bổ sung (tùy chọn)"
            placeholder="Ví dụ: nhấn ánh sáng ven vàng ấm, thêm khoảng trống bên phải..."
            rows="2"
            :disabled="!isUsable || labSubmitting"
            class="mb-5"
            @update:model-value="emit('updateForm', 'instructions', $event)"
          />

          <div class="d-flex flex-wrap gap-3">
            <VBtn
              color="primary"
              variant="flat"
              prepend-icon="tabler-sparkles"
              :loading="labSubmitting"
              :disabled="!canRunLab"
              @click="emit('runLab')"
            >
              Sinh ảnh thử DNA
            </VBtn>
            <VBtn
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-copy"
              :disabled="!labBriefPreview"
              @click="emit('copy', labBriefPreview, 'Yêu cầu thử DNA')"
            >
              Chép kịch bản
            </VBtn>
          </div>
        </div>
      </VCol>

      <VCol
        cols="12"
        md="7"
      >
        <div class="border rounded pa-5 h-100 d-flex flex-column gap-4">
          <div>
            <div class="d-flex align-center justify-space-between gap-2 mb-1">
              <span class="text-subtitle-1 font-weight-medium">
                Kết quả thử nghiệm DNA
              </span>
              <div class="d-flex align-center gap-2">
                <VChip
                  v-if="hasPendingLabRuns"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                >
                  Đang xử lý {{ pendingLabRuns.length }} yêu cầu
                </VChip>
                <VChip
                  v-if="activeGenerated"
                  size="x-small"
                  color="success"
                  variant="tonal"
                >
                  Media #{{ activeGenerated.media_asset_id }}
                </VChip>
              </div>
            </div>
            <div class="text-body-2 text-medium-emphasis">
              Agent <code>visual_style.art_director</code> đọc DNA của <strong>{{ styleItem.name }}</strong> để tạo ảnh lưu vào thư viện Media
            </div>
          </div>

          <!-- Trạng thái lỗi hoặc cảnh báo -->
          <VAlert
            v-if="labError"
            type="error"
            variant="tonal"
          >
            {{ labError }}
          </VAlert>

          <VAlert
            v-else-if="labWarning"
            type="warning"
            variant="tonal"
          >
            {{ labWarning }}
          </VAlert>

          <VAlert
            v-if="hasPendingLabRuns && activeGenerated && activeGenerated.url"
            type="info"
            variant="tonal"
            density="compact"
          >
            Đang có <strong>{{ pendingLabRuns.length }}</strong> yêu cầu mới trong hàng đợi TaskCenter ({{ latestPendingStatus === 'running' ? 'Agent đang xử lý' : 'đang chờ worker' }}). Bạn có thể tạo tiếp hoặc đóng hộp thoại này.
          </VAlert>

          <!-- Kết quả ảnh đã sinh -->
          <div
            v-if="activeGenerated && activeGenerated.url"
            class="d-flex flex-column gap-3"
          >
            <div class="border rounded overflow-hidden bg-var-theme-background text-center">
              <VImg
                :src="activeGenerated.url"
                :alt="activeGenerated.title || styleItem.name"
                max-height="420"
                contain
              />
            </div>

            <div class="d-flex flex-wrap align-center justify-space-between gap-2">
              <div class="d-flex flex-wrap gap-2">
                <VChip
                  v-if="activeGenerated.aspect_ratio"
                  size="x-small"
                  color="primary"
                  variant="tonal"
                >
                  {{ activeGenerated.aspect_ratio }}
                </VChip>
                <VChip
                  v-if="activeGenerated.model"
                  size="x-small"
                  color="info"
                  variant="tonal"
                >
                  {{ activeGenerated.model }}
                </VChip>
                <VChip
                  v-if="activeGenerated.folder"
                  size="x-small"
                  color="secondary"
                  variant="tonal"
                  prepend-icon="tabler-folder"
                >
                  {{ activeGenerated.folder }}
                </VChip>
              </div>
              <div class="d-flex flex-wrap gap-2">
                <VBtn
                  size="small"
                  variant="tonal"
                  color="secondary"
                  prepend-icon="tabler-copy"
                  @click="emit('copy', activeGenerated.url, 'URL ảnh')"
                >
                  Chép URL
                </VBtn>
                <VBtn
                  size="small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-external-link"
                  :href="activeGenerated.url"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  Mở ảnh gốc
                </VBtn>
              </div>
            </div>

            <div
              v-if="activeGenerated.compiled_prompt"
              class="border rounded pa-3"
            >
              <div class="d-flex align-center justify-space-between gap-2 mb-1">
                <div class="d-flex align-center flex-wrap gap-2">
                  <span class="text-caption text-medium-emphasis font-weight-medium">
                    Prompt tiếng Anh đầy đủ gửi Model sinh ảnh:
                  </span>
                  <VChip
                    size="x-small"
                    variant="tonal"
                    color="secondary"
                  >
                    {{ activeGenerated.compiled_prompt.length }} ký tự
                  </VChip>
                </div>
                <VBtn
                  size="x-small"
                  variant="text"
                  color="primary"
                  prepend-icon="tabler-copy"
                  @click="emit('copy', activeGenerated.compiled_prompt, 'Prompt sinh ảnh')"
                >
                  Sao chép
                </VBtn>
              </div>
              <div class="text-body-2 prompt-block">
                {{ activeGenerated.compiled_prompt }}
              </div>
              <div
                v-if="activeGenerated.negative_prompt"
                class="mt-3 pt-2 border-t"
              >
                <div class="text-caption text-error font-weight-medium mb-1">
                  Negative Prompt gửi kèm:
                </div>
                <div class="text-caption text-medium-emphasis prompt-block">
                  {{ activeGenerated.negative_prompt }}
                </div>
              </div>
            </div>
          </div>

          <!-- Trạng thái đang chạy khi chưa có ảnh kết quả hiển thị -->
          <div
            v-else-if="hasPendingLabRuns"
            class="border rounded pa-6 text-center bg-var-theme-background"
          >
            <VProgressLinear
              indeterminate
              color="primary"
              class="mb-4"
            />
            <div class="text-body-1 font-weight-medium mb-1">
              Đã đưa {{ pendingLabRuns.length }} yêu cầu vào hàng đợi TaskCenter...
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{ latestPendingStatus === 'running' ? 'AI Agent đang xử lý.' : 'Đang chờ queue worker ai-agent tiếp nhận.' }} Bạn có thể nhập chủ thể mới để tạo tiếp hoặc đóng hộp thoại này — kết quả sẽ tự cập nhật trong TaskCenter.
            </div>
          </div>

          <!-- Trạng thái chưa chạy -->
          <div
            v-else
            class="border rounded pa-6 text-center bg-var-theme-background"
          >
            <VAvatar
              color="primary"
              variant="tonal"
              size="56"
              rounded
              class="mb-3"
            >
              <VIcon
                icon="tabler-photo-spark"
                size="28"
              />
            </VAvatar>
            <div class="text-body-1 font-weight-medium mb-1">
              Sẵn sàng chạy thử DNA
            </div>
            <div class="text-body-2 text-medium-emphasis">
              Nhập chủ thể ở khung bên trái rồi bấm <strong>Sinh ảnh thử DNA</strong> để kiểm thử phong cách này.
            </div>
          </div>

          <!-- Tóm tắt kịch bản đang soạn -->
          <div
            v-if="labBriefPreview && !activeGenerated && !hasPendingLabRuns && !labResult && !labError"
            class="border rounded pa-3"
          >
            <div class="text-caption text-medium-emphasis mb-1">
              Tóm tắt ngữ cảnh sẽ gửi AI Agent:
            </div>
            <div class="text-body-2 prompt-block">
              {{ labBriefPreview }}
            </div>
          </div>

          <!-- Lịch sử đối chiếu trong phiên -->
          <div
            v-if="currentStyleHistory.length > 1"
            class="border rounded pa-3"
          >
            <div class="text-caption text-medium-emphasis font-weight-medium mb-2">
              Lịch sử thử trong phiên ({{ currentStyleHistory.length }}):
            </div>
            <div class="d-flex flex-wrap gap-2">
              <div
                v-for="item in currentStyleHistory"
                :key="item.task_run_id"
                class="lab-history-thumb rounded border overflow-hidden cursor-pointer"
                :class="{ 'border-primary border-2': labResult?.task_run_id === item.task_run_id }"
                :title="item.subject || ''"
                @click="emit('selectHistory', item)"
              >
                <VImg
                  v-if="item.generated?.thumb_url || item.generated?.url"
                  :src="item.generated.thumb_url || item.generated.url"
                  width="64"
                  height="64"
                  cover
                />
                <div
                  v-else
                  class="d-flex align-center justify-center text-caption text-medium-emphasis"
                  style="inline-size: 64px; block-size: 64px;"
                >
                  <VIcon
                    icon="tabler-photo-off"
                    size="18"
                  />
                </div>
              </div>
            </div>
          </div>
        </div>
      </VCol>
    </VRow>
  </div>
</template>

<style scoped>
.prompt-block {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
