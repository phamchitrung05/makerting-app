<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Phòng thử DNA" bên trong `WritingProfileDetailDialog.vue`.
  =====================================================================

  Hiển thị 2 cột 5/7 thử nghiệm sinh bài viết theo 7 trục DNA văn phong:
  - Cột trái (`md="5"`): Gợi ý chủ đề nhanh, thiết lập chủ đề, kênh/định dạng,
  độ dài, model AI viết bài, dữ kiện thực tế, CTA và chỉ dẫn bổ sung.
  - Cột phải (`md="7"`): Kết quả bài viết thử từ `writing_style.writer`,
  cảnh báo/lỗi, trạng thái hàng đợi TaskCenter, chỉ số câu/từ, nút sao chép
  và lịch sử đối chiếu trong phiên.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Component trình bày thuần nhận state & phát sự kiện lên `useWritingProfileLab`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `profile`, `labForm`, `labSubmitting`, `pendingLabRuns`, `labError`,
  `labWarnings`, `labResult`, `isUsable`, `platformOptions`, `textModelOptions`,
  `selectedModelSupportsTool`, `currentHistory`, `hasPendingLabRuns`,
  `latestPendingStatus`, `canRunLab`, `labBriefPreview`.
  - OUTPUT: Emit `updateForm(field, value)`, `runLab()`,
  `selectHistory(item)`, `copy(text, label)`.
  =====================================================================
-->
<script setup>
import {
  WRITING_LAB_LENGTH_OPTIONS,
  WRITING_LAB_TOPIC_PRESETS,
} from '../../data/writingStyleStaticData'

defineProps({
  profile: {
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
  labWarnings: {
    type: Array,
    default: () => [],
  },
  labResult: {
    type: Object,
    default: null,
  },
  isUsable: {
    type: Boolean,
    default: false,
  },
  platformOptions: {
    type: Array,
    default: () => [],
  },
  textModelOptions: {
    type: Array,
    default: () => [],
  },
  selectedModelSupportsTool: {
    type: Boolean,
    default: true,
  },
  currentHistory: {
    type: Array,
    default: () => [],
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
      <!-- Cột trái (5/12): Thiết lập kịch bản thử nghiệm -->
      <VCol
        cols="12"
        md="5"
      >
        <div class="border rounded pa-5 h-100">
          <div class="text-subtitle-1 font-weight-medium mb-1">
            Thiết lập kịch bản thử nghiệm
          </div>
          <div class="text-body-2 text-medium-emphasis mb-4">
            Nhập chủ đề bất kỳ để kiểm chứng 7 trục DNA ở cột trái
          </div>

          <div class="mb-3">
            <div class="text-caption text-medium-emphasis mb-2">
              Gợi ý chủ đề thử nhanh:
            </div>
            <div class="d-flex flex-wrap gap-2">
              <VChip
                v-for="preset in WRITING_LAB_TOPIC_PRESETS"
                :key="preset"
                size="small"
                variant="tonal"
                color="primary"
                class="cursor-pointer wrap-chip"
                :disabled="labSubmitting || !isUsable"
                @click="emit('updateForm', 'topic', preset)"
              >
                {{ preset }}
              </VChip>
            </div>
          </div>

          <AppTextarea
            :model-value="labForm.topic"
            label="Chủ đề muốn viết thử *"
            placeholder="Mô tả chủ đề, câu chuyện hoặc thông điệp bạn muốn áp văn phong này..."
            rows="3"
            :disabled="!isUsable || labSubmitting"
            class="mb-4"
            @update:model-value="emit('updateForm', 'topic', $event)"
          />

          <VRow class="mb-1">
            <VCol
              cols="12"
              sm="6"
            >
              <AppSelect
                :model-value="labForm.platform"
                label="Kênh / Định dạng"
                :items="platformOptions"
                :disabled="!isUsable || labSubmitting"
                @update:model-value="emit('updateForm', 'platform', $event)"
              />
            </VCol>
            <VCol
              cols="12"
              sm="6"
            >
              <AppSelect
                :model-value="labForm.length"
                label="Độ dài mục tiêu"
                :items="WRITING_LAB_LENGTH_OPTIONS"
                :disabled="!isUsable || labSubmitting"
                @update:model-value="emit('updateForm', 'length', $event)"
              />
            </VCol>
          </VRow>

          <AppSelect
            :model-value="labForm.aiModelId"
            label="Model AI viết bài"
            placeholder="Mặc định hệ thống"
            :items="textModelOptions"
            clearable
            :disabled="!isUsable || labSubmitting"
            class="mb-3"
            @update:model-value="emit('updateForm', 'aiModelId', $event)"
          />

          <VAlert
            v-if="!selectedModelSupportsTool"
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            Model đang chọn chưa bật khả năng gọi Tool (`tool_calling`) — Agent có thể không đọc được `studio.query_data` (`writing_style`).
          </VAlert>

          <AppTextarea
            :model-value="labForm.providedFactsText"
            label="Dữ kiện thực tế / Số liệu (tùy chọn, mỗi ý 1 dòng)"
            placeholder="vd: Giảm 15% cho khách đặt trước cuối tuần&#10;Miễn phí giao nội thành"
            rows="2"
            :disabled="!isUsable || labSubmitting"
            class="mb-4"
            @update:model-value="emit('updateForm', 'providedFactsText', $event)"
          />

          <AppTextField
            :model-value="labForm.cta"
            label="Kêu gọi hành động (CTA)"
            placeholder="vd: Nhắn tin ngay để giữ suất..."
            :disabled="!isUsable || labSubmitting"
            class="mb-4"
            @update:model-value="emit('updateForm', 'cta', $event)"
          />

          <AppTextarea
            :model-value="labForm.instructions"
            label="Chỉ dẫn bổ sung (tùy chọn)"
            placeholder="vd: Nhấn mạnh cảm giác gần gũi, mở bài bằng câu hỏi..."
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
              Viết thử theo DNA
            </VBtn>
            <VBtn
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-copy"
              :disabled="!labBriefPreview"
              @click="emit('copy', labBriefPreview, 'Kịch bản thử DNA')"
            >
              Chép kịch bản
            </VBtn>
          </div>
        </div>
      </VCol>

      <!-- Cột phải (7/12): Kết quả thử nghiệm DNA -->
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
              <div class="d-flex align-center flex-wrap gap-2">
                <VChip
                  v-if="hasPendingLabRuns"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                >
                  Đang xử lý {{ pendingLabRuns.length }} yêu cầu
                </VChip>
                <VChip
                  v-if="labResult?.generated?.content"
                  size="x-small"
                  color="info"
                  variant="tonal"
                >
                  {{ labResult.generated.word_count || 0 }} từ
                </VChip>
                <VChip
                  v-if="labResult?.generated"
                  size="x-small"
                  :color="labResult.generated.used_dna_tool ? 'success' : 'warning'"
                  variant="tonal"
                >
                  {{ labResult.generated.used_dna_tool ? 'Đã gọi get_dna' : 'Chưa gọi get_dna' }}
                </VChip>
              </div>
            </div>
            <div class="text-body-2 text-medium-emphasis">
              Agent <code>writing_style.writer</code> đọc DNA của <strong>{{ profile.name }}</strong> để viết bài thử nghiệm
            </div>
          </div>

          <VAlert
            v-if="labError"
            type="error"
            variant="tonal"
          >
            {{ labError }}
          </VAlert>

          <VAlert
            v-for="(warn, idx) in labWarnings"
            :key="idx"
            type="warning"
            variant="tonal"
          >
            {{ warn }}
          </VAlert>

          <VAlert
            v-if="hasPendingLabRuns && labResult?.generated?.content"
            type="info"
            variant="tonal"
            density="compact"
          >
            Đang có <strong>{{ pendingLabRuns.length }}</strong> yêu cầu mới trong hàng đợi TaskCenter ({{ latestPendingStatus === 'running' ? 'Agent đang xử lý' : 'đang chờ worker' }}). Bạn có thể nhập chủ đề tiếp hoặc đóng hộp thoại này.
          </VAlert>

          <!-- Bài viết thử đã hoàn tất -->
          <div
            v-if="labResult?.generated?.content"
            class="d-flex flex-column gap-3"
          >
            <div class="border rounded pa-4 bg-var-theme-background text-body-1 lab-article-box">
              {{ labResult.generated.content }}
            </div>

            <div class="d-flex flex-wrap align-center justify-space-between gap-2">
              <div class="d-flex flex-wrap gap-2">
                <VChip
                  v-if="labResult.generated.model"
                  size="x-small"
                  color="info"
                  variant="tonal"
                >
                  {{ labResult.generated.provider ? `${labResult.generated.provider} / ` : '' }}{{ labResult.generated.model }}
                </VChip>
                <VChip
                  v-if="labResult.generated.metrics"
                  size="x-small"
                  color="primary"
                  variant="tonal"
                >
                  Độ dài câu TB: {{ labResult.generated.metrics.avg_words_per_sentence ?? 0 }} từ/câu
                </VChip>
              </div>
              <VBtn
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-copy"
                @click="emit('copy', labResult.generated.content, 'bài viết thử')"
              >
                Sao chép bài viết
              </VBtn>
            </div>
          </div>

          <!-- Trạng thái đang xử lý khi chưa có kết quả -->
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
              {{ latestPendingStatus === 'running' ? 'AI Agent đang viết bài thử.' : 'Đang chờ queue worker ai-agent tiếp nhận.' }} Bạn có thể nhập chủ đề mới hoặc đóng hộp thoại này.
            </div>
          </div>

          <!-- Trạng thái sẵn sàng chạy thử -->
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
                icon="tabler-sparkles"
                size="28"
              />
            </VAvatar>
            <div class="text-body-1 font-weight-medium mb-1">
              Sẵn sàng chạy thử DNA
            </div>
            <div class="text-body-2 text-medium-emphasis">
              Nhập chủ đề ở khung bên trái rồi bấm <strong>Viết thử theo DNA</strong> để kiểm thử giọng văn của hồ sơ này.
            </div>
          </div>

          <!-- Tóm tắt ngữ cảnh sẽ gửi AI Agent -->
          <div
            v-if="labBriefPreview && !labResult?.generated?.content && !hasPendingLabRuns && !labError"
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
            v-if="currentHistory.length > 1"
            class="border rounded pa-3"
          >
            <div class="text-caption text-medium-emphasis font-weight-medium mb-2">
              Lịch sử thử trong phiên ({{ currentHistory.length }}):
            </div>
            <div class="d-flex flex-wrap gap-2">
              <VChip
                v-for="item in currentHistory"
                :key="item.task_run_id"
                size="small"
                :color="labResult?.task_run_id === item.task_run_id ? 'primary' : 'secondary'"
                :variant="labResult?.task_run_id === item.task_run_id ? 'flat' : 'tonal'"
                class="cursor-pointer"
                @click="emit('selectHistory', item)"
              >
                {{ (item.brief?.topic || 'Bản thử').slice(0, 32) }} ({{ item.generated?.word_count || 0 }} từ)
              </VChip>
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

.lab-article-box {
  white-space: pre-line;
  line-height: 1.75;
}

.wrap-chip {
  block-size: auto !important;
  max-inline-size: 100%;
  padding-block: 6px;
  white-space: normal;
}

.wrap-chip :deep(.v-chip__content) {
  line-height: 1.35;
  overflow-wrap: anywhere;
  white-space: normal;
}
</style>
