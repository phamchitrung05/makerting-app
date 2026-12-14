<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối cấu hình "Phòng Điều hành (Center Agent)" bên trong
  tab Thông tin (`OmniChatExecutiveRoomCard.vue`), tách khỏi
  `OmniChatContextInfoTab.vue`.
  =====================================================================

  Hiển thị công tắc bật/tắt Phòng Điều hành Trung tâm, tùy chọn chỉ trả
  lời khi `@tag Bot / Reply AI` trong nhóm và thẻ Trí nhớ cuốn chiếu
  (`OmniChatRollingSummaryCard`).

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : `conversation`, `rollingSummary`, `rollingSummaryRefreshing`.
  - OUTPUT: Emit `updateTraining` ({ isExecutiveRoom } | { executiveRequireMention }), `refreshRollingSummary`.
  =====================================================================
-->
<script setup>
import OmniChatRollingSummaryCard from './OmniChatRollingSummaryCard.vue'

defineProps({
  conversation: {
    type: Object,
    required: true,
  },
  rollingSummary: {
    type: Object,
    default: null,
  },
  rollingSummaryRefreshing: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['updateTraining', 'refreshRollingSummary'])

function toggleExecutiveRoom(val) {
  emit('updateTraining', { isExecutiveRoom: Boolean(val) })
}

function toggleExecutiveRequireMention(val) {
  emit('updateTraining', { executiveRequireMention: Boolean(val) })
}
</script>

<template>
  <div class="pa-3 rounded-lg border bg-var-theme-surface mt-3">
    <div class="d-flex align-center justify-space-between gap-2">
      <div class="d-flex align-center gap-2">
        <VIcon
          icon="tabler-shield-lock"
          :color="conversation.isExecutiveRoom ? 'warning' : 'secondary'"
          size="18"
        />
        <span class="text-body-2 font-weight-semibold text-high-emphasis">
          Phòng Điều hành (Center Agent)
        </span>
      </div>
      <VSwitch
        :model-value="Boolean(conversation.isExecutiveRoom)"
        color="warning"
        density="compact"
        inset
        hide-details
        @update:model-value="toggleExecutiveRoom"
      />
    </div>

    <div class="text-caption text-medium-emphasis mt-1">
      Khi bật: chỉ UID trong <code>owner_zalo_uids</code> mới gọi được Center Agent để hỏi doanh thu, công nợ, đơn trễ, xem các ô chat hoặc dặn luật vào <code>noi_bo_quan_ly</code> (gõ <code>/reset</code> để làm mới mạch).
    </div>

    <template v-if="conversation.isExecutiveRoom">
      <VDivider class="my-2" />

      <div
        v-if="conversation.isGroup"
        class="d-flex align-center justify-space-between gap-2"
      >
        <span class="text-caption font-weight-medium text-high-emphasis">
          Chỉ trả lời khi @tag Bot / Reply AI
        </span>
        <VSwitch
          :model-value="Boolean(conversation.executiveRequireMention)"
          color="warning"
          density="compact"
          inset
          hide-details
          @update:model-value="toggleExecutiveRequireMention"
        />
      </div>

      <OmniChatRollingSummaryCard
        v-if="!conversation.isTraining"
        :rolling-summary="rollingSummary"
        :refreshing="rollingSummaryRefreshing"
        class="mt-3"
        @refresh="emit('refreshRollingSummary')"
      />
    </template>
  </div>
</template>
