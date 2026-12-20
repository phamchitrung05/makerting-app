<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab cấu hình tự động phân loại & tải ảnh khách gửi về
  thư viện Media (`media_archive_enabled`, `media_archive_rules`).
  =====================================================================

  Khi bật tính năng này và có ít nhất 1 danh mục đang kích hoạt, hệ thống
  sẽ gắn danh sách mô tả đánh số 1..N vào prompt Vision hiện có (không tốn
  thêm lượt gọi LLM). Nếu Vision trả về `[SAVE_RULE: N]`, job nền sẽ tải
  ảnh từ CDN Zalo/Messenger về thư viện Media đúng thư mục & quyền hiển thị.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `mediaArchiveEnabled`, `mediaArchiveRules`, `errors`, `loading`.
  - OUTPUT: emit `update:mediaArchiveEnabled`, `update:mediaArchiveRules`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref } from 'vue'
import { mediaApi } from '@modules/Media/resources/js/services/mediaApi'

const props = defineProps({
  mediaArchiveEnabled: {
    type: Boolean,
    default: false,
  },
  mediaArchiveRules: {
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
  'update:mediaArchiveEnabled',
  'update:mediaArchiveRules',
])

defineOptions({ name: 'OmniInboxMediaArchiveTab' })

const visibilityItems = [
  { title: 'Riêng tư (Private — nội bộ, vd: bill CK)', value: 'private' },
  { title: 'Công khai (Public — logo, mẫu sản phẩm)', value: 'public' },
]

const mediaFolders = ref([])

async function fetchMediaFolders() {
  try {
    const res = await mediaApi.folders()
    const list = Array.isArray(res) ? res : (res?.folders || [])

    const names = list
      .map(item => (typeof item === 'string' ? item : item?.name))
      .filter(name => Boolean(name && name !== 'root'))

    mediaFolders.value = Array.from(new Set(names))
  } catch {
    // Bỏ qua nếu chưa có quyền xem Media hoặc ngoại tuyến.
  }
}

onMounted(() => {
  fetchMediaFolders()
})

const activeNumbers = computed(() => {
  let seq = 0

  return (props.mediaArchiveRules || []).map(item => {
    const active = item && item.is_active !== false && String(item.description || '').trim() !== ''
    if (!active)
      return null

    seq += 1

    return seq
  })
})

function updateEnabled(value) {
  emit('update:mediaArchiveEnabled', Boolean(value))
}

function addRule() {
  const next = [
    ...(props.mediaArchiveRules || []),
    {
      description: '',
      folder: 'omni-inbox/customer',
      visibility: 'public',
      is_active: true,
    },
  ]

  emit('update:mediaArchiveRules', next)
}

function removeRule(index) {
  const next = (props.mediaArchiveRules || []).filter((_, idx) => idx !== index)

  emit('update:mediaArchiveRules', next)
}

function updateRuleField(index, field, value) {
  const next = (props.mediaArchiveRules || []).map((item, idx) => (
    idx === index
      ? { ...item, [field]: value }
      : item
  ))

  emit('update:mediaArchiveRules', next)
}

function seedSampleRules() {
  const billFolder = mediaFolders.value.includes('Ảnh Bill') ? 'Ảnh Bill' : 'omni-inbox/bills'

  const next = [
    ...(props.mediaArchiveRules || []),
    {
      description: 'Ảnh bill / biên lai chuyển khoản ngân hàng báo giao dịch thành công',
      folder: billFolder,
      visibility: 'private',
      is_active: true,
    },
    {
      description: 'Ảnh logo thương hiệu, file mẫu hoặc ảnh sản phẩm khách gửi để tư vấn / in ấn',
      folder: 'omni-inbox/customer',
      visibility: 'public',
      is_active: true,
    },
  ]

  emit('update:mediaArchiveRules', next)
  if (!props.mediaArchiveEnabled)
    emit('update:mediaArchiveEnabled', true)
}

function ruleError(index, field) {
  return props.errors?.[`media_archive_rules.${index}.${field}`]
}
</script>

<template>
  <div class="d-flex flex-column gap-6">
    <VCard
      title="Tự động lưu ảnh khách gửi về thư viện Media"
      subtitle="AI Vision phân loại ngay trong lúc đọc ảnh bằng danh mục bên dưới và tự tải nền về đúng thư mục để không mất ảnh khi khách thu hồi / hết hạn CDN."
      :loading="loading"
    >
      <template #append>
        <VSwitch
          :model-value="mediaArchiveEnabled"
          :label="mediaArchiveEnabled ? 'Đang bật' : 'Đang tắt'"
          color="success"
          density="compact"
          hide-details
          @update:model-value="updateEnabled"
        />
      </template>

      <VCardText class="d-flex flex-column gap-4">
        <VAlert
          type="info"
          variant="tonal"
          density="compact"
          icon="tabler-sparkles"
        >
          Không tốn thêm lượt gọi AI: hệ thống gửi kèm các danh mục đang bật (đánh số <strong>#1, #2...</strong>) trong cùng lần đọc Vision.
          Nếu khớp, ảnh sẽ được tải chạy nền (Queue) vào thư mục tương ứng và tự chống trùng theo checksum.
          Ảnh <strong>Riêng tư (Private)</strong> được cấp liên kết ký tạm an toàn để xem nội bộ.
        </VAlert>

        <div class="d-flex align-center justify-end gap-2 flex-wrap">
          <VBtn
            v-if="mediaArchiveRules.length === 0"
            size="small"
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-sparkles"
            @click="seedSampleRules"
          >
            Nạp gợi ý mẫu
          </VBtn>
          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-plus"
            :disabled="mediaArchiveRules.length >= 15"
            @click="addRule"
          >
            Thêm danh mục
          </VBtn>
        </div>

        <VAlert
          v-if="errors.media_archive_rules"
          type="error"
          variant="tonal"
        >
          {{ errors.media_archive_rules }}
        </VAlert>

        <div
          v-if="mediaArchiveRules.length === 0"
          class="text-center py-6 border rounded border-dashed text-body-2 text-medium-emphasis"
        >
          Chưa có danh mục tự lưu ảnh nào. Nhấn <strong>Nạp gợi ý mẫu</strong> (Bill chuyển khoản &amp; Logo/Mẫu in) hoặc <strong>Thêm danh mục</strong> để bắt đầu.
        </div>

        <div
          v-else
          class="d-flex flex-column gap-4"
        >
          <VCard
            v-for="(item, index) in mediaArchiveRules"
            :key="index"
            variant="outlined"
            class="pa-4"
          >
            <div class="d-flex align-center justify-space-between gap-3 mb-3 flex-wrap">
              <div class="d-flex align-center gap-2">
                <VChip
                  size="small"
                  :color="activeNumbers[index] ? 'primary' : 'secondary'"
                  variant="tonal"
                >
                  {{ activeNumbers[index] ? `Quy tắc #${activeNumbers[index]}` : 'Đang tắt / chưa nhập mô tả' }}
                </VChip>
                <span class="text-caption text-medium-emphasis">
                  {{ item.visibility === 'private' ? 'Lưu nội bộ (Private)' : 'Lưu công khai (Public)' }}
                </span>
              </div>

              <div class="d-flex align-center gap-3">
                <VSwitch
                  :model-value="item.is_active !== false"
                  label="Đang bật"
                  color="success"
                  density="compact"
                  hide-details
                  @update:model-value="val => updateRuleField(index, 'is_active', Boolean(val))"
                />
                <IconBtn
                  size="small"
                  color="error"
                  aria-label="Xóa danh mục"
                  @click="removeRule(index)"
                >
                  <VIcon
                    icon="tabler-trash"
                    size="18"
                  />
                </IconBtn>
              </div>
            </div>

            <VRow>
              <VCol cols="12">
                <AppTextarea
                  :model-value="item.description || ''"
                  label="Mô tả ảnh để AI Vision nhận biết *"
                  placeholder="VD: Ảnh bill chuyển khoản ngân hàng báo giao dịch thành công, biên lai nộp tiền..."
                  rows="2"
                  auto-grow
                  :error-messages="ruleError(index, 'description')"
                  @update:model-value="val => updateRuleField(index, 'description', val || '')"
                />
              </VCol>

              <VCol
                cols="12"
                md="7"
              >
                <AppCombobox
                  :model-value="item.folder || ''"
                  :items="mediaFolders"
                  label="Thư mục lưu trong Media *"
                  placeholder="Chọn thư mục có sẵn (vd: Ảnh Bill) hoặc gõ tên mới..."
                  :error-messages="ruleError(index, 'folder')"
                  hint="Chọn đúng thư mục đang có trong Media (như Ảnh Bill) hoặc tự gõ tên mới (hỗ trợ cả tiếng Việt có dấu và thư mục con `/` — tối đa 120 ký tự)."
                  persistent-hint
                  @update:model-value="val => updateRuleField(index, 'folder', typeof val === 'string' ? val : (val?.name || ''))"
                />
              </VCol>

              <VCol
                cols="12"
                md="5"
              >
                <AppSelect
                  :model-value="item.visibility || 'public'"
                  label="Quyền hiển thị *"
                  :items="visibilityItems"
                  item-title="title"
                  item-value="value"
                  :error-messages="ruleError(index, 'visibility')"
                  @update:model-value="val => updateRuleField(index, 'visibility', val || 'public')"
                />
              </VCol>
            </VRow>
          </VCard>
        </div>
      </VCardText>
    </VCard>
  </div>
</template>
