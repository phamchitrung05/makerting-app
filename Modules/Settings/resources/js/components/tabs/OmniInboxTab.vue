<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Hộp thư đa kênh (OmniInbox)" trong trang Cài đặt
  hệ thống (group = 'omni_inbox').
  =====================================================================
  Cho phép admin cấu hình mặc định toàn hệ thống cho OmniInbox:
  - Writing Style & Visual Style mặc định (kế thừa 3 tầng).
  - Chế độ AI mặc định, AI Agent Preset, chỉ dẫn bán hàng chung.
  - Tham số debounce, tạm dừng AI khi nhân viên chat, lịch sử chat,
  bật/tắt tự sinh ảnh mockup, rate limit và cảnh báo TaskCenter.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref, shallowRef } from 'vue'
import { omniInboxApi } from '@modules/OmniInbox/resources/js/services/omniInboxApi'
import { useSettingsGroup } from '../../composables/useSettingsGroup'
import OmniInboxAiConfigTab from './OmniInboxAiConfigTab.vue'
import OmniInboxScenariosTab from './OmniInboxScenariosTab.vue'

defineProps({
  showSaveButton: {
    type: Boolean,
    default: true,
  },
})

const {
  form,
  loading,
  saving,
  conflict,
  errors,
  snack,
  load,
  save,
} = useSettingsGroup('omni_inbox')

const activeSubTab = shallowRef('general')
const optionsLoading = shallowRef(false)

const optionsData = ref({
  writing_profiles: [],
  visual_styles: [],
  ai_modes: [],
  ai_agents: [],
})

const activeScenarioCount = computed(() =>
  (form.value.special_case_scenarios || []).filter(s => s && s.is_active !== false).length,
)

const customAiOverrideCount = computed(() => {
  let count = 0
  if (form.value.chat_ai_model_id)
    count++
  if (form.value.analysis_ai_model_id)
    count++
  if (form.value.vision_ai_model_id)
    count++
  if (form.value.image_ai_model_id)
    count++

  return count
})

const writingProfileItems = computed(() => [
  { title: '— Chưa chọn mặc định —', value: null },
  ...(optionsData.value.writing_profiles || []).map(p => ({
    title: p.content_type ? `${p.name} (${p.content_type})` : p.name,
    value: p.id,
  })),
])

const visualStyleItems = computed(() => [
  { title: '— Chưa chọn mặc định —', value: null },
  ...(optionsData.value.visual_styles || []).map(v => ({
    title: v.name,
    value: v.id,
  })),
])

const aiModeItems = computed(() => {
  const fromApi = optionsData.value.ai_modes
  if (Array.isArray(fromApi) && fromApi.length)
    return fromApi.map(m => ({ title: m.label, value: m.value }))

  return [
    { title: 'AI Soạn nháp (Duyệt gửi)', value: 'ai_draft' },
    { title: 'AI Tự động 24/7', value: 'ai_auto' },
    { title: 'Nhân viên tiếp quản', value: 'human_takeover' },
  ]
})

const agentPresetItems = computed(() => {
  const fromApi = optionsData.value.ai_agents
  if (Array.isArray(fromApi) && fromApi.length) {
    return fromApi.map(a => ({
      title: `${a.name} (${a.code})`,
      value: a.code,
    }))
  }

  return [
    { title: 'Nhân viên Tư vấn Bán hàng (omni_inbox.sales_consultant)', value: 'omni_inbox.sales_consultant' },
  ]
})

async function fetchOptions() {
  optionsLoading.value = true
  try {
    const res = await omniInboxApi.options()
    if (res) {
      optionsData.value = {
        writing_profiles: res.writing_profiles || [],
        visual_styles: res.visual_styles || [],
        ai_modes: res.ai_modes || [],
        ai_agents: res.ai_agents || [],
      }
    }
  } catch {
    // Giữ fallback option rỗng nếu chưa có dữ liệu.
  } finally {
    optionsLoading.value = false
  }
}

async function saveSettings() {
  if (!Array.isArray(form.value.special_case_scenarios))
    form.value.special_case_scenarios = []

  return save()
}

onMounted(async () => {
  await Promise.allSettled([load(), fetchOptions()])
})

defineExpose({ saveSettings })
</script>

<template>
  <div class="d-flex flex-column gap-6">
    <VAlert
      v-if="conflict"
      type="warning"
      variant="tonal"
      closable
    >
      Cấu hình OmniInbox vừa được người khác cập nhật. Bấm tải lại để lấy phiên bản mới nhất trước khi lưu.
      <template #append>
        <VBtn
          size="small"
          variant="tonal"
          @click="load"
        >
          Tải lại
        </VBtn>
      </template>
    </VAlert>

    <VTabs
      v-model="activeSubTab"
      color="primary"
      class="v-tabs-pill"
    >
      <VTab value="general">
        <VIcon
          icon="tabler-adjustments"
          size="18"
          class="me-2"
        />
        Cấu hình chung &amp; Vận hành
      </VTab>

      <VTab value="ai_models">
        <VIcon
          icon="tabler-cpu"
          size="18"
          class="me-2"
        />
        Model &amp; Động cơ AI
        <VChip
          size="x-small"
          :color="activeSubTab === 'ai_models'
            ? 'white'
            : (customAiOverrideCount > 0 ? 'primary' : 'secondary')"
          variant="tonal"
          class="ms-2 font-weight-medium"
          :class="{ 'text-white': activeSubTab === 'ai_models' }"
        >
          {{ customAiOverrideCount > 0 ? `${customAiOverrideCount} riêng` : 'Mặc định' }}
        </VChip>
      </VTab>

      <VTab value="scenarios">
        <VIcon
          icon="tabler-message-chatbot"
          size="18"
          class="me-2"
        />
        Câu mở đầu &amp; Tình huống đặc biệt
        <VChip
          size="x-small"
          :color="activeSubTab === 'scenarios'
            ? 'white'
            : ((activeScenarioCount > 0 || form.first_reply_greeting || form.reply_quote_enabled) ? 'primary' : 'secondary')"
          variant="tonal"
          class="ms-2 font-weight-medium"
          :class="{ 'text-white': activeSubTab === 'scenarios' }"
        >
          {{ activeScenarioCount + (form.first_reply_greeting ? 1 : 0) + (form.reply_quote_enabled ? 1 : 0) }}
        </VChip>
      </VTab>
    </VTabs>

    <VWindow v-model="activeSubTab">
      <VWindowItem value="general">
        <div class="d-flex flex-column gap-6">
          <VCard
            title="Phong cách & AI Mặc định (OmniInbox)"
            subtitle="Giá trị mặc định toàn hệ thống cho mọi kênh và hội thoại mới nếu không bị ghi đè riêng."
            :loading="loading || optionsLoading"
          >
            <VCardText>
              <VRow>
                <VCol
                  cols="12"
                  md="6"
                >
                  <AppSelect
                    v-model="form.default_writing_profile_id"
                    label="Writing Style mặc định"
                    :items="writingProfileItems"
                    item-title="title"
                    item-value="value"
                    clearable
                    :error-messages="errors.default_writing_profile_id"
                    hint="AI dùng văn phong này khi soạn nháp/trả lời nếu kênh & hội thoại không chọn riêng."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <AppSelect
                    v-model="form.default_visual_style_id"
                    label="Visual Style mặc định"
                    :items="visualStyleItems"
                    item-title="title"
                    item-value="value"
                    clearable
                    :error-messages="errors.default_visual_style_id"
                    hint="Dùng làm phong cách chuẩn khi AI tạo ảnh mockup / concept minh họa cho khách."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <AppSelect
                    v-model="form.default_ai_mode"
                    label="Chế độ AI mặc định cho kênh mới"
                    :items="aiModeItems"
                    item-title="title"
                    item-value="value"
                    :error-messages="errors.default_ai_mode"
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <AppSelect
                    v-model="form.ai_agent_preset_key"
                    label="AI Agent Preset sử dụng"
                    :items="agentPresetItems"
                    item-title="title"
                    item-value="value"
                    :error-messages="errors.ai_agent_preset_key"
                  />
                </VCol>

                <VCol cols="12">
                  <AppTextarea
                    v-model="form.global_sales_instructions"
                    label="Chỉ dẫn bán hàng & quy tắc chung cho AI"
                    placeholder="Ví dụ: Giờ làm việc 8:00–17:30. Báo giá sơ bộ rõ ràng, xin kích thước + số lượng trước khi chốt mẫu..."
                    rows="3"
                    :error-messages="errors.global_sales_instructions"
                    hint="Tiêm bổ sung vào ngữ cảnh mọi lần AI Agent tư vấn trên OmniInbox."
                    persistent-hint
                  />
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <VCard
            title="Điều phối, Thời gian & An toàn Vận hành"
            subtitle="Kiểm soát nhịp gom tin nhắn, tạm dừng khi nhân viên trực chat, giới hạn gửi và chi phí sinh ảnh."
            :loading="loading"
          >
            <VCardText>
              <VRow>
                <VCol
                  cols="12"
                  md="3"
                >
                  <AppTextField
                    v-model.number="form.debounce_seconds"
                    label="Gom tin nhắn (giây)"
                    type="number"
                    min="1"
                    max="30"
                    :error-messages="errors.debounce_seconds"
                    hint="Chờ khách ngừng gõ 1–30s."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="3"
                >
                  <AppTextField
                    v-model.number="form.human_pause_minutes"
                    label="Tạm dừng AI (phút)"
                    type="number"
                    min="1"
                    max="1440"
                    :error-messages="errors.human_pause_minutes"
                    hint="Khi nhân viên gõ tay."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="3"
                >
                  <AppTextField
                    v-model.number="form.max_history_messages"
                    label="Số tin ngữ cảnh AI"
                    type="number"
                    min="5"
                    max="500"
                    :error-messages="errors.max_history_messages"
                    hint="5–500 tin gần nhất."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="3"
                >
                  <AppTextField
                    v-model.number="form.rate_limit_per_min"
                    label="Giới hạn gửi / phút"
                    type="number"
                    min="5"
                    max="120"
                    :error-messages="errors.rate_limit_per_min"
                    hint="Tối đa tin/phút/kênh."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <VSwitch
                    v-model="form.ai_auto_generate_image"
                    label="Cho phép AI tự sinh ảnh mockup từ Visual Style"
                    hint="Bật để Agent có thể gọi media.generate_image kèm Visual Style khi khách hỏi mẫu thiết kế."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <VSwitch
                    v-model="form.escalate_notify_enabled"
                    label="Gửi cảnh báo TaskCenter khi AI chuyển giao nhân viên"
                    hint="Ghi sự kiện cảnh báo lên TaskCenter khi khách yêu cầu gặp người thật."
                    persistent-hint
                  />
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <VCard
            title="Chống bắn trùng tin & Tối ưu đọc ảnh (Vision)"
            subtitle="Điều chỉnh khóa 1 worker/ô chat, kiểm tra lại A2 trước khi gửi tin và ngưỡng lọc album ảnh mẫu."
            :loading="loading"
          >
            <VCardText>
              <VRow>
                <VCol
                  cols="12"
                  md="6"
                >
                  <VSwitch
                    v-model="form.single_worker_per_conversation"
                    label="Khóa 1 worker cho mỗi ô chat (WithoutOverlapping)"
                    hint="Bật để mỗi ô chat chỉ chạy tối đa 1 lượt AI tại một thời điểm (an toàn tool, tiết kiệm token). Tắt nếu muốn worker mới chạy song song ngay khi khách nhắn chen."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <VSwitch
                    v-model="form.double_check_after_llm"
                    label="Kiểm tra lại A2 sau Vision & sau khi AI trả lời"
                    hint="Hủy không gửi câu trả lời cũ nếu khách vừa nhắn thêm tin mới hoặc chủ shop vừa vào chat trong lúc AI đang suy nghĩ."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="3"
                >
                  <AppTextField
                    v-model.number="form.image_only_min_debounce_seconds"
                    label="Chờ ảnh trống chữ (giây)"
                    type="number"
                    min="0"
                    max="60"
                    :error-messages="errors.image_only_min_debounce_seconds"
                    hint="0 = tắt; mặc định 12s chờ khách gõ mô tả sau ảnh."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="3"
                >
                  <AppTextField
                    v-model.number="form.vision_max_images_per_turn"
                    label="Số ảnh Vision / lượt"
                    type="number"
                    min="1"
                    max="10"
                    :error-messages="errors.vision_max_images_per_turn"
                    hint="Tối đa 1–10 ảnh mới đọc mỗi lượt (mặc định 2)."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="3"
                >
                  <AppTextField
                    v-model.number="form.vision_bulk_album_min_images"
                    label="Ngưỡng cắt album shop (ảnh)"
                    type="number"
                    min="0"
                    max="50"
                    :error-messages="errors.vision_bulk_album_min_images"
                    hint="0 = đọc tất cả; mặc định ≥ 5 ảnh chỉ đọc 1 đại diện."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="3"
                >
                  <AppTextField
                    v-model.number="form.vision_bulk_album_gap_seconds"
                    label="Khoảng cách gom album (giây)"
                    type="number"
                    min="5"
                    max="120"
                    :error-messages="errors.vision_bulk_album_gap_seconds"
                    hint="Ảnh shop gửi cách nhau ≤ N giây tính là 1 album."
                    persistent-hint
                  />
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <VCard
            title="Trí nhớ dài hạn (Tóm tắt cuốn chiếu — Rolling Summary)"
            subtitle="Tự động nén các tin nhắn cũ chạy nền bằng Model Phân tích (không gọi lại Vision, không làm chậm phản hồi realtime) để AI nhớ giá báo & quy cách xuyên suốt hội thoại dài."
            :loading="loading"
          >
            <VCardText>
              <VRow>
                <VCol cols="12">
                  <VSwitch
                    v-model="form.rolling_summary_enabled"
                    label="Bật Tóm tắt cuốn chiếu dài hạn (Rolling Summary)"
                    hint="Áp dụng cho cả hội thoại Khách hàng và Phòng Điều hành Center Agent (loại trừ Phòng Train AI). Hội thoại ngắn dưới ngưỡng sẽ không tốn thêm token."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <AppTextField
                    v-model.number="form.rolling_summary_recent_window"
                    label="Cửa sổ tin nhắn tươi giữ nguyên văn"
                    type="number"
                    min="10"
                    max="60"
                    :disabled="!form.rolling_summary_enabled"
                    :error-messages="errors.rolling_summary_recent_window"
                    hint="10–60 tin gần nhất luôn giữ nguyên văn (mặc định 25 tin)."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <AppTextField
                    v-model.number="form.rolling_summary_batch_size"
                    label="Kích thước mỗi lô nén (tin)"
                    type="number"
                    min="5"
                    max="50"
                    :disabled="!form.rolling_summary_enabled"
                    :error-messages="errors.rolling_summary_batch_size"
                    hint="5–50 tin trôi ra ngoài cửa sổ mới kích hoạt nén 1 lần (mặc định 15 tin)."
                    persistent-hint
                  />
                </VCol>
              </VRow>
            </VCardText>
          </VCard>
        </div>
      </VWindowItem>

      <VWindowItem value="ai_models">
        <OmniInboxAiConfigTab
          :chat-ai-model-id="form.chat_ai_model_id ?? null"
          :analysis-ai-model-id="form.analysis_ai_model_id ?? null"
          :vision-ai-model-id="form.vision_ai_model_id ?? null"
          :image-ai-model-id="form.image_ai_model_id ?? null"
          :ai-timeout-seconds="form.ai_timeout_seconds ?? 45"
          :errors="errors"
          :loading="loading"
          @update:chat-ai-model-id="val => { form.chat_ai_model_id = val }"
          @update:analysis-ai-model-id="val => { form.analysis_ai_model_id = val }"
          @update:vision-ai-model-id="val => { form.vision_ai_model_id = val }"
          @update:image-ai-model-id="val => { form.image_ai_model_id = val }"
          @update:ai-timeout-seconds="val => { form.ai_timeout_seconds = val }"
        />
      </VWindowItem>

      <VWindowItem value="scenarios">
        <OmniInboxScenariosTab
          :first-reply-greeting="form.first_reply_greeting || ''"
          :reply-quote-enabled="Boolean(form.reply_quote_enabled)"
          :reply-quote-mode="form.reply_quote_mode || 'multi_topic'"
          :reply-quote-instructions="form.reply_quote_instructions || ''"
          :special-case-scenarios="Array.isArray(form.special_case_scenarios) ? form.special_case_scenarios : []"
          :errors="errors"
          :loading="loading"
          @update:first-reply-greeting="val => { form.first_reply_greeting = val || null }"
          @update:reply-quote-enabled="val => { form.reply_quote_enabled = Boolean(val) }"
          @update:reply-quote-mode="val => { form.reply_quote_mode = val || 'multi_topic' }"
          @update:reply-quote-instructions="val => { form.reply_quote_instructions = val || null }"
          @update:special-case-scenarios="val => { form.special_case_scenarios = val }"
        />
      </VWindowItem>
    </VWindow>

    <div
      v-if="showSaveButton"
      class="d-flex justify-end"
    >
      <VBtn
        variant="flat"
        color="primary"
        prepend-icon="tabler-device-floppy"
        :loading="saving"
        :disabled="loading"
        @click="saveSettings"
      >
        Lưu cài đặt OmniInbox
      </VBtn>
    </div>

    <VSnackbar
      v-model="snack.show"
      :color="snack.color"
      location="bottom end"
      timeout="3000"
    >
      {{ snack.text }}
    </VSnackbar>
  </div>
</template>
