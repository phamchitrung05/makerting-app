<!--
  =====================================================================
  CHỨC NĂNG FILE: Form cấu hình Trợ lý AI Nhóm 3 bên & chat 1-1
  dành riêng cho nền tảng Zalo Cá nhân (`zalo_personal`).
  =====================================================================

  Quản lý các khóa trong `settings_json` khớp 100% với `OmniInboxConfigService`
  và `ZaloPersonalWebhookParser` phía Backend:
  - `group_enabled`, `allow_direct_1on1`
  - `group_reply_mode` (`away_auto` | `mention_only` | `after_hours`)
  - `group_grace_seconds` (5..300s), `owner_pause_minutes` (1..1440 phút)
  - `owner_zalo_uids`, `mention_keywords`, `after_hours_window`

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `modelValue` (Object cấu hình Zalo Cá nhân).
  - OUTPUT: Emit `update:modelValue` khi bất kỳ trường nào thay đổi.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'

const props = defineProps({
  modelValue: {
    type: Object,
    required: true,
  },
})

const emit = defineEmits(['update:modelValue'])

const groupReplyModeItems = [
  { title: 'Trực thay khi Chủ shop bận (tự đáp sau thời gian chờ)', value: 'away_auto' },
  { title: 'Chỉ trả lời khi được @Tag từ khóa trong nhóm', value: 'mention_only' },
  { title: 'Chỉ trả lời ngoài giờ hành chính', value: 'after_hours' },
]

const groupTagCustomerModeItems = [
  { title: 'Chỉ @tag lại khi khách vừa @tag AI (Mặc định)', value: 'when_mentioned' },
  { title: 'Luôn @tag lại khách đang hỏi khi AI trả lời', value: 'always' },
  { title: 'Không tự @tag lại khách', value: 'off' },
]

const isMentionOnly = computed(() => props.modelValue?.group_reply_mode === 'mention_only')
const isAfterHours = computed(() => props.modelValue?.group_reply_mode === 'after_hours')

/**
 * CHỨC NĂNG: Cập nhật một khóa cấu hình bất biến và phát sự kiện `update:modelValue`.
 * INPUT: key (string), value (any). OUTPUT: void.
 */
function updateField(key, value) {
  emit('update:modelValue', {
    ...props.modelValue,
    [key]: value,
  })
}
</script>

<template>
  <div class="mb-4">
    <div class="text-subtitle-1 font-weight-medium mb-3">
      Cấu hình Trợ lý AI Nhóm 3 bên &amp; Chat 1-1
    </div>

    <VRow>
      <VCol
        cols="12"
        md="6"
      >
        <VSwitch
          :model-value="Boolean(modelValue.group_enabled)"
          label="Bật Trợ lý AI trong Nhóm 3 bên"
          color="primary"
          hide-details
          @update:model-value="val => updateField('group_enabled', Boolean(val))"
        />
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <VSwitch
          :model-value="Boolean(modelValue.allow_direct_1on1)"
          label="Cho phép AI trả lời tin nhắn 1-1 trực tiếp"
          color="primary"
          hide-details
          @update:model-value="val => updateField('allow_direct_1on1', Boolean(val))"
        />
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <AppSelect
          :model-value="modelValue.group_reply_mode || 'away_auto'"
          label="Chế độ phản hồi trong Nhóm 3 bên"
          :items="groupReplyModeItems"
          item-title="title"
          item-value="value"
          @update:model-value="val => updateField('group_reply_mode', val)"
        />
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <AppSelect
          :model-value="modelValue.group_tag_customer_mode || 'when_mentioned'"
          label="Tự @Tag lại khách khi AI trả lời nhóm"
          :items="groupTagCustomerModeItems"
          item-title="title"
          item-value="value"
          @update:model-value="val => updateField('group_tag_customer_mode', val)"
        />
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <AppTextField
          :model-value="modelValue.group_grace_seconds ?? 35"
          label="Thời gian chờ Chủ shop trước khi AI đáp (giây)"
          type="number"
          min="5"
          max="300"
          hint="Mặc định 35s. Nếu Chủ shop nhắn trong khoảng này, AI tự nhường lời."
          persistent-hint
          @update:model-value="val => updateField('group_grace_seconds', Number(val))"
        />
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <AppTextField
          :model-value="modelValue.owner_pause_minutes ?? 20"
          label="Tạm ngưng AI khi Chủ shop nhắn nhóm (phút)"
          type="number"
          min="1"
          max="1440"
          hint="Mặc định 20 phút. Trong lúc ngưng, AI vẫn chạy ngầm cập nhật CRM & tóm tắt."
          persistent-hint
          @update:model-value="val => updateField('owner_pause_minutes', Number(val))"
        />
      </VCol>

      <VCol cols="12">
        <AppTextarea
          :model-value="modelValue.owner_zalo_uids_text || ''"
          label="UID Zalo Chủ shop &amp; Nhân viên nội bộ"
          placeholder="Ví dụ: 293847561029, 882716251011 (ngăn cách bằng dấu phẩy hoặc xuống dòng)"
          rows="2"
          hint="Hệ thống đối chiếu sender_uid với danh sách này để biết ai là Chủ shop khi nhắn vào nhóm."
          persistent-hint
          @update:model-value="val => updateField('owner_zalo_uids_text', val)"
        />
      </VCol>

      <VCol
        v-if="isMentionOnly"
        cols="12"
      >
        <AppTextField
          :model-value="modelValue.mention_keywords_text || ''"
          label="Từ khóa kích hoạt trong nhóm (@Tag)"
          placeholder="@Trợ lý, @AI"
          hint="Ngăn cách bằng dấu phẩy. AI chỉ trả lời khi tin nhắn khách chứa từ khóa này."
          persistent-hint
          @update:model-value="val => updateField('mention_keywords_text', val)"
        />
      </VCol>

      <template v-if="isAfterHours">
        <VCol
          cols="12"
          md="6"
        >
          <AppTextField
            :model-value="modelValue.after_hours_start || '21:00'"
            label="Giờ bắt đầu trực thay (HH:mm)"
            placeholder="21:00"
            @update:model-value="val => updateField('after_hours_start', val)"
          />
        </VCol>

        <VCol
          cols="12"
          md="6"
        >
          <AppTextField
            :model-value="modelValue.after_hours_end || '08:00'"
            label="Giờ kết thúc trực thay (HH:mm)"
            placeholder="08:00"
            @update:model-value="val => updateField('after_hours_end', val)"
          />
        </VCol>
      </template>
    </VRow>
  </div>
</template>
