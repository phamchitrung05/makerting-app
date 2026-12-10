<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab cấu hình câu mở đầu & tình huống đặc biệt cho AI
  tư vấn OmniInbox (`first_reply_greeting`, `special_case_scenarios`).
  =====================================================================

  Cho phép quản trị viên thiết lập:
  1. Câu chào mẫu cho lượt phản hồi đầu tiên (AI tự diễn đạt linh hoạt
  theo WritingStyle hiện hành, hỗ trợ biến `{channel_name}`).
  2. Danh sách các tình huống đặc biệt kèm điều kiện nhận biết và câu mẫu /
  hướng dẫn phản hồi để AI áp dụng đúng ngữ cảnh.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - updateGreeting(val): phát `update:firstReplyGreeting`.
  - addScenario() / removeScenario(index) / updateScenarioField(idx, key, val):
  cập nhật mảng `specialCaseScenarios` theo luồng Props Down / Events Up.
  - seedSampleScenarios(): nạp nhanh 2 kịch bản mẫu phổ biến nếu danh sách trống.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `firstReplyGreeting`, `specialCaseScenarios`, `errors`, `loading`.
  - OUTPUT: emit `update:firstReplyGreeting`, `update:specialCaseScenarios`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
const props = defineProps({
  firstReplyGreeting: {
    type: String,
    default: '',
  },
  specialCaseScenarios: {
    type: Array,
    default: () => [],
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
  'update:firstReplyGreeting',
  'update:specialCaseScenarios',
])

function updateGreeting(value) {
  emit('update:firstReplyGreeting', value || '')
}

function addScenario() {
  const next = [
    ...(props.specialCaseScenarios || []),
    {
      title: '',
      condition: '',
      guidance: '',
      is_active: true,
    },
  ]

  emit('update:specialCaseScenarios', next)
}

function removeScenario(index) {
  const next = (props.specialCaseScenarios || []).filter((_, idx) => idx !== index)

  emit('update:specialCaseScenarios', next)
}

function updateScenarioField(index, field, value) {
  const next = (props.specialCaseScenarios || []).map((item, idx) => (
    idx === index
      ? { ...item, [field]: value }
      : item
  ))

  emit('update:specialCaseScenarios', next)
}

function seedSampleScenarios() {
  const next = [
    ...(props.specialCaseScenarios || []),
    {
      title: 'Khách cần in gấp / lấy trong ngày',
      condition: 'Khi khách hỏi có nhận in nhanh, giao hỏa tốc hoặc cần hàng trong 24–48 giờ',
      guidance: 'Xác nhận bên mình có hỗ trợ in nhanh tùy số lượng & quy cách, xin thêm kích thước + số lượng + giờ nhận mong muốn để kiểm tra lịch máy và báo phụ phí nhanh chính xác.',
      is_active: true,
    },
    {
      title: 'Khách gửi ảnh mẫu bị mờ hoặc chưa rõ quy cách',
      condition: 'Khi khách gửi hình chụp màn hình / ảnh mờ hoặc chưa nói chất liệu, kích thước',
      guidance: 'Cảm ơn khách đã gửi mẫu, khéo léo xin thêm kích thước (Dài x Rộng x Cao) hoặc file thiết kế gốc (AI/PDF/CDR nếu có) để đội thiết kế lên phương án sắc nét nhất.',
      is_active: true,
    },
  ]

  emit('update:specialCaseScenarios', next)
}

function scenarioError(index, field) {
  return props.errors?.[`special_case_scenarios.${index}.${field}`]
}
</script>

<template>
  <div class="d-flex flex-column gap-6">
    <!-- Khối 1: Lời chào mở đầu cho lượt phản hồi đầu tiên -->
    <VCard
      title="Câu mở đầu khi khách nhắn lần đầu"
      subtitle="AI dùng câu mẫu này làm gợi ý mở đầu cho lượt trả lời ĐẦU TIÊN và tự điều chỉnh lại xưng hô cho khớp với WritingStyle."
      :loading="loading"
    >
      <VCardText>
        <AppTextarea
          :model-value="firstReplyGreeting || ''"
          label="Lời chào mẫu cho phản hồi đầu tiên"
          placeholder="Ví dụ: Xin chào bạn, mình là trợ lý tư vấn của {channel_name}, mình có thể giúp gì cho bạn?"
          persistent-placeholder
          rows="2"
          auto-grow
          :error-messages="errors.first_reply_greeting"
          hint="Chỉ kích hoạt khi hội thoại chưa từng có tin nhắn đi (AI/Nhân viên) trước đó; từ tin thứ 2 trở đi AI tự bỏ qua. Hỗ trợ `{channel_name}` tự lấy tên Fanpage/Zalo OA. Để trống nếu không muốn dùng."
          persistent-hint
          @update:model-value="updateGreeting"
        />
      </VCardText>
    </VCard>

    <!-- Khối 2: Danh sách tình huống & câu mô tả đặc thù -->
    <VCard
      title="Các trường hợp đặc biệt cho AI tư vấn"
      subtitle="Định nghĩa trước điều kiện nhận biết và câu mẫu / hướng dẫn phản hồi để AI xử lý chuẩn theo ngữ cảnh."
      :loading="loading"
    >
      <template #append>
        <div class="d-flex align-center gap-2 flex-wrap">
          <VBtn
            v-if="specialCaseScenarios.length === 0"
            size="small"
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-sparkles"
            @click="seedSampleScenarios"
          >
            Nạp gợi ý mẫu
          </VBtn>
          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-plus"
            :disabled="specialCaseScenarios.length >= 20"
            @click="addScenario"
          >
            Thêm tình huống
          </VBtn>
        </div>
      </template>

      <VCardText>
        <VAlert
          v-if="errors.special_case_scenarios"
          type="error"
          variant="tonal"
          class="mb-4"
        >
          {{ errors.special_case_scenarios }}
        </VAlert>

        <div
          v-if="specialCaseScenarios.length === 0"
          class="text-center py-6 border rounded border-dashed text-body-2 text-medium-emphasis"
        >
          Chưa có trường hợp đặc biệt nào. Nhấn <strong>Thêm tình huống</strong> hoặc <strong>Nạp gợi ý mẫu</strong> để thiết lập hướng dẫn riêng cho AI.
        </div>

        <div
          v-else
          class="d-flex flex-column gap-4"
        >
          <VCard
            v-for="(item, index) in specialCaseScenarios"
            :key="index"
            variant="outlined"
            class="pa-4"
          >
            <div class="d-flex align-center justify-space-between gap-3 mb-3 flex-wrap">
              <div class="text-subtitle-2 font-weight-medium text-high-emphasis">
                Tình huống #{{ index + 1 }}
              </div>

              <div class="d-flex align-center gap-3">
                <VSwitch
                  :model-value="item.is_active !== false"
                  label="Đang bật"
                  color="success"
                  density="compact"
                  hide-details
                  @update:model-value="val => updateScenarioField(index, 'is_active', Boolean(val))"
                />
                <IconBtn
                  size="small"
                  color="error"
                  aria-label="Xóa tình huống"
                  @click="removeScenario(index)"
                >
                  <VIcon
                    icon="tabler-trash"
                    size="18"
                  />
                </IconBtn>
              </div>
            </div>

            <VRow>
              <VCol
                cols="12"
                md="5"
              >
                <AppTextField
                  :model-value="item.title || ''"
                  label="Tên tình huống *"
                  placeholder="VD: Khách hỏi in nhanh lấy trong ngày"
                  :error-messages="scenarioError(index, 'title')"
                  @update:model-value="val => updateScenarioField(index, 'title', val || '')"
                />
              </VCol>

              <VCol
                cols="12"
                md="7"
              >
                <AppTextField
                  :model-value="item.condition || ''"
                  label="Khi nào áp dụng (điều kiện nhận biết)"
                  placeholder="VD: Khi khách nhắc cần gấp, giao hỏa tốc, lấy trong ngày"
                  :error-messages="scenarioError(index, 'condition')"
                  @update:model-value="val => updateScenarioField(index, 'condition', val || '')"
                />
              </VCol>

              <VCol cols="12">
                <AppTextarea
                  :model-value="item.guidance || ''"
                  label="Câu mẫu / Hướng dẫn AI trả lời *"
                  placeholder="Mô tả cách trả lời hoặc câu mẫu để AI diễn đạt lại theo văn phong hiện tại..."
                  rows="2"
                  auto-grow
                  :error-messages="scenarioError(index, 'guidance')"
                  @update:model-value="val => updateScenarioField(index, 'guidance', val || '')"
                />
              </VCol>
            </VRow>
          </VCard>
        </div>
      </VCardText>
    </VCard>
  </div>
</template>
