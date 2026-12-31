<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xem chi tiết DNA mà AI đã giải mã cho một chất
  liệu trong Kho Chất liệu (`VisualIngredientDnaDialog`).
  =====================================================================
  - Chỉ đọc, không chỉnh sửa dữ liệu; hiển thị ảnh đã cắt bên trái kèm
  độ tin cậy và thời gian giải mã, nội dung DNA theo từng nhóm bên phải.
  - Tự ẩn các mục, đoạn không có dữ liệu; hiển thị tối đa một cảnh báo
  theo thứ tự ưu tiên và cho phép bấm giải mã lại ngay trong dialog.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import VisualReferenceThumb from '../VisualReferenceThumb.vue'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  ingredient: {
    type: Object,
    default: null,
  },
  loading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'analyze'])

const analysis = computed(() => props.ingredient?.latest_analysis ?? null)
const dnaView = computed(() => analysis.value?.dna_view ?? null)

const dialogSubtitle = computed(() => {
  const item = props.ingredient
  if (!item?.id)
    return ''

  const name = String(item.title || item.media?.title || '').trim()

  return name ? `#${item.id} · ${name}` : `#${item.id}`
})

const confidenceText = computed(() => {
  const raw = analysis.value?.confidence
  if (raw === null || raw === undefined || raw === '')
    return ''

  const num = Number(raw)
  if (!Number.isFinite(num))
    return ''

  const percent = num <= 1 ? Math.round(num * 100) : Math.round(num)

  return `${percent}%`
})

const analyzedAtText = computed(() => {
  const raw = analysis.value?.created_at
  if (!raw)
    return ''

  const date = new Date(raw)
  if (Number.isNaN(date.getTime()))
    return ''

  return new Intl.DateTimeFormat('vi-VN', {
    dateStyle: 'short',
    timeStyle: 'short',
  }).format(date)
})

const styleSummary = computed(() => String(dnaView.value?.style_summary ?? '').trim())

const styleConstraints = computed(() => String(dnaView.value?.style_constraints ?? '').trim())

const visibleGroups = computed(() => {
  const rawGroups = dnaView.value?.groups
  if (!Array.isArray(rawGroups))
    return []

  return rawGroups
    .map((group, groupIndex) => {
      const rawItems = Array.isArray(group?.items) ? group.items : []

      const items = rawItems
        .map((item, itemIndex) => {
          const rawValues = Array.isArray(item?.values) ? item.values : []

          const values = rawValues
            .map(val => String(val ?? '').trim())
            .filter(Boolean)

          return {
            key: item?.key || `item-${groupIndex}-${itemIndex}`,
            label: String(item?.label ?? '').trim(),
            values,
          }
        })
        .filter(item => item.values.length > 0)

      return {
        key: group?.key || `group-${groupIndex}`,
        label: String(group?.label ?? '').trim(),
        items,
      }
    })
    .filter(group => group.items.length > 0)
})

const showGroupTitles = computed(() => visibleGroups.value.length >= 2)

const sampleTexts = computed(() => {
  const raw = analysis.value?.content_exclusions?.sample_text
  if (!Array.isArray(raw))
    return []

  return raw
    .map(val => String(val ?? '').trim())
    .filter(Boolean)
})

const alertNotice = computed(() => {
  if (props.ingredient?.needs_reanalysis) {
    return {
      type: 'warning',
      text: 'Chất liệu đã đổi vùng cắt hoặc đổi ngăn sau lần giải mã này. Hãy giải mã lại.',
    }
  }

  if (dnaView.value?.upgrade_available) {
    return {
      type: 'info',
      text: 'Kết quả này dùng bộ DNA chung cũ. Giải mã lại để có bộ DNA riêng của ngăn.',
    }
  }

  if (visibleGroups.value.length === 0) {
    return {
      type: 'warning',
      text: 'AI chưa đọc được đặc điểm nào. Hãy cắt ảnh sát hơn rồi giải mã lại.',
    }
  }

  return null
})

/**
 * Đóng dialog khi không trong trạng thái đang gửi yêu cầu giải mã lại.
 */
function handleClose() {
  if (!props.loading)
    emit('update:modelValue', false)
}

/**
 * Đồng bộ trạng thái đóng mở của VDialog về component cha.
 */
function handleDialogUpdate(value) {
  if (!value && props.loading)
    return
  emit('update:modelValue', value)
}

/**
 * Phát sự kiện yêu cầu giải mã lại DNA cho chất liệu đang xem.
 */
function handleAnalyze() {
  if (!props.ingredient || props.loading)
    return
  emit('analyze', props.ingredient)
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="860"
    :persistent="loading"
    @update:model-value="handleDialogUpdate"
  >
    <AppDialogLayout
      title="DNA của chất liệu"
      :subtitle="dialogSubtitle"
      :close-disabled="loading"
      @close="handleClose"
    >
      <VCardText>
        <VRow>
          <!-- Cột trái: Ảnh đã cắt và thông tin lần giải mã -->
          <VCol
            cols="12"
            md="4"
          >
            <div class="rounded border overflow-hidden bg-var-theme-background">
              <VisualReferenceThumb
                v-if="ingredient"
                :reference="ingredient"
                :alt="ingredient.title || `Chất liệu #${ingredient.id}`"
                source="featured"
                fit="natural"
                class="dna-dialog-thumb"
              />
            </div>

            <div
              v-if="confidenceText || analyzedAtText"
              class="d-flex flex-column gap-1 mt-3 text-body-2"
            >
              <div
                v-if="confidenceText"
                class="d-flex align-center justify-space-between gap-2"
              >
                <span class="text-medium-emphasis">Độ tin cậy</span>
                <span class="font-weight-medium">{{ confidenceText }}</span>
              </div>
              <div
                v-if="analyzedAtText"
                class="d-flex align-center justify-space-between gap-2"
              >
                <span class="text-medium-emphasis">Thời gian giải mã</span>
                <span class="font-weight-medium text-end">{{ analyzedAtText }}</span>
              </div>
            </div>
          </VCol>

          <!-- Cột phải: Cảnh báo, tóm tắt, các nhóm DNA và lưu ý -->
          <VCol
            cols="12"
            md="8"
            class="d-flex flex-column gap-4 min-w-0"
          >
            <VAlert
              v-if="alertNotice"
              :type="alertNotice.type"
              variant="tonal"
              density="compact"
            >
              {{ alertNotice.text }}
            </VAlert>

            <div v-if="styleSummary">
              <div class="text-subtitle-2 text-medium-emphasis mb-1">
                Tóm tắt phong cách
              </div>
              <p class="text-body-2 mb-0 dna-wrap-text">
                {{ styleSummary }}
              </p>
            </div>

            <div
              v-for="group in visibleGroups"
              :key="group.key"
              class="min-w-0"
            >
              <div
                v-if="showGroupTitles && group.label"
                class="text-subtitle-2 font-weight-semibold mb-2"
              >
                {{ group.label }}
              </div>

              <div class="rounded border px-3">
                <div
                  v-for="item in group.items"
                  :key="item.key"
                  class="dna-item-row"
                >
                  <div class="text-body-2 text-medium-emphasis dna-wrap-text">
                    {{ item.label }}
                  </div>
                  <div class="min-w-0">
                    <div
                      v-if="item.values.length > 1"
                      class="d-flex flex-wrap gap-1"
                    >
                      <VChip
                        v-for="(val, idx) in item.values"
                        :key="`${item.key}-${idx}`"
                        size="small"
                        label
                        variant="tonal"
                        color="secondary"
                        class="dna-value-chip"
                      >
                        {{ val }}
                      </VChip>
                    </div>
                    <div
                      v-else
                      class="text-body-2 dna-wrap-text"
                    >
                      {{ item.values[0] }}
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <div v-if="styleConstraints">
              <div class="text-subtitle-2 text-medium-emphasis mb-1">
                Lưu ý khi vẽ lại
              </div>
              <p class="text-body-2 mb-0 dna-wrap-text">
                {{ styleConstraints }}
              </p>
            </div>

            <div v-if="sampleTexts.length">
              <div class="text-subtitle-2 text-medium-emphasis mb-1">
                Chữ trên ảnh mẫu
              </div>
              <div class="d-flex flex-wrap gap-1 mb-1">
                <VChip
                  v-for="(text, idx) in sampleTexts"
                  :key="`sample-${idx}`"
                  size="small"
                  label
                  variant="tonal"
                  color="secondary"
                  class="dna-value-chip"
                >
                  {{ text }}
                </VChip>
              </div>
              <div class="text-caption text-medium-emphasis">
                Chỉ để đối chiếu, không đưa vào thiết kế mới.
              </div>
            </div>
          </VCol>
        </VRow>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            type="button"
            variant="tonal"
            color="secondary"
            :disabled="loading"
            @click="handleClose"
          >
            Đóng
          </VBtn>
          <VBtn
            type="button"
            color="primary"
            variant="flat"
            prepend-icon="tabler-dna-2"
            :loading="loading"
            :disabled="!ingredient"
            @click="handleAnalyze"
          >
            Giải mã lại
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.dna-dialog-thumb {
  max-block-size: 420px;
}

.dna-item-row {
  display: grid;
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  gap: 4px 16px;
  grid-template-columns: minmax(0, 1fr);
  padding-block: 8px;
}

.dna-item-row:last-child {
  border-block-end: none;
}

@media (min-width: 600px) {
  .dna-item-row {
    align-items: baseline;
    grid-template-columns: minmax(120px, 36%) minmax(0, 1fr);
  }
}

.dna-wrap-text {
  overflow-wrap: anywhere;
  word-break: break-word;
}

.dna-value-chip {
  block-size: auto;
  max-inline-size: 100%;
  padding-block: 4px;
  white-space: normal;
}

.dna-value-chip :deep(.v-chip__content) {
  overflow-wrap: anywhere;
  white-space: normal;
  word-break: break-word;
}
</style>
