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
import { REPLY_QUOTE_MODE_LABELS } from '../../data/omniInboxFlagsStaticData'
import OmniInboxFlagConfigDialog from '../dialogs/OmniInboxFlagConfigDialog.vue'
import OmniInboxAiConfigTab from './OmniInboxAiConfigTab.vue'
import OmniInboxFlagsTab from './OmniInboxFlagsTab.vue'
import OmniInboxMediaArchiveTab from './OmniInboxMediaArchiveTab.vue'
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
const flagConfigDialogOpen = shallowRef(false)
const activeConfigFlagKey = shallowRef('')

const optionsData = ref({
  writing_profiles: [],
  visual_styles: [],
  ai_modes: [],
  ai_agents: [],
})

const activeScenarioCount = computed(() =>
  (form.value.special_case_scenarios || []).filter(s => s && s.is_active !== false).length,
)

const activeMediaArchiveRuleCount = computed(() =>
  (form.value.media_archive_rules || []).filter(r => r && r.is_active !== false && String(r.description || '').trim() !== '').length,
)

const policyFlagsPayload = computed(() => ({
  allow_ai_silence: form.value.allow_ai_silence !== false,
  reply_quote_enabled: Boolean(form.value.reply_quote_enabled),
  ai_auto_generate_image: Boolean(form.value.ai_auto_generate_image),
  rolling_summary_enabled: Boolean(form.value.rolling_summary_enabled),
  escalate_notify_enabled: Boolean(form.value.escalate_notify_enabled),
  double_check_after_llm: Boolean(form.value.double_check_after_llm),
  single_worker_per_conversation: Boolean(form.value.single_worker_per_conversation),
}))

const enabledPolicyFlagsCount = computed(() =>
  Object.values(policyFlagsPayload.value).filter(Boolean).length,
)

/**
 * CHỨC NĂNG: Cập nhật giá trị công tắc của 1 cờ chính sách từ tab Danh mục Cờ.
 * INPUT: { key: string, value: boolean }. OUTPUT: void.
 */
function handleUpdatePolicyFlag({ key, value }) {
  form.value[key] = Boolean(value)
}

const flagConfigSummaries = computed(() => ({
  rolling_summary_enabled: `Cửa sổ tươi: ${Number(form.value.rolling_summary_recent_window ?? 25)} tin · Lô nén: ${Number(form.value.rolling_summary_batch_size ?? 15)} tin`,
  reply_quote_enabled: `Phạm vi: ${REPLY_QUOTE_MODE_LABELS[form.value.reply_quote_mode] || 'Thông minh'}${form.value.reply_quote_instructions ? ' · Có chỉ dẫn riêng' : ''}`,
}))

/**
 * CHỨC NĂNG: Mở hộp thoại cấu hình tham số phụ cho cờ chính sách được chọn.
 * INPUT: string key. OUTPUT: void.
 */
function handleOpenFlagConfig(key) {
  activeConfigFlagKey.value = key
  flagConfigDialogOpen.value = true
}

/**
 * CHỨC NĂNG: Áp dụng các tham số cấu hình từ hộp thoại cờ vào `form` cài đặt chung.
 * INPUT: Object patch. OUTPUT: void.
 */
function handleApplyFlagConfig(patch) {
  Object.assign(form.value, patch)
}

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

const chatMessagesPageSizeItems = [
  { title: '100 tin / đợt (Khuyên dùng)', value: 100 },
  { title: '150 tin / đợt', value: 150 },
  { title: '200 tin / đợt', value: 200 },
]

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
  if (!Array.isArray(form.value.media_archive_rules))
    form.value.media_archive_rules = []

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
            : ((activeScenarioCount > 0 || form.first_reply_greeting) ? 'primary' : 'secondary')"
          variant="tonal"
          class="ms-2 font-weight-medium"
          :class="{ 'text-white': activeSubTab === 'scenarios' }"
        >
          {{ activeScenarioCount + (form.first_reply_greeting ? 1 : 0) }}
        </VChip>
      </VTab>

      <VTab value="flags">
        <VIcon
          icon="tabler-flag"
          size="18"
          class="me-2"
        />
        Danh mục Cờ
        <VChip
          size="x-small"
          :color="activeSubTab === 'flags' ? 'white' : 'info'"
          variant="tonal"
          class="ms-2 font-weight-medium"
          :class="{ 'text-white': activeSubTab === 'flags' }"
        >
          {{ enabledPolicyFlagsCount }}/7 bật
        </VChip>
      </VTab>

      <VTab value="media_archive">
        <VIcon
          icon="tabler-photo-down"
          size="18"
          class="me-2"
        />
        Tự lưu ảnh
        <VChip
          size="x-small"
          :color="activeSubTab === 'media_archive'
            ? 'white'
            : (form.media_archive_enabled && activeMediaArchiveRuleCount > 0 ? 'success' : 'secondary')"
          variant="tonal"
          class="ms-2 font-weight-medium"
          :class="{ 'text-white': activeSubTab === 'media_archive' }"
        >
          {{ form.media_archive_enabled ? `${activeMediaArchiveRuleCount} mục` : 'Tắt' }}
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
                  sm="6"
                  md="4"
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
                  sm="6"
                  md="4"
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
                  sm="6"
                  md="4"
                >
                  <AppTextField
                    v-model.number="form.max_history_messages"
                    label="Số tin ngữ cảnh AI"
                    type="number"
                    min="5"
                    max="500"
                    :error-messages="errors.max_history_messages"
                    hint="5–500 tin gần nhất gửi cho AI."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                  md="6"
                >
                  <AppSelect
                    v-model.number="form.chat_messages_page_size"
                    label="Số tin hiển thị trên ô chat / đợt tải"
                    :items="chatMessagesPageSizeItems"
                    item-title="title"
                    item-value="value"
                    :error-messages="errors.chat_messages_page_size"
                    hint="Mở hội thoại tải N tin gần nhất; cuộn lên đỉnh tự động tải thêm từng đợt N tin cũ hơn."
                    persistent-hint
                  />
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                  md="6"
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
              </VRow>
            </VCardText>
          </VCard>

          <VCard
            title="Tham số đọc ảnh (Vision)"
            subtitle="Điều chỉnh độ trễ ảnh trống chữ, số ảnh đọc mỗi lượt và ngưỡng lọc album mẫu."
            :loading="loading"
          >
            <VCardText>
              <VRow>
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

          <VAlert
            type="info"
            variant="tonal"
            density="compact"
            icon="tabler-flag"
          >
            Toàn bộ công tắc bật/tắt (AI im lặng, Reply Quote, Tóm tắt cuốn chiếu, tự sinh ảnh, chốt chặn A2, khóa worker, cảnh báo TaskCenter) và tham số đi kèm đã được gom tại tab <strong>Danh mục Cờ</strong>.
          </VAlert>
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
          :special-case-scenarios="Array.isArray(form.special_case_scenarios) ? form.special_case_scenarios : []"
          :errors="errors"
          :loading="loading"
          @update:first-reply-greeting="val => { form.first_reply_greeting = val || null }"
          @update:special-case-scenarios="val => { form.special_case_scenarios = val }"
        />
      </VWindowItem>

      <VWindowItem value="flags">
        <OmniInboxFlagsTab
          :policy-flags="policyFlagsPayload"
          :config-summaries="flagConfigSummaries"
          :loading="loading"
          @update-policy-flag="handleUpdatePolicyFlag"
          @open-flag-config="handleOpenFlagConfig"
        />
      </VWindowItem>

      <VWindowItem value="media_archive">
        <OmniInboxMediaArchiveTab
          :media-archive-enabled="Boolean(form.media_archive_enabled)"
          :media-archive-rules="Array.isArray(form.media_archive_rules) ? form.media_archive_rules : []"
          :errors="errors"
          :loading="loading"
          @update:media-archive-enabled="val => { form.media_archive_enabled = Boolean(val) }"
          @update:media-archive-rules="val => { form.media_archive_rules = val }"
        />
      </VWindowItem>
    </VWindow>

    <OmniInboxFlagConfigDialog
      v-model="flagConfigDialogOpen"
      :flag-key="activeConfigFlagKey"
      :values="form"
      :errors="errors"
      @apply="handleApplyFlagConfig"
    />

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
