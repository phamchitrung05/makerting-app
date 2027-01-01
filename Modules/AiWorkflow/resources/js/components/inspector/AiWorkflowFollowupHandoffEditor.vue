<!--
  =====================================================================
  CHỨC NĂNG FILE: Cấu hình nhắc khách và chuyển giao / chờ duyệt.
  CÁC HÀM/METHOD TRONG FILE: Không có hàm; phát patch từ trường nhập.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: props dữ liệu cấu hình và catalog.
  - OUTPUT: Form tiếng Việt; sự kiện patch / điều phối tương ứng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */


const props = defineProps({
  data: { type: Object, required: true },
  type: { type: String, required: true },
})

const emit = defineEmits(['patch'])

defineOptions({ name: 'AiWorkflowFollowupHandoffEditor' })
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <!-- Node 7: Followup Wait -->
    <template v-if="props.type === 'followup_wait'">
      <VRow dense>
        <VCol cols="6">
          <AppTextField
            :model-value="props.data?.max_reminders ?? 1"
            type="number"
            min="1"
            max="5"
            label="Số lần nhắc tối đa *"
            density="compact"
            @update:model-value="val => emit('patch', { max_reminders: Math.max(1, Math.min(5, Number(val || 1))) })"
          />
        </VCol>

        <VCol cols="6">
          <AppTextField
            :model-value="Math.max(1, Math.round(Number(props.data?.next_timeout_seconds ?? 7200) / 60))"
            type="number"
            min="1"
            label="Chờ lần kế (phút)"
            density="compact"
            @update:model-value="val => emit('patch', { next_timeout_seconds: Math.max(60, Number(val || 120) * 60) })"
          />
        </VCol>
      </VRow>

      <AppSelect
        :model-value="props.data?.delivery_mode || 'auto_send'"
        label="Chế độ gửi lời nhắc"
        :items="[
          { title: 'Gửi tự động ra khung chat', value: 'auto_send' },
          { title: 'Lưu bản nháp chờ chủ shop duyệt', value: 'draft_for_approval' },
        ]"
        item-title="title"
        item-value="value"
        density="compact"
        @update:model-value="val => emit('patch', { delivery_mode: val })"
      />

      <VSwitch
        :model-value="Boolean(props.data?.use_llm)"
        label="Dùng AI biến tấu câu nhắc theo Hồ sơ Văn phong"
        color="success"
        density="compact"
        hide-details
        @update:model-value="val => emit('patch', { use_llm: Boolean(val) })"
      />

      <AppTextarea
        :model-value="props.data?.message_template || ''"
        label="Mẫu tin nhắc khách (hỗ trợ {{ missing_slots_text }})"
        rows="3"
        auto-grow
        density="compact"
        @update:model-value="val => emit('patch', { message_template: val })"
      />
    </template>

    <!-- Node 8: Handoff / Escalate -->
    <template v-else-if="props.type === 'handoff_escalate'">
      <AppSelect
        :model-value="props.data?.mode || 'escalate'"
        label="Chế độ chuyển giao"
        :items="[
          { title: 'Chuyển nhân viên xử lý (Kết thúc nhánh)', value: 'escalate' },
          { title: 'Cổng xin duyệt Chủ shop (Approval Gate)', value: 'approval' },
        ]"
        item-title="title"
        item-value="value"
        density="compact"
        @update:model-value="val => emit('patch', { mode: val })"
      />

      <template v-if="props.data?.mode === 'approval'">
        <AppTextarea
          :model-value="props.data?.approval_message || ''"
          label="Nội dung trình duyệt gửi Phòng Báo Cáo"
          rows="3"
          auto-grow
          density="compact"
          @update:model-value="val => emit('patch', { approval_message: val })"
        />
      </template>

      <template v-else>
        <AppTextField
          :model-value="props.data?.reason || ''"
          label="Lý do chuyển nhân viên"
          density="compact"
          @update:model-value="val => emit('patch', { reason: val })"
        />

        <AppTextarea
          :model-value="props.data?.reply_text || ''"
          label="Tin nhắn trấn an gửi khách (tùy chọn)"
          rows="3"
          auto-grow
          density="compact"
          @update:model-value="val => emit('patch', { reply_text: val })"
        />
      </template>
    </template>
  </div>
</template>
