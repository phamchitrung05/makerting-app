<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab chính "Phối nhiều mẫu & chốt gu" trong màn hình
  Visual Styles (`VisualExplorationPackTab`). Ghép form, gu khách, menu
  mở lại 10 bộ gần đây, lưới phương án và dialog chốt mẫu.
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: checkedSet, checkedCount, isBusy, formattedCost,
  truncateBrief, formatDate, runAction và các hàm xử lý lập, mở, tạo ảnh, chốt mẫu.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): Danh mục thiết kế, màu, mô hình, tỷ lệ → bộ phương án và gu khách.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { useVisualExplorationPolling } from '../../composables/useVisualExplorationPolling'
import { useVisualExplorationStore } from '../../stores/visualExploration'
import VisualExplorationSelectDialog from '../dialogs/VisualExplorationSelectDialog.vue'
import VisualExplorationFormCard from '../exploration/VisualExplorationFormCard.vue'
import VisualExplorationTasteCard from '../exploration/VisualExplorationTasteCard.vue'
import VisualExplorationVariantCard from '../exploration/VisualExplorationVariantCard.vue'

defineProps({
  briefColors: { type: Array, default: () => [] },
  colorRoleLabels: { type: Object, default: () => ({}) },
  designTypePresets: { type: Object, default: () => ({}) },
  imageModels: { type: Array, default: () => [] },
  aspectRatios: { type: Array, default: () => [] },
})

const store = useVisualExplorationStore()
const snackbar = useSnackbar()

useVisualExplorationPolling(store)

const selectedCustomerId = shallowRef(null)
const selectDialogOpen = shallowRef(false)
const selectingVariant = ref(null)
const STATUS_COLORS = { planned: 'secondary', generating: 'info', ready: 'success', partial: 'warning', failed: 'error', selected: 'success' }

const GUIDE_STEPS = [
  { num: '1', title: 'Nhập yêu cầu & lập công thức', desc: 'Điền yêu cầu của khách, chọn loại ấn phẩm, khổ in và số mẫu rồi lập công thức (chưa tốn phí tạo ảnh).' },
  { num: '2', title: 'Chọn mẫu cần tạo ảnh', desc: 'Xem gợi ý từng phương án, giữ tick ở các mẫu phù hợp rồi bấm tạo ảnh.' },
  { num: '3', title: 'Chốt gu cho khách', desc: 'Chọn mẫu ưng ý nhất, có thể mượn thêm chữ, nền hay họa tiết từ mẫu khác.' },
]

const checkedSet = computed(() => new Set(store.checkedVariantIds.map(Number)))
const checkedCount = computed(() => store.checkedVariantIds.length)
const isBusy = computed(() => store.planning || store.submitting || store.selecting)
const formattedCost = computed(() => (Number(store.pack?.estimated_cost_usd || 0) > 0 ? `≈ $${Number(store.pack.estimated_cost_usd).toFixed(2)}` : ''))

/** Cắt ngắn yêu cầu xuống tối đa 60 ký tự cho danh sách mở lại. */
const truncateBrief = text => {
  const clean = String(text || '').trim()

  return !clean ? 'Chưa có mô tả yêu cầu' : (clean.length > 60 ? `${clean.slice(0, 60)}…` : clean)
}

/** Định dạng ngày tạo ngắn gọn theo kiểu Việt Nam. */
const formatDate = value => {
  const date = value ? new Date(value) : null

  return !date || Number.isNaN(date.getTime())
    ? (value ? String(value) : '')
    : new Intl.DateTimeFormat('vi-VN', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(date)
}

/** Thực thi thao tác bất đồng bộ kèm thông báo lỗi/thành công qua snackbar. */
async function runAction(fn, errorFallback, successMsg = '') {
  try {
    const result = await fn()
    if (successMsg)
      snackbar.success(successMsg)

    return result
  }
  catch (err) {
    snackbar.error(firstErrorMessage(err) || errorFallback)

    return null
  }
}

const handleLoadRecent = () => runAction(() => store.loadRecent({ per_page: 10 }), 'Không tải được danh sách bộ gần đây.')
const handlePlan = payload => runAction(() => store.planPack(payload), 'Không thể lập công thức lúc này.', 'Đã lập công thức các phương án.')
const handleGenerate = (ids = null, okMsg = 'Đã gửi yêu cầu tạo ảnh.') => runAction(() => store.generate(ids), 'Không thể gửi yêu cầu tạo ảnh.', okMsg)

/** Tải gu đã nhớ mỗi khi đổi khách hàng. */
function handleCustomerChange(customerId) {
  selectedCustomerId.value = customerId

  return runAction(() => store.loadTasteProfile(customerId), 'Không tải được gu đã nhớ của khách.')
}

/** Mở lại một bộ phương án từ danh sách gần đây (thẻ gu khách vẫn theo khách đang chọn ở form). */
const handleOpenRecent = packId => runAction(() => store.loadPack(packId), 'Không mở được bộ phương án này.')

/** Mở dialog chốt mẫu cho phương án được chọn. */
function handleOpenSelect(variant) {
  selectingVariant.value = variant
  selectDialogOpen.value = true
}

/** Xác nhận chốt phương án và cập nhật gu khách hàng nếu có. */
async function handleConfirmSelect(payload) {
  const updated = await runAction(() => store.selectVariant(payload), 'Không thể chốt mẫu lúc này.', 'Đã chốt mẫu thành công.')
  if (!updated)
    return
  selectDialogOpen.value = false
  selectingVariant.value = null
  if (updated.customer_id && updated.customer_id === selectedCustomerId.value)
    store.loadTasteProfile(updated.customer_id).catch(() => {})
}

onMounted(handleLoadRecent)
</script>

<template>
  <VRow>
    <VCol
      cols="12"
      lg="4"
      class="d-flex flex-column gap-6"
    >
      <VisualExplorationFormCard
        :brief-colors="briefColors"
        :color-role-labels="colorRoleLabels"
        :design-type-presets="designTypePresets"
        :image-models="imageModels"
        :aspect-ratios="aspectRatios"
        :planning="store.planning"
        @submit="handlePlan"
        @customer-change="handleCustomerChange"
      />
      <VisualExplorationTasteCard
        v-if="selectedCustomerId"
        :profile="store.tasteProfile"
        :loading="store.loadingTasteProfile"
      />
    </VCol>
    <VCol
      cols="12"
      lg="8"
      class="d-flex flex-column gap-6"
    >
      <VCard>
        <VCardText class="d-flex flex-wrap align-center justify-space-between gap-3">
          <div class="d-flex flex-wrap align-center gap-2">
            <template v-if="store.pack">
              <VChip
                size="small"
                variant="tonal"
                :color="STATUS_COLORS[store.pack.status] || 'secondary'"
              >
                {{ store.pack.status_label || store.pack.status }}
              </VChip>
              <span
                v-if="store.pack.strategy_label"
                class="text-body-2 text-medium-emphasis"
              >{{ store.pack.strategy_label }}</span>
              <VChip
                v-if="formattedCost"
                size="small"
                variant="tonal"
                color="warning"
                prepend-icon="tabler-coin"
              >
                {{ formattedCost }}
              </VChip>
            </template>
            <span
              v-else
              class="text-body-2 text-medium-emphasis"
            >Chưa mở bộ phương án nào</span>
          </div>
          <div class="d-flex flex-wrap align-center gap-2">
            <VMenu
              max-width="420"
              @update:model-value="open => open && handleLoadRecent()"
            >
              <template #activator="{ props: menuProps }">
                <VBtn
                  v-bind="menuProps"
                  type="button"
                  variant="tonal"
                  color="secondary"
                  prepend-icon="tabler-history"
                  :loading="store.loadingRecent"
                >
                  Mở lại bộ gần đây
                </VBtn>
              </template>
              <VList>
                <VListItem
                  v-if="!store.recentPacks.length"
                  title="Chưa có bộ phương án nào gần đây."
                />
                <VListItem
                  v-for="item in store.recentPacks"
                  :key="item.id"
                  :active="Number(item.id) === Number(store.pack?.id)"
                  @click="handleOpenRecent(item.id)"
                >
                  <VListItemTitle class="text-body-2 font-weight-medium">
                    {{ truncateBrief(item.brief_text) }}
                  </VListItemTitle>
                  <VListItemSubtitle class="d-flex align-center gap-2 mt-1">
                    <VChip
                      size="x-small"
                      variant="tonal"
                      :color="STATUS_COLORS[item.status] || 'secondary'"
                    >
                      {{ item.status_label || item.status }}
                    </VChip>
                    <span>{{ formatDate(item.created_at) }}</span>
                  </VListItemSubtitle>
                </VListItem>
              </VList>
            </VMenu>
            <VBtn
              v-if="store.pack && store.pack.status !== 'selected'"
              type="button"
              color="primary"
              variant="flat"
              prepend-icon="tabler-photo-plus"
              :loading="store.submitting"
              :disabled="checkedCount === 0 || isBusy || store.pack.status === 'generating'"
              @click="handleGenerate(null)"
            >
              Tạo ảnh {{ checkedCount }} mẫu đã chọn (có phí)
            </VBtn>
          </div>
        </VCardText>
      </VCard>
      <VAlert
        v-if="store.pack?.status === 'selected' && !store.loadingPack"
        type="success"
        variant="tonal"
        class="flex-0-0"
      >
        Đã khóa công thức khách chọn. Muốn sửa tiếp hoặc tạo bản cuối, nhắn AI Art Director kèm mã
        <b>{{ store.pack.case_id }}</b>.
        <span v-if="store.pack.selected_feedback">Góp ý của khách: {{ store.pack.selected_feedback }}</span>
      </VAlert>
      <VCard v-if="store.loadingPack">
        <VCardText class="d-flex flex-column align-center justify-center gap-3 py-12">
          <VProgressCircular
            indeterminate
            color="primary"
          />
          <span class="text-body-2 text-medium-emphasis">Đang tải bộ phương án...</span>
        </VCardText>
      </VCard>
      <VCard v-else-if="!store.pack">
        <VCardItem
          title="Phối nhiều mẫu & chốt gu trong 3 bước"
          subtitle="So sánh nhiều hướng thiết kế trước khi tốn phí tạo ảnh"
        />
        <VDivider />
        <VCardText class="d-flex flex-column gap-4">
          <div
            v-for="step in GUIDE_STEPS"
            :key="step.num"
            class="d-flex align-start gap-3"
          >
            <VAvatar
              color="primary"
              variant="tonal"
              size="32"
            >
              {{ step.num }}
            </VAvatar>
            <div>
              <span class="d-block text-subtitle-1 font-weight-medium">{{ step.title }}</span>
              <span class="d-block text-body-2 text-medium-emphasis">{{ step.desc }}</span>
            </div>
          </div>
        </VCardText>
      </VCard>
      <VRow v-else>
        <VCol
          v-for="variant in store.pack.variants || []"
          :key="variant.id"
          cols="12"
          sm="6"
          xl="4"
        >
          <VisualExplorationVariantCard
            :variant="variant"
            :aspect-ratio="store.pack.aspect_ratio || '1:1'"
            :checked="checkedSet.has(Number(variant.id))"
            :pack-status="store.pack.status"
            :busy="isBusy"
            @toggle-check="store.toggleVariantCheck"
            @regenerate="v => handleGenerate([v.id], 'Đã gửi yêu cầu tạo lại ảnh.')"
            @select="handleOpenSelect"
          />
        </VCol>
      </VRow>
    </VCol>
  </VRow>
  <VisualExplorationSelectDialog
    v-model="selectDialogOpen"
    :variant="selectingVariant"
    :variants="store.pack?.variants || []"
    :loading="store.selecting"
    @confirm="handleConfirmSelect"
  />
</template>
