<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối nhập Bảng giá theo mốc số lượng (`ProductPriceTiersEditor`).
  =====================================================================

  Dùng chung cho cả từng biến thể SKU (`ProductVariantsCard.vue`) và
  sản phẩm đơn lẻ không biến thể (`ProductInfoCard.vue`).
  Hiển thị gọn dạng thu gọn mặc định nếu chưa có mốc giá nào, mở ra khi
  bấm tiêu đề hoặc `+ Thêm mốc giá`.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : model `tiers` (Array<{min_qty, max_qty, price, note}>), props `errorPrefix`, `errors`, `disabled`, `compact`.
  - OUTPUT: Cập nhật mảng `tiers` hai chiều.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, shallowRef } from 'vue'
import { createDefaultProductPriceTier } from '../data/productStaticData'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  errorPrefix: { type: String, default: 'price_tiers' },
  disabled: { type: Boolean, default: false },
  compact: { type: Boolean, default: false },
})

const tiers = defineModel({ type: Array, default: () => [] })

defineOptions({ name: 'ProductPriceTiersEditor' })

const expanded = shallowRef(false)

const tierCount = computed(() => (Array.isArray(tiers.value) ? tiers.value.length : 0))

const isPanelOpen = computed(() => expanded.value || tierCount.value > 0)

function tierError(index, field) {
  return props.errors?.[`${props.errorPrefix}.${index}.${field}`] || ''
}

function parseOptionalQty(raw) {
  if (raw === null || raw === undefined || raw === '')
    return null

  const num = Math.floor(Number(raw))

  return Number.isFinite(num) ? num : null
}

function tierOverlapError(index) {
  const list = Array.isArray(tiers.value) ? tiers.value : []
  const row = list[index]
  if (!row)
    return ''

  const minQty = parseOptionalQty(row.min_qty)
  if (minQty === null || minQty < 1)
    return ''

  const maxQty = parseOptionalQty(row.max_qty)
  if (maxQty !== null && maxQty < minQty)
    return ''

  const end = maxQty ?? Number.POSITIVE_INFINITY

  for (let i = 0; i < list.length; i++) {
    if (i === index)
      continue

    const other = list[i]
    const otherMin = parseOptionalQty(other?.min_qty)
    if (otherMin === null || otherMin < 1)
      continue

    const otherMax = parseOptionalQty(other?.max_qty)
    if (otherMax !== null && otherMax < otherMin)
      continue

    const otherEnd = otherMax ?? Number.POSITIVE_INFINITY
    if (minQty <= otherEnd && otherMin <= end) {
      const otherLabel = otherMax === null ? `${otherMin}+` : `${otherMin}–${otherMax}`

      return `Trùng/chồng khoảng với ${otherLabel}`
    }
  }

  return ''
}

function tierMaxError(index) {
  const serverErr = tierError(index, 'max_qty')
  if (serverErr)
    return serverErr

  const row = Array.isArray(tiers.value) ? tiers.value[index] : null
  const minQty = parseOptionalQty(row?.min_qty)
  const maxQty = parseOptionalQty(row?.max_qty)

  if (maxQty !== null && maxQty < 1)
    return 'Tối thiểu 1'

  if (minQty !== null && maxQty !== null && maxQty < minQty)
    return `Phải ≥ ${minQty}`

  return ''
}

function tierMinError(index) {
  return tierError(index, 'min_qty') || tierOverlapError(index)
}

function normalizeMaxInput(tier, val) {
  tier.max_qty = val === '' || val === null || val === undefined ? null : Number(val)
}

function addTier() {
  if (props.disabled)
    return

  const current = Array.isArray(tiers.value) ? [...tiers.value] : []
  let nextMinQty = 100

  if (current.length > 0) {
    let highestEnd = 0
    for (const row of current) {
      const rowMin = parseOptionalQty(row?.min_qty) || 0
      const rowMax = parseOptionalQty(row?.max_qty)

      if (rowMax !== null && rowMax >= rowMin)
        highestEnd = Math.max(highestEnd, rowMax)
      else
        highestEnd = Math.max(highestEnd, rowMin)
    }

    const lastRow = current[current.length - 1]
    const lastMax = parseOptionalQty(lastRow?.max_qty)

    nextMinQty = lastMax !== null ? highestEnd + 1 : highestEnd + 100
  }

  current.push(createDefaultProductPriceTier(nextMinQty, null))
  tiers.value = current
  expanded.value = true
}

function removeTier(index) {
  if (props.disabled)
    return

  const current = Array.isArray(tiers.value) ? [...tiers.value] : []

  current.splice(index, 1)
  tiers.value = current
}

function togglePanel() {
  expanded.value = !isPanelOpen.value
}
</script>

<template>
  <div
    class="rounded-lg border pa-3"
    :class="compact ? 'mt-2 bg-var-theme-background' : 'mt-4'"
  >
    <div class="d-flex flex-wrap align-center justify-space-between gap-2">
      <button
        type="button"
        class="d-flex align-center gap-2 text-start bg-transparent border-0 pa-0 cursor-pointer"
        @click="togglePanel"
      >
        <VIcon
          icon="tabler-tags"
          size="18"
          color="primary"
        />
        <span class="text-body-2 font-weight-semibold text-high-emphasis">
          Bảng giá theo số lượng
        </span>
        <VChip
          size="x-small"
          :color="tierCount > 0 ? 'primary' : 'secondary'"
          variant="tonal"
          label
        >
          {{ tierCount > 0 ? `${tierCount} mốc` : 'Chưa thiết lập' }}
        </VChip>
        <VIcon
          :icon="isPanelOpen ? 'tabler-chevron-up' : 'tabler-chevron-down'"
          size="16"
          class="text-medium-emphasis"
        />
      </button>

      <VBtn
        size="x-small"
        variant="tonal"
        color="primary"
        prepend-icon="tabler-plus"
        :disabled="disabled || tierCount >= 20"
        @click="addTier"
      >
        Thêm mốc giá
      </VBtn>
    </div>

    <div
      v-if="isPanelOpen"
      class="mt-3"
    >
      <div
        v-if="!tierCount"
        class="text-caption text-medium-emphasis py-1"
      >
        Chưa có mốc giá nào. Nhấn <strong>Thêm mốc giá</strong> để khai báo đơn giá theo từng mức số lượng (VD: từ 100 cái, từ 200 cái...).
      </div>

      <div
        v-else
        class="d-flex flex-column gap-2"
      >
        <VRow
          v-for="(tier, tIdx) in tiers"
          :key="tIdx"
          dense
          align="start"
        >
          <VCol
            cols="6"
            sm="2"
          >
            <AppTextField
              v-model.number="tier.min_qty"
              type="number"
              min="1"
              step="1"
              density="compact"
              label="Từ SL *"
              placeholder="10"
              :disabled="disabled"
              :rules="[
                v => Number(v) >= 1 || 'Tối thiểu 1',
                () => !tierOverlapError(tIdx) || tierOverlapError(tIdx),
              ]"
              :error-messages="tierMinError(tIdx)"
            />
          </VCol>

          <VCol
            cols="6"
            sm="2"
          >
            <AppTextField
              :model-value="tier.max_qty"
              type="number"
              min="1"
              step="1"
              density="compact"
              label="Đến SL"
              placeholder="Trở lên"
              clearable
              :disabled="disabled"
              :rules="[
                v => v === null || v === undefined || v === '' || Number(v) >= 1 || 'Tối thiểu 1',
                v => v === null || v === undefined || v === '' || Number(v) >= Number(tier.min_qty || 1) || `Phải ≥ ${Number(tier.min_qty || 1)}`,
              ]"
              :error-messages="tierMaxError(tIdx)"
              @update:model-value="val => normalizeMaxInput(tier, val)"
            />
          </VCol>

          <VCol
            cols="12"
            sm="3"
          >
            <AppTextField
              v-model.number="tier.price"
              type="number"
              min="0"
              step="10"
              density="compact"
              label="Đơn giá (VNĐ) *"
              placeholder="0"
              suffix="đ"
              :disabled="disabled"
              :rules="[v => (v !== '' && v !== null && Number(v) >= 0) || 'Không được âm']"
              :error-messages="tierError(tIdx, 'price')"
            />
          </VCol>

          <VCol
            cols="10"
            sm="4"
          >
            <AppTextField
              v-model="tier.note"
              density="compact"
              label="Ghi chú (tùy chọn)"
              placeholder="VD: Giá sỉ cấp 1"
              maxlength="191"
              :disabled="disabled"
              :error-messages="tierError(tIdx, 'note')"
            />
          </VCol>

          <VCol
            cols="2"
            sm="1"
            class="d-flex justify-end align-center pt-sm-6"
          >
            <VBtn
              icon="tabler-trash"
              size="small"
              variant="text"
              color="error"
              title="Xóa mốc giá"
              :disabled="disabled"
              @click="removeTier(tIdx)"
            />
          </VCol>
        </VRow>
      </div>
    </div>
  </div>
</template>
