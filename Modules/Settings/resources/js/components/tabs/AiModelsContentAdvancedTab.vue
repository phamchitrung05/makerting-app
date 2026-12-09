<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab 7 "Tạo nội dung" và Tab 8 "Cài đặt nâng cao"
  bên trong Cài đặt AI & Mô hình (phân nhánh theo prop `mode`).
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (khởi tạo dữ liệu demo cục bộ từ `aiModelsStaticData`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `mode` ('content' | 'advanced').
  - OUTPUT: UI cấu hình Content Pipeline hoặc Hyperparameters nâng cao.
  =====================================================================
-->
<script setup>
import { reactive } from 'vue'
import {
  createDefaultAdvancedAi,
  createDefaultContentPipeline,
} from '../../data/aiModelsStaticData'

defineProps({
  mode: {
    type: String,
    default: 'content',
  },
})

const contentPipeline = reactive(createDefaultContentPipeline())
const advancedAi = reactive(createDefaultAdvancedAi())
</script>

<template>
  <!-- TAB 7: TẠO NỘI DUNG -->
  <VCard
    v-if="mode === 'content'"
    title="Quy trình Tự động Tạo Nội dung (Content Pipeline)"
    subtitle="Tùy chỉnh cấu trúc bài đăng mạng xã hội, số lượng Hashtag và bộ lọc an toàn nội dung."
    border
  >
    <VCardText>
      <VRow>
        <VCol
          cols="12"
          md="6"
        >
          <div class="mb-4">
            <div class="text-body-2 font-weight-medium mb-2">
              Số lượng Hashtag tự động mỗi bài
            </div>
            <AppSelect
              v-model="contentPipeline.hashtagCount"
              :items="['3 – 5 Hashtags', '5 – 10 Hashtags', 'Không dùng Hashtag']"
              hide-details
            />
          </div>
          <div>
            <div class="text-body-2 font-weight-medium mb-2">
              Mức độ sử dụng biểu tượng cảm xúc (Emoji)
            </div>
            <AppSelect
              v-model="contentPipeline.emojiLevel"
              :items="['Vừa phải (2–4 emoji/đoạn)', 'Nhiều & Sinh động', 'Tối giản (Chỉ ở tiêu đề)']"
              hide-details
            />
          </div>
        </VCol>

        <VCol
          cols="12"
          md="6"
        >
          <div class="d-flex flex-column gap-4">
            <div class="d-flex align-center justify-space-between">
              <span class="text-body-2">Tự động thêm câu kêu gọi hành động (CTA) cuối bài</span>
              <VSwitch
                v-model="contentPipeline.autoCta"
                color="primary"
                hide-details
                inset
              />
            </div>
            <div class="d-flex align-center justify-space-between">
              <span class="text-body-2">Kiểm duyệt từ ngữ vi phạm chính sách quảng cáo</span>
              <VSwitch
                v-model="contentPipeline.policyCheck"
                color="primary"
                hide-details
                inset
              />
            </div>
            <div class="d-flex align-center justify-space-between">
              <span class="text-body-2">Tự động dịch đa ngôn ngữ khi đăng chéo nền tảng</span>
              <VSwitch
                v-model="contentPipeline.autoTranslate"
                color="primary"
                hide-details
                inset
              />
            </div>
          </div>
        </VCol>
      </VRow>
    </VCardText>
  </VCard>

  <!-- TAB 8: CÀI ĐẶT NÂNG CAO -->
  <VCard
    v-else
    title="Cài đặt Kỹ thuật &amp; Siêu tham số (Hyperparameters)"
    subtitle="Điều chỉnh độ sáng tạo của mô hình (Temperature), cơ chế chuyển đổi dự phòng (Fallback) và bộ nhớ đệm."
    border
  >
    <VCardText>
      <VRow>
        <VCol
          cols="12"
          md="6"
        >
          <div class="mb-4">
            <div class="d-flex justify-space-between align-center mb-2">
              <span class="text-body-2 font-weight-medium">Độ sáng tạo (Temperature: {{ advancedAi.temperature }})</span>
              <span class="text-caption text-medium-emphasis">0.0 = Chính xác • 1.0 = Sáng tạo</span>
            </div>
            <VSlider
              v-model="advancedAi.temperature"
              min="0"
              max="1"
              step="0.1"
              color="primary"
              hide-details
            />
          </div>
          <div>
            <div class="text-body-2 font-weight-medium mb-2">
              Mô hình dự phòng khi quá tải (Fallback Model)
            </div>
            <AppSelect
              v-model="advancedAi.fallbackModel"
              :items="['Claude 3.5 Sonnet (Anthropic)', 'Gemini 1.5 Flash (Google)', 'GPT-4o Mini (OpenAI)']"
              hide-details
            />
          </div>
        </VCol>

        <VCol
          cols="12"
          md="6"
        >
          <div class="mb-4">
            <div class="text-body-2 font-weight-medium mb-2">
              Webhook nhận sự kiện hoàn tất tác vụ AI
            </div>
            <AppTextField
              v-model="advancedAi.webhookUrl"
              prepend-inner-icon="tabler-webhook"
              hide-details
            />
          </div>
          <div class="d-flex align-center justify-space-between">
            <div>
              <div class="text-body-2 font-weight-medium">
                Bật Semantic Cache
              </div>
              <div class="text-caption text-medium-emphasis">
                Lưu đệm câu trả lời tương tự — tiết kiệm tới 35% chi phí token.
              </div>
            </div>
            <VSwitch
              v-model="advancedAi.semanticCache"
              color="primary"
              hide-details
              inset
            />
          </div>
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
