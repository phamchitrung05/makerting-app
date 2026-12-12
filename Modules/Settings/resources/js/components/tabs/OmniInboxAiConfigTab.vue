<!--
  =====================================================================
  CHỨC NĂNG FILE: Sub-tab "Model & Động cơ AI" trong Cài đặt OmniInbox
  (`chat_ai_model_id`, `analysis_ai_model_id`, `vision_ai_model_id`, `image_ai_model_id`, `ai_timeout_seconds`).
  =====================================================================

  Cho phép cấu hình riêng các mô hình AI dùng cho OmniInbox mà vẫn đi
  qua CoreAi (chia sẻ API Key, xoay vòng key, SSRF guard & ghi log token):
  - Model Tư vấn & Trả lời khách (`ai_auto`, `ai_draft`).
  - Model Phân tích ngầm & Tóm tắt nhóm (`analysis_only`, AI Tự Học).
  - Model Đọc ảnh khách gửi (`vision`, phân tích 1 lần & cache vào tin nhắn).
  - Model Sinh ảnh mockup (`media.generate_image`).
  - Thời gian chờ tối đa mỗi lượt gọi AI (`ai_timeout_seconds`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - normalizeModelId(val): chuẩn hóa ID model về `number|null`.
  - textModelOptions / analysisModelOptions / imageModelOptions: lọc theo capability CoreAi.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `chatAiModelId`, `analysisAiModelId`, `imageAiModelId`, `aiTimeoutSeconds`, `errors`, `loading`.
  - OUTPUT: emits `update:chatAiModelId`, `update:analysisAiModelId`, `update:imageAiModelId`, `update:aiTimeoutSeconds`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted } from 'vue'
import { useAiConfigStore } from '@modules/CoreAi/resources/js/stores/aiConfig'

const props = defineProps({
  chatAiModelId: {
    type: [Number, String, null],
    default: null,
  },
  analysisAiModelId: {
    type: [Number, String, null],
    default: null,
  },
  imageAiModelId: {
    type: [Number, String, null],
    default: null,
  },
  visionAiModelId: {
    type: [Number, String, null],
    default: null,
  },
  aiTimeoutSeconds: {
    type: [Number, String],
    default: 45,
  },
  errors: {
    type: Object,
    default: () => ({}),
  },
  loading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits([
  'update:chatAiModelId',
  'update:analysisAiModelId',
  'update:imageAiModelId',
  'update:visionAiModelId',
  'update:aiTimeoutSeconds',
])

const ai = useAiConfigStore()

function normalizeModelId(val) {
  if (val === null || val === undefined || val === '')
    return null

  const num = Number(val)

  return Number.isFinite(num) && num > 0 ? num : null
}

const normalizedChatModelId = computed(() => normalizeModelId(props.chatAiModelId))
const normalizedAnalysisModelId = computed(() => normalizeModelId(props.analysisAiModelId))
const normalizedImageModelId = computed(() => normalizeModelId(props.imageAiModelId))
const normalizedVisionModelId = computed(() => normalizeModelId(props.visionAiModelId))

const chatModelOptions = computed(() =>
  ai.buildOptionsByCaps(['text_generation', 'structured_output'], normalizedChatModelId.value),
)

const analysisModelOptions = computed(() =>
  ai.buildOptionsByCaps(['text_generation', 'structured_output'], normalizedAnalysisModelId.value),
)

const imageModelOptions = computed(() =>
  ai.buildOptionsByCaps(['image_generation'], normalizedImageModelId.value),
)

const visionModelOptions = computed(() =>
  ai.buildOptionsByCaps(['vision'], normalizedVisionModelId.value),
)

const systemDefaultTextLabel = computed(() => {
  const id = normalizeModelId(ai.aiSettings?.values?.default_text_model_id)
  if (!id)
    return 'Chưa chỉ định (CoreAi tự chọn theo capability)'

  return ai.findModelOption(id)?.title || `Mô hình #${id}`
})

const systemDefaultImageLabel = computed(() => {
  const id = normalizeModelId(ai.aiSettings?.values?.default_image_model_id)
  if (!id)
    return 'Chưa chỉ định (CoreAi tự chọn theo capability)'

  return ai.findModelOption(id)?.title || `Mô hình #${id}`
})

const effectiveAnalysisFallbackLabel = computed(() => {
  if (normalizedChatModelId.value)
    return ai.findModelOption(normalizedChatModelId.value)?.title || `Mô hình Tư vấn #${normalizedChatModelId.value}`

  return systemDefaultTextLabel.value
})

onMounted(async () => {
  await Promise.allSettled([
    ai.fetchProviders({ withModels: true }),
    ai.fetchAiSettings(),
  ])
})
</script>

<template>
  <div class="d-flex flex-column gap-6">
    <VAlert
      type="info"
      variant="tonal"
      border="start"
    >
      <div class="d-flex flex-wrap align-center justify-space-between gap-3">
        <div>
          <div class="font-weight-medium mb-1">
            Điều phối Model riêng cho OmniInbox qua CoreAi
          </div>
          <div class="text-body-2">
            Mọi lựa chọn bên dưới vẫn chạy qua <strong>CoreAi</strong> (dùng chung API Key, xoay vòng key dự phòng và ghi log token).
            Để trống ô nào thì hệ thống dùng lại mặc định của AI Agent hoặc Cài đặt AI chung.
          </div>
        </div>

        <VBtn
          :to="{ name: 'admin-settings-general' }"
          variant="tonal"
          color="primary"
          size="small"
          prepend-icon="tabler-wand"
        >
          Mở Cài đặt AI &amp; Mô hình
        </VBtn>
      </div>
    </VAlert>

    <VCard
      title="Phân bổ Model AI theo Tác vụ OmniInbox"
      subtitle="Tách model nhanh/tiết kiệm cho chat 24/7 khỏi model nặng dùng cho viết Blog hoặc SEO."
      :loading="loading || ai.loadingProviders"
    >
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              :model-value="normalizedChatModelId"
              label="Model AI Tư vấn & Trả lời khách hàng"
              placeholder="— Mặc định theo AI Agent / Hệ thống —"
              :items="chatModelOptions"
              item-title="title"
              item-value="value"
              clearable
              :disabled="loading"
              :error-messages="errors.chat_ai_model_id"
              :hint="`Nếu bỏ trống → theo Agent hoặc mặc định hệ thống (${systemDefaultTextLabel}).`"
              persistent-hint
              @update:model-value="val => emit('update:chatAiModelId', normalizeModelId(val))"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              :model-value="normalizedAnalysisModelId"
              label="Model AI Phân tích ngầm & Tóm tắt nhóm"
              placeholder="— Mặc định (Theo Model Tư vấn hoặc Hệ thống) —"
              :items="analysisModelOptions"
              item-title="title"
              item-value="value"
              clearable
              :disabled="loading"
              :error-messages="errors.analysis_ai_model_id"
              :hint="`Chạy khi Chủ shop nhắn trong nhóm hoặc bấm Làm mới phân tích (fallback: ${effectiveAnalysisFallbackLabel}).`"
              persistent-hint
              @update:model-value="val => emit('update:analysisAiModelId', normalizeModelId(val))"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              :model-value="normalizedVisionModelId"
              label="Model AI Đọc ảnh khách gửi (Vision)"
              placeholder="— Mặc định (CoreAi tự chọn model có Vision) —"
              :items="visionModelOptions"
              item-title="title"
              item-value="value"
              clearable
              :disabled="loading"
              :error-messages="errors.vision_ai_model_id"
              hint="Luồng 2 chặng: model Vision chỉ đọc ảnh 1 lần rồi lưu mô tả vào tin nhắn để Model Tư vấn hiểu được ảnh mẫu, kể cả khi Model Tư vấn không có Vision."
              persistent-hint
              @update:model-value="val => emit('update:visionAiModelId', normalizeModelId(val))"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              :model-value="normalizedImageModelId"
              label="Model AI Sinh ảnh Mockup trong Chat"
              placeholder="— Mặc định theo Cài đặt AI Hệ thống —"
              :items="imageModelOptions"
              item-title="title"
              item-value="value"
              clearable
              :disabled="loading"
              :error-messages="errors.image_ai_model_id"
              :hint="`Áp dụng khi AI gọi media.generate_image vẽ concept (fallback: ${systemDefaultImageLabel}).`"
              persistent-hint
              @update:model-value="val => emit('update:imageAiModelId', normalizeModelId(val))"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              :model-value="aiTimeoutSeconds"
              label="Thời gian chờ tối đa mỗi lượt AI (giây)"
              type="number"
              min="15"
              max="120"
              :disabled="loading"
              :error-messages="errors.ai_timeout_seconds"
              hint="Giới hạn 15–120 giây (mặc định 45s). Đồng bộ cả thời gian giữ trạng thái đang soạn tin."
              persistent-hint
              @update:model-value="val => emit('update:aiTimeoutSeconds', val === '' ? 45 : Number(val))"
            />
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <VCard
      title="Thứ tự ưu tiên phân giải Model"
      border
      flat
    >
      <VCardText>
        <div class="d-flex flex-wrap align-center gap-2 text-body-2">
          <VChip
            size="small"
            color="primary"
            variant="tonal"
          >
            1. Model riêng OmniInbox (tại tab này)
          </VChip>
          <VIcon
            icon="tabler-arrow-right"
            size="16"
            class="text-medium-emphasis"
          />
          <VChip
            size="small"
            color="secondary"
            variant="tonal"
          >
            2. Model gắn trên AI Agent Preset
          </VChip>
          <VIcon
            icon="tabler-arrow-right"
            size="16"
            class="text-medium-emphasis"
          />
          <VChip
            size="small"
            color="secondary"
            variant="tonal"
          >
            3. Model mặc định trong CoreAi
          </VChip>
        </div>
      </VCardText>
    </VCard>
  </div>
</template>
