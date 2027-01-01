<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối cấu hình chi tiết cho Node `collect_brief`
  (`AiWorkflowCollectBriefEditor.vue`).
  =====================================================================
  Quản lý danh sách các trường thông số cần thu thập (`slots`: key, label,
  type, required, hint), Hồ sơ văn phong (`WritingProfile`), số câu hỏi tối đa
  mỗi lượt và thời gian chờ `timeout_seconds`.
  CÁC HÀM/METHOD TRONG FILE: updateField, updateSlot, addSlot, moveSlot, removeSlot;
  computed slots và timeoutMinutes.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): cấu hình, hồ sơ văn phong → patch.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import { slugifyWorkflowCode } from '../../utils/aiWorkflowMeta'

const props = defineProps({
  data: { type: Object, required: true },
  writingProfiles: { type: Array, default: () => [] },
})

const emit = defineEmits(['patch'])

defineOptions({ name: 'AiWorkflowCollectBriefEditor' })

const slots = computed(() => (Array.isArray(props.data?.slots) ? props.data.slots : []))

const slotTypeOptions = [
  { title: 'Văn bản (string)', value: 'string' },
  { title: 'Số lượng / Số (number)', value: 'number' },
  { title: 'Số điện thoại VN (phone)', value: 'phone' },
  { title: 'Danh sách chọn (enum)', value: 'enum' },
  { title: 'Đúng / Sai (boolean)', value: 'boolean' },
]

const timeoutMinutes = computed(() => {
  const sec = Number(props.data?.timeout_seconds ?? 7200)

  return Math.max(1, Math.round(sec / 60))
})

/** INPUT: khóa và giá trị. OUTPUT: emit patch, không sửa props. */
function updateField(key, value) {
  emit('patch', { [key]: value })
}

/** INPUT: vị trí, trường, giá trị. OUTPUT: patch thông số, giữ số 0 và chuẩn hóa giá trị trống. */
function updateSlot(index, field, value) {
  const next = slots.value.map((item, idx) => {
    if (idx !== index)
      return { ...item }

    const copy = { ...item, [field]: value }
    if (field === 'key')
      copy.key = slugifyWorkflowCode(value)

    if (field === 'enum') {
      copy.enum = String(value || '')
        .split(/[,;\n]+/)
        .map(s => s.trim())
        .filter(Boolean)
    }

    if (field === 'min_value' || field === 'max_value') {
      const clean = String(value ?? '').trim()

      copy[field] = clean === '' ? null : Number(clean)
    }

    return copy
  })

  emit('patch', { slots: next })
}

/** INPUT: danh sách hiện tại. OUTPUT: patch thêm thông số bắt buộc mặc định. */
function addSlot() {
  const nextIdx = slots.value.length + 1

  const next = [
    ...slots.value.map(item => ({ ...item })),
    {
      key: `slot_${nextIdx}`,
      label: `Thông số ${nextIdx}`,
      type: 'string',
      required: true,
      min_value: null,
      max_value: null,
      enum: [],
      require_explicit_confirm: false,
      hint: '',
    },
  ]

  emit('patch', { slots: next })
}

/** INPUT: vị trí và độ dịch. OUTPUT: patch thứ tự; bỏ qua vị trí ngoài danh sách. */
function moveSlot(index, delta) {
  const target = index + delta
  if (target < 0 || target >= slots.value.length)
    return

  const next = slots.value.map(item => ({ ...item }))
  const temp = next[index]

  next[index] = next[target]
  next[target] = temp
  emit('patch', { slots: next })
}

/** INPUT: vị trí thông số. OUTPUT: patch danh sách còn lại. */
function removeSlot(index) {
  const next = slots.value.filter((_, idx) => idx !== index)

  emit('patch', { slots: next })
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <div class="d-flex align-center justify-space-between">
      <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">
        Danh sách thông số cần thu thập ({{ slots.length }})
      </span>

      <VBtn
        size="x-small"
        color="primary"
        variant="tonal"
        prepend-icon="tabler-plus"
        @click="addSlot"
      >
        Thêm trường
      </VBtn>
    </div>

    <div
      v-if="slots.length === 0"
      class="pa-3 border rounded-lg text-caption text-error text-center"
    >
      Cần ít nhất 1 thông số để Node hoạt động khi xuất bản.
    </div>

    <div
      v-for="(slot, idx) in slots"
      :key="idx"
      class="pa-3 border rounded-lg d-flex flex-column gap-2"
    >
      <div class="d-flex align-center justify-space-between gap-2">
        <span class="text-caption font-weight-bold text-primary">
          #{{ idx + 1 }} • <code>slots.{{ slot.key || '...' }}</code>
        </span>

        <div class="d-flex align-center gap-1">
          <VBtn
            icon="tabler-chevron-left"
            size="x-small"
            variant="text"
            color="secondary"
            title="Đưa lên trên"
            :disabled="idx === 0"
            @click="moveSlot(idx, -1)"
          />
          <VBtn
            icon="tabler-chevron-right"
            size="x-small"
            variant="text"
            color="secondary"
            title="Đưa xuống dưới"
            :disabled="idx === slots.length - 1"
            @click="moveSlot(idx, 1)"
          />
          <VBtn
            icon="tabler-trash"
            size="x-small"
            variant="text"
            color="error"
            title="Xóa trường này"
            @click="removeSlot(idx)"
          />
        </div>
      </div>

      <VRow dense>
        <VCol cols="6">
          <AppTextField
            :model-value="slot.key"
            label="Mã biến (key) *"
            placeholder="size, qty..."
            density="compact"
            @update:model-value="val => updateSlot(idx, 'key', val)"
          />
        </VCol>

        <VCol cols="6">
          <AppSelect
            :model-value="slot.type || 'string'"
            label="Kiểu dữ liệu"
            :items="slotTypeOptions"
            item-title="title"
            item-value="value"
            density="compact"
            @update:model-value="val => updateSlot(idx, 'type', val)"
          />
        </VCol>

        <VCol cols="12">
          <AppTextField
            :model-value="slot.label"
            label="Tên hiển thị / Ý nghĩa *"
            placeholder="Ví dụ: Kích thước & hình dáng tem"
            density="compact"
            @update:model-value="val => updateSlot(idx, 'label', val)"
          />
        </VCol>

        <VCol
          v-if="slot.type === 'number' || slot.type === 'integer'"
          cols="6"
        >
          <AppTextField
            :model-value="slot.min_value ?? ''"
            type="number"
            label="Giá trị tối thiểu (min)"
            placeholder="vd: 100"
            density="compact"
            @update:model-value="val => updateSlot(idx, 'min_value', val)"
          />
        </VCol>

        <VCol
          v-if="slot.type === 'number' || slot.type === 'integer'"
          cols="6"
        >
          <AppTextField
            :model-value="slot.max_value ?? ''"
            type="number"
            label="Giá trị tối đa (max)"
            placeholder="Không giới hạn"
            density="compact"
            @update:model-value="val => updateSlot(idx, 'max_value', val)"
          />
        </VCol>

        <VCol
          v-if="slot.type === 'enum'"
          cols="12"
        >
          <AppTextField
            :model-value="Array.isArray(slot.enum) ? slot.enum.join(', ') : ''"
            label="Danh sách giá trị hợp lệ (cách bằng dấu phẩy)"
            placeholder="Tròn, Vuông, Chữ nhật"
            density="compact"
            @update:model-value="val => updateSlot(idx, 'enum', val)"
          />
        </VCol>

        <VCol cols="12">
          <AppTextField
            :model-value="slot.hint"
            label="Gợi ý cho AI khi hỏi khách"
            placeholder="Ví dụ: Tròn 4cm, 5cm hay chữ nhật?"
            density="compact"
            @update:model-value="val => updateSlot(idx, 'hint', val)"
          />
        </VCol>
      </VRow>

      <VSwitch
        :model-value="slot.required !== false"
        label="Bắt buộc đủ mới mở cổng Đủ thông tin"
        color="warning"
        density="compact"
        hide-details
        @update:model-value="val => updateSlot(idx, 'required', Boolean(val))"
      />

      <VSwitch
        :model-value="Boolean(slot.require_explicit_confirm)"
        label="Hỏi xác nhận lại nếu mới suy đoán từ ảnh (inferred)"
        color="info"
        density="compact"
        hide-details
        @update:model-value="val => updateSlot(idx, 'require_explicit_confirm', Boolean(val))"
      />
    </div>

    <VDivider />

    <VRow dense>
      <VCol cols="6">
        <AppTextField
          :model-value="props.data?.max_questions_per_turn ?? 2"
          type="number"
          min="1"
          max="5"
          label="Tối đa câu hỏi / lượt"
          density="compact"
          @update:model-value="val => updateField('max_questions_per_turn', Math.max(1, Math.min(5, Number(val || 2))))"
        />
      </VCol>

      <VCol cols="6">
        <AppTextField
          :model-value="timeoutMinutes"
          type="number"
          min="1"
          label="Hẹn giờ chờ (phút)"
          density="compact"
          @update:model-value="val => updateField('timeout_seconds', Math.max(60, Number(val || 120) * 60))"
        />
      </VCol>
    </VRow>

    <AppSelect
      :model-value="props.data?.writing_profile_id ?? null"
      label="Hồ sơ Văn phong (WritingProfile)"
      placeholder="Mặc định kế thừa từ kênh / Agent"
      :items="props.writingProfiles"
      item-title="name"
      item-value="id"
      clearable
      density="compact"
      @update:model-value="val => updateField('writing_profile_id', val ? Number(val) : null)"
    />

    <VSwitch
      :model-value="props.data?.inherit_channel_persona !== false"
      label="Kế thừa tính cách, tên xưng hô & ngữ cảnh của Agent kênh"
      color="primary"
      density="compact"
      hide-details
      @update:model-value="val => updateField('inherit_channel_persona', Boolean(val))"
    />

    <VSwitch
      :model-value="props.data?.answer_side_questions !== false"
      label="Tự tra Kho Tri thức giải đáp ngắn khi khách hỏi ngược"
      color="info"
      density="compact"
      hide-details
      @update:model-value="val => updateField('answer_side_questions', Boolean(val))"
    />

    <AppTextarea
      :model-value="props.data?.instruction || ''"
      label="Hướng dẫn giọng hỏi ngữ cảnh"
      placeholder="Hướng dẫn AI cách hỏi gộp tự nhiên..."
      rows="3"
      auto-grow
      density="compact"
      @update:model-value="val => updateField('instruction', val)"
    />
  </div>
</template>
