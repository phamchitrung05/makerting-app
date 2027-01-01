<!--
  =====================================================================
  CHỨC NĂNG FILE: Cấu hình Trigger; cổng lọc mặc định bật AI nếu chưa được cấu hình.
  CÁC HÀM/METHOD TRONG FILE: updateTriggerBuyingKeywords.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: props dữ liệu cấu hình và catalog.
  - OUTPUT: Form tiếng Việt; sự kiện patch / điều phối tương ứng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import AiWorkflowScheduleTriggerEditor from './AiWorkflowScheduleTriggerEditor.vue'

const props = defineProps({
  data: { type: Object, required: true },
  nodeId: { type: String, required: true },
  triggerOptions: { type: Array, default: () => [] },
  hasAgentStep: { type: Boolean, default: false },
})

const emit = defineEmits(['patch', 'patchWorkflow'])

defineOptions({ name: 'AiWorkflowTriggerEditor' })

const triggerEntryModeOptions = [
  { title: 'Mọi tin nhắn mới (always)', value: 'always' },
  { title: 'Chỉ khi có tín hiệu mua / đặt hàng (buying_signal)', value: 'buying_signal' },
]

/** INPUT: rawText. OUTPUT: cập nhật cấu hình qua sự kiện; không sửa props. */
function updateTriggerBuyingKeywords(rawText) {
  const list = String(rawText || '')
    .split(/[,;\n]+/)
    .map(s => s.trim())
    .filter(Boolean)

  emit('patch', { buying_keywords: list })
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <AppSelect
      :model-value="props.data?.trigger_type || 'inbox_message'"
      label="Nguồn kích hoạt quy trình *"
      :items="triggerOptions"
      item-title="label"
      item-value="value"
      density="compact"
      @update:model-value="val => emit('patchWorkflow', { trigger_type: val })"
    />

    <template v-if="(props.data?.trigger_type || 'inbox_message') === 'inbox_message'">
      <AppSelect
        :model-value="props.data?.entry_mode || 'always'"
        label="Cổng lọc tín hiệu đầu vào (Entry Guard)"
        :items="triggerEntryModeOptions"
        item-title="title"
        item-value="value"
        density="compact"
        hint="Chọn Tín hiệu mua để câu chào xã giao ('Alo em') được Agent kênh tự trả lời tự do, chưa ép mở quy trình."
        persistent-hint
        @update:model-value="val => emit('patch', { entry_mode: val || 'always' })"
      />

      <div
        v-if="props.data?.entry_mode === 'buying_signal'"
        class="pa-3 border rounded-lg d-flex flex-column gap-3"
      >
        <AppTextField
          :model-value="Array.isArray(props.data?.buying_keywords) ? props.data.buying_keywords.join(', ') : ''"
          label="Từ khóa tín hiệu mở quy trình (tùy chọn)"
          placeholder="báo giá, in tem, decal, ly nhựa, thiết kế..."
          hint="Để trống = tự dùng bộ từ khóa bán hàng/in ấn mặc định (0 token)."
          persistent-hint
          density="compact"
          @update:model-value="updateTriggerBuyingKeywords"
        />

        <VSwitch
          :model-value="props.data?.allow_attachment_entry !== false"
          label="Khách gửi ảnh mẫu tự động mở quy trình (0 token)"
          color="info"
          density="compact"
          hide-details
          @update:model-value="val => emit('patch', { allow_attachment_entry: Boolean(val) })"
        />

        <VSwitch
          :model-value="props.data?.ai_entry_fallback ?? true"
          label="Dùng AI phân loại nhẹ cho câu dài mơ hồ"
          color="primary"
          density="compact"
          hide-details
          @update:model-value="val => emit('patch', { ai_entry_fallback: Boolean(val) })"
        />

        <AppTextarea
          v-if="props.data?.ai_entry_fallback ?? true"
          :model-value="props.data?.entry_instruction || ''"
          label="Hướng dẫn lọc tín hiệu bổ sung cho AI"
          rows="2"
          auto-grow
          density="compact"
          @update:model-value="val => emit('patch', { entry_instruction: val })"
        />
      </div>
    </template>

    <AiWorkflowScheduleTriggerEditor
      v-if="props.data?.trigger_type === 'schedule_cron'"
      :key="props.nodeId"
      :data="props.data"
      :has-agent-step="props.hasAgentStep"
      @patch="val => emit('patch', val)"
    />

    <p
      v-else
      class="text-caption text-medium-emphasis mb-0"
    >
      Node Trigger tự nạp tin nhắn khách hàng vào <code>message</code>, thông tin liên hệ vào <code>contact</code> và khởi tạo bộ nhớ <code>slots</code>.
    </p>
  </div>
</template>
