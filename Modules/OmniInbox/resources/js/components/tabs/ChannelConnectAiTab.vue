<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "AI & Văn phong" trong `ChannelConnectDialog.vue`.
  =====================================================================

  Gom toàn bộ cấu hình hành vi AI áp dụng riêng cho kênh:
  - AI Agent phụ trách riêng cho kênh (`ai_agent_preset_key`, kế thừa Global nếu bỏ trống)
  - Tên xưng hô Trợ lý AI (`ai_persona_name`)
  - Chế độ AI mặc định (`default_ai_mode`), Tạm dừng khi nhân viên chat (`human_pause_minutes`)
  & Thời gian gom tin nhắn riêng kênh Zalo Cá nhân (`debounce_seconds`, chỉ hiển thị khi `isZaloPersonal`)
  - Writing Style & Visual Style ghi đè riêng cho kênh
  - Công tắc Tự tách 2–3 bong bóng chat liên tiếp (`ai_split_bubbles`)

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `form`, `formErrors`, `isZaloPersonal`, `globalDebounceSeconds`, `aiAgentItems`, `executiveAgentCode`, `adminUserItems`, `aiModeItems`, `writingProfileItems`, `visualStyleItems`.
  - OUTPUT: Emit `update-field(key, value)`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */

defineProps({
  form: { type: Object, required: true },
  formErrors: { type: Object, default: () => ({}) },
  isZaloPersonal: { type: Boolean, default: false },
  globalDebounceSeconds: { type: Number, default: 4 },
  aiAgentItems: { type: Array, default: () => [] },
  aiWorkflowItems: { type: Array, default: () => [] },
  executiveAgentCode: { type: String, default: 'studio.central_assistant' },
  adminUserItems: { type: Array, default: () => [] },
  aiModeItems: { type: Array, default: () => [] },
  writingProfileItems: { type: Array, default: () => [] },
  visualStyleItems: { type: Array, default: () => [] },
})

const emit = defineEmits(['updateField'])

const workflowModeItems = [
  { title: 'Chạy thực tế (Live — Workflow trực tiếp xử lý & trả lời)', value: 'live' },
  { title: 'Chạy ngầm đối chiếu (Shadow — Agent tự do trả lời thật, Workflow ghi log đối chiếu)', value: 'shadow' },
]

/**
 * CHỨC NĂNG: Phát cập nhật 1 trường cấu hình AI lên `ChannelConnectDialog`.
 * INPUT: key (string), value (any). OUTPUT: void.
 */
function updateField(key, value) {
  emit('updateField', key, value)
}
</script>

<template>
  <VRow>
    <VCol cols="12">
      <AppSelect
        :model-value="form.is_executive_channel ? executiveAgentCode : form.ai_agent_preset_key"
        label="AI Agent phụ trách kênh (tùy chọn)"
        :items="aiAgentItems"
        item-title="title"
        item-value="value"
        :disabled="Boolean(form.is_executive_channel)"
        :clearable="!form.is_executive_channel"
        :hint="form.is_executive_channel
          ? 'Đang bật Kênh Điều hành Nội bộ: kênh tự động chuyển sang Center Agent duy nhất và khóa chọn Agent tư vấn. Chỉnh Prompt / Model LLM / Tri thức tại AI Agent Studio.'
          : 'Chọn Agent Tư vấn khách hàng phụ trách kênh này (Center Agent được bật riêng bên dưới cho Zalo Cá nhân hoặc ở tab Thông tin của từng Nhóm trong Live Chat).'"
        persistent-hint
        :error-messages="formErrors['settings_json.ai_agent_preset_key']"
        @update:model-value="val => !form.is_executive_channel && updateField('ai_agent_preset_key', val)"
      />
    </VCol>

    <VCol cols="12">
      <AppSelect
        :model-value="form.is_executive_channel ? null : form.ai_workflow_id"
        label="Quy trình AI Workflow cho kênh (tùy chọn)"
        :items="aiWorkflowItems"
        item-title="title"
        item-value="value"
        :disabled="Boolean(form.is_executive_channel)"
        :clearable="!form.is_executive_channel"
        prepend-inner-icon="tabler-git-branch"
        :hint="form.is_executive_channel
          ? 'Kênh Điều hành Nội bộ luôn dùng trực tiếp Center Agent và không chạy Workflow tư vấn.'
          : 'Bỏ trống = chạy AI Agent tự do 100% như cũ. Chọn 1 Workflow đã xuất bản (Publish) để chạy theo sơ đồ gom thông số, tra giá & nhắc khách tự động.'"
        persistent-hint
        :error-messages="formErrors['settings_json.ai_workflow_id']"
        @update:model-value="val => !form.is_executive_channel && updateField('ai_workflow_id', val)"
      />
    </VCol>

    <VCol
      v-if="!form.is_executive_channel && form.ai_workflow_id"
      cols="12"
    >
      <AppSelect
        :model-value="form.ai_workflow_mode || 'live'"
        label="Chế độ chạy AI Workflow"
        :items="workflowModeItems"
        item-title="title"
        item-value="value"
        prepend-inner-icon="tabler-eye-check"
        :hint="form.ai_workflow_mode === 'shadow'
          ? 'Chế độ Shadow an toàn 100%: KHÔNG gửi tin ra Zalo, KHÔNG tạo đơn thật — chỉ ghi trace vào màn Phiên chạy Workflow để bạn đối chiếu.'
          : 'Chế độ Live: Workflow trực tiếp điều phối lượt tư vấn trên kênh này.'"
        persistent-hint
        :error-messages="formErrors['settings_json.ai_workflow_mode']"
        @update:model-value="val => updateField('ai_workflow_mode', val || 'live')"
      />
    </VCol>

    <VCol cols="12">
      <AppTextField
        :model-value="form.ai_persona_name"
        label="Tên xưng hô Trợ lý AI trên kênh (tùy chọn)"
        placeholder="Ví dụ: Hoa, Thảo Nhi, Trợ lý Xưởng In..."
        hint="AI sẽ dùng tên này khi chào, giới thiệu hoặc ký tên trên kênh này (giữ nguyên đại từ của Writing Style); trong nhóm chat hỗ trợ gọi @Tên_này."
        persistent-hint
        clearable
        :maxlength="60"
        :error-messages="formErrors['settings_json.ai_persona_name']"
        @update:model-value="val => updateField('ai_persona_name', val)"
      />
    </VCol>

    <VCol
      cols="12"
      :md="isZaloPersonal ? 4 : 6"
    >
      <AppSelect
        :model-value="form.default_ai_mode"
        label="Chế độ AI mặc định"
        :items="aiModeItems"
        item-title="title"
        item-value="value"
        :error-messages="formErrors.default_ai_mode"
        @update:model-value="val => updateField('default_ai_mode', val)"
      />
    </VCol>

    <VCol
      v-if="isZaloPersonal"
      cols="12"
      md="4"
    >
      <AppTextField
        :model-value="form.debounce_seconds"
        label="Gom tin nhắn riêng kênh (giây)"
        :placeholder="`Mặc định chung (${globalDebounceSeconds}s)`"
        type="number"
        min="1"
        max="30"
        clearable
        :error-messages="formErrors['settings_json.debounce_seconds']"
        hint="Để trống = dùng mặc định chung. Zalo Cá nhân nên đặt 4–5s vì AI tự gia hạn chờ khi khách còn đang gõ."
        persistent-hint
        @update:model-value="val => updateField('debounce_seconds', (val === '' || val === null || val === undefined) ? null : Number(val))"
      />
    </VCol>

    <VCol
      cols="12"
      :md="isZaloPersonal ? 4 : 6"
    >
      <AppTextField
        :model-value="form.human_pause_minutes"
        label="Tạm dừng AI khi nhân viên chat (phút)"
        type="number"
        min="1"
        :error-messages="formErrors['settings_json.human_pause_minutes']"
        hint="Mặc định 30 phút. Trong thời gian này AI chỉ chạy ngầm cập nhật CRM/tóm tắt."
        persistent-hint
        @update:model-value="val => updateField('human_pause_minutes', Number(val))"
      />
    </VCol>

    <VCol
      cols="12"
      md="6"
    >
      <AppSelect
        :model-value="form.default_writing_profile_id"
        label="Writing Style riêng cho kênh (tùy chọn)"
        :items="writingProfileItems"
        item-title="title"
        item-value="value"
        clearable
        @update:model-value="val => updateField('default_writing_profile_id', val)"
      />
    </VCol>

    <VCol
      cols="12"
      md="6"
    >
      <AppSelect
        :model-value="form.default_visual_style_id"
        label="Visual Style riêng cho kênh (tùy chọn)"
        :items="visualStyleItems"
        item-title="title"
        item-value="value"
        clearable
        @update:model-value="val => updateField('default_visual_style_id', val)"
      />
    </VCol>

    <VCol cols="12">
      <VDivider class="my-1" />
    </VCol>

    <VCol cols="12">
      <VSwitch
        :model-value="Boolean(form.ai_split_bubbles)"
        label="Tự tách câu trả lời AI thành 2–3 tin nhắn ngắn liên tiếp (chỉ gọi AI 1 lần)"
        color="primary"
        hint="Khi AI trả lời nhiều ý cách nhau bằng dòng trống, hệ thống tự gửi nối tiếp từng bong bóng gọn (tối đa 3 tin) giống nhịp chat tự nhiên."
        persistent-hint
        @update:model-value="val => updateField('ai_split_bubbles', Boolean(val))"
      />
    </VCol>

    <template v-if="isZaloPersonal">
      <VCol cols="12">
        <VDivider class="my-1" />
      </VCol>

      <VCol cols="12">
        <VSwitch
          :model-value="Boolean(form.is_executive_channel)"
          label="Kênh Điều hành Nội bộ (Chạy Center Agent 1-1 cho Chủ shop)"
          color="warning"
          hint="Chỉ bật cho nick Zalo phụ làm Trợ lý riêng cho Sếp (KHÔNG bật trên kênh bán hàng có khách ngoài)."
          persistent-hint
          @update:model-value="val => updateField('is_executive_channel', Boolean(val))"
        />
      </VCol>

      <template v-if="form.is_executive_channel">
        <VCol cols="12">
          <VAlert
            type="warning"
            variant="tonal"
            density="compact"
          >
            Kênh này sẽ điều phối toàn bộ tin nhắn hợp lệ sang <strong>Center Agent (<code>studio.central_assistant</code>)</strong> và <strong>im lặng 100%</strong> với mọi UID không nằm trong danh sách <code>owner_zalo_uids</code> (cấu hình ở tab <strong>Nhóm &amp; Zalo</strong>).
          </VAlert>
        </VCol>

        <VCol cols="12">
          <AppSelect
            :model-value="form.executive_admin_user_id"
            label="Tài khoản Admin đại diện quyền truy vấn dữ liệu"
            :items="adminUserItems"
            item-title="title"
            item-value="value"
            clearable
            hint="Center Agent sẽ dùng quyền Spatie (đơn hàng, hộp thư, tác vụ...) của Admin được chọn khi kiểm tra dữ liệu cho Chủ shop."
            persistent-hint
            :error-messages="formErrors['settings_json.executive_admin_user_id']"
            @update:model-value="val => updateField('executive_admin_user_id', val)"
          />
        </VCol>
      </template>
    </template>
  </VRow>
</template>
