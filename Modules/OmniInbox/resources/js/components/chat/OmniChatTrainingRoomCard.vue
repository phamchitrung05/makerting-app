<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối cấu hình "Phòng Train AI" bên trong tab Thông tin
  (`OmniChatTrainingRoomCard.vue`), tách khỏi `OmniChatContextInfoTab.vue`.
  =====================================================================

  Hiển thị công tắc bật/tắt Phòng Train AI, công tắc tự động duyệt bài
  học từ Chủ shop và bảng lệnh nhanh (`/ok`, `/qa`, `/guide`, `/rule`, ...).

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : `conversation` (Object chứa `isTraining`, `autoApproveOwnerTraining`).
  - OUTPUT: Emit `updateTraining` ({ isTraining } | { autoApproveOwnerTraining }).
  =====================================================================
-->
<script setup>
defineProps({
  conversation: {
    type: Object,
    required: true,
  },
})

const emit = defineEmits(['updateTraining'])

const TRAINING_COMMAND_HINTS = [
  { cmd: '@tag AI / Reply tin AI', desc: 'Hỏi thử cách tư vấn hoặc góp ý sửa trực tiếp bằng ngôn ngữ tự nhiên' },
  { cmd: '/ok · /huy', desc: 'Duyệt & lưu bản nháp vừa dạy / Hủy bản nháp chờ duyệt' },
  { cmd: '/qa [@domain] <nội dung>', desc: 'Dạy nhanh cặp Hỏi–Đáp (đọc 10 tin trên)' },
  { cmd: '/guide [@domain] <quy chuẩn>', desc: 'Dạy quy chuẩn kỹ thuật' },
  { cmd: '/rule [@domain] <quy tắc>', desc: 'Dạy nguyên tắc hành vi bắt buộc' },
  { cmd: '/sua #<id> <mới>', desc: 'Sửa mục tri thức theo ID' },
  { cmd: '/xoa #<id>', desc: 'Tạm tắt mục tri thức theo ID' },
  { cmd: '/list [domain|từ khóa]', desc: 'Liệt kê tri thức gần đây' },
  { cmd: '/test [@tuvan|@thietke] <câu>', desc: 'Test Agent sau mốc /reset' },
  { cmd: '/reset · /help', desc: 'Xóa ngữ cảnh test / Xem hướng dẫn' },
]

function toggleTrainingRoom(val) {
  emit('updateTraining', { isTraining: Boolean(val) })
}

function toggleAutoApproveTraining(val) {
  emit('updateTraining', { autoApproveOwnerTraining: Boolean(val) })
}
</script>

<template>
  <div
    class="pa-3 rounded-lg border bg-var-theme-surface"
    :class="{ 'mt-4': !conversation.isTraining && !conversation.isExecutiveRoom }"
  >
    <div class="d-flex align-center justify-space-between gap-2">
      <div class="d-flex align-center gap-2">
        <VIcon
          icon="tabler-school"
          :color="conversation.isTraining ? 'primary' : 'secondary'"
          size="18"
        />
        <span class="text-body-2 font-weight-semibold text-high-emphasis">
          Phòng Train AI
        </span>
      </div>
      <VSwitch
        :model-value="Boolean(conversation.isTraining)"
        color="primary"
        density="compact"
        inset
        hide-details
        @update:model-value="toggleTrainingRoom"
      />
    </div>

    <div class="text-caption text-medium-emphasis mt-1">
      Khi bật: cô lập khỏi bộ đếm chưa đọc/cảnh báo, không ghi CRM, Bot im lặng khi chat thường và chỉ phản hồi khi <code>@tag</code>, Reply tin AI hoặc gõ lệnh <code>/</code> (như <code>/ok</code>).
    </div>

    <template v-if="conversation.isTraining">
      <VDivider class="my-2" />

      <div class="d-flex align-center justify-space-between gap-2 mb-2">
        <span class="text-caption font-weight-medium text-high-emphasis">
          Tự động duyệt bài học từ Chủ shop
        </span>
        <VSwitch
          :model-value="conversation.autoApproveOwnerTraining !== false"
          color="success"
          density="compact"
          inset
          hide-details
          @update:model-value="toggleAutoApproveTraining"
        />
      </div>

      <div class="text-caption font-weight-semibold text-medium-emphasis mb-1">
        Bảng lệnh nhanh (chỉ UID Chủ shop):
      </div>
      <div class="d-flex flex-column gap-1">
        <div
          v-for="item in TRAINING_COMMAND_HINTS"
          :key="item.cmd"
          class="text-caption d-flex flex-column"
        >
          <code class="text-primary font-weight-medium">{{ item.cmd }}</code>
          <span class="text-medium-emphasis">{{ item.desc }}</span>
        </div>
      </div>
    </template>
  </div>
</template>
