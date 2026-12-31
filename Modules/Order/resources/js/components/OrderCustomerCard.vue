<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối chọn khách hàng (Khách có sẵn / Khách hàng mới),
  hiển thị chi tiết CRM đã chọn và form tạo khách hàng mới trong `OrderForm`.
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - useOrderCustomerLookup(): tra cứu khách CRM, giữ item đang chọn, đồng bộ thông tin và chuyển mode.
  - handleModeChange(nextMode): chuyển chế độ khách và xóa `conversation_id` khi chuyển sang khách hàng mới.
  - handleSelectCustomer(nextCustomerId): đổi khách hàng và xóa `conversation_id` khi đổi sang khách khác.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `form`, props `mode`, `errors`, `disabled`.
  - OUTPUT: Cập nhật `customer_id`, `conversation_id`, `create_customer` và thông tin khách liên kết trên `form`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { useOrderCustomerLookup } from '../composables/useOrderCustomerLookup'
import OrderConversationSelect from './OrderConversationSelect.vue'
import OrderStatusChip from './OrderStatusChip.vue'

const props = defineProps({
  mode: { type: String, default: 'create' },
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderCustomerCard' })

const {
  customerMode,
  customerSearch,
  customerSearchRef,
  lookupLoading,
  selectedCustomer,
  mergedCustomerOptions,
  formatLastOrder,
  onSearchUpdate,
  onMenuToggle,
  onModeChange,
  onSelectCustomer,
} = useOrderCustomerLookup({
  form,
  getMode: () => props.mode,
})

/**
 * =====================================================================
 * CHỨC NĂNG: Chuyển chế độ khách hàng và xóa đoạn chat đã gắn khi chuyển sang Khách hàng mới.
 * =====================================================================
 * INPUT : nextMode ('existing' | 'new').
 * OUTPUT: void.
 * SIDE EFFECT: Đặt `form.conversation_id = null` khi người dùng chuyển sang tạo khách mới.
 * =====================================================================
 */
function handleModeChange(nextMode) {
  if (nextMode === 'new' && customerMode.value !== 'new')
    form.value.conversation_id = null

  onModeChange(nextMode)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Cập nhật khách hàng được chọn và xóa đoạn chat cũ khi đổi sang khách khác.
 * =====================================================================
 * INPUT : nextCustomerId (number|string|null).
 * OUTPUT: void.
 * SIDE EFFECT: Đặt `form.conversation_id = null` nếu ID khách hàng thay đổi.
 * =====================================================================
 */
function handleSelectCustomer(nextCustomerId) {
  const prevId = Number(form.value.customer_id || 0)
  const nextId = Number(nextCustomerId || 0)

  if (prevId !== nextId)
    form.value.conversation_id = null

  onSelectCustomer(nextCustomerId)
}
</script>

<template>
  <VCard
    title="Thông tin khách hàng"
    class="mb-6"
  >
    <VCardText>
      <VRow>
        <VCol cols="12">
          <VLabel class="mb-2 d-block text-body-2 font-weight-medium text-high-emphasis">
            Loại khách hàng
          </VLabel>

          <div
            class="customer-type-toggle"
            role="group"
            aria-label="Loại khách hàng"
          >
            <VBtn
              type="button"
              :color="customerMode === 'existing' ? 'primary' : 'default'"
              :variant="customerMode === 'existing' ? 'flat' : 'text'"
              :class="{ 'customer-type-btn--active': customerMode === 'existing' }"
              class="customer-type-btn text-none font-weight-medium px-5"
              :disabled="disabled"
              @click="handleModeChange('existing')"
            >
              Chọn khách hàng có sẵn
            </VBtn>
            <VDivider vertical />
            <VBtn
              type="button"
              :color="customerMode === 'new' ? 'primary' : 'default'"
              :variant="customerMode === 'new' ? 'flat' : 'text'"
              :class="{ 'customer-type-btn--active': customerMode === 'new' }"
              class="customer-type-btn text-none font-weight-medium px-5"
              :disabled="disabled"
              @click="handleModeChange('new')"
            >
              Khách hàng mới
            </VBtn>
          </div>
        </VCol>

        <template v-if="customerMode === 'existing'">
          <VCol cols="12">
            <VLabel
              for="app-select-order-customer-select"
              class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis"
            >
              Khách hàng<span class="text-error ms-1">*</span>
            </VLabel>

            <AppSelect
              id="order-customer-select"
              :model-value="form.customer_id"
              placeholder="Chọn một tùy chọn"
              :items="mergedCustomerOptions"
              item-title="display_label"
              item-value="id"
              :loading="lookupLoading"
              clearable
              :disabled="disabled"
              :rules="[v => customerMode !== 'existing' || Boolean(v) || 'Vui lòng chọn khách hàng']"
              :error-messages="props.errors.customer_id || props.errors.customer_name"
              @update:menu="onMenuToggle"
              @update:model-value="handleSelectCustomer"
            >
              <template #prepend-item>
                <div
                  class="pa-2 pb-1 customer-menu-search"
                  @mousedown.stop
                  @click.stop
                  @keydown.stop
                >
                  <AppTextField
                    ref="customerSearchRef"
                    v-model="customerSearch"
                    autofocus
                    placeholder="Tìm theo tên hoặc SĐT..."
                    prepend-inner-icon="tabler-search"
                    clearable
                    hide-details
                    @update:model-value="onSearchUpdate"
                  />
                </div>
                <VDivider class="mb-1" />
              </template>

              <template #item="{ props: itemProps, item }">
                <VListItem
                  v-if="!item.raw._hiddenInList"
                  v-bind="itemProps"
                >
                  <template #subtitle>
                    {{ item.raw.address || 'Chưa cập nhật địa chỉ' }}
                  </template>
                </VListItem>
              </template>

              <template #no-data>
                <div class="px-4 py-3 text-body-2 text-medium-emphasis">
                  Không tìm thấy khách hàng phù hợp
                </div>
              </template>
            </AppSelect>
          </VCol>

          <VCol
            v-if="selectedCustomer"
            cols="12"
            class="pt-1"
          >
            <div class="text-body-2 font-weight-medium text-high-emphasis mb-2">
              Thông tin khách hàng
            </div>

            <div class="customer-detail-box pa-4 rounded-lg">
              <VRow>
                <VCol
                  cols="12"
                  sm="6"
                >
                  <div class="customer-info-tile pa-3 rounded d-flex align-center gap-3">
                    <VAvatar
                      color="primary"
                      variant="tonal"
                      rounded
                      size="34"
                    >
                      <VIcon
                        icon="tabler-hash"
                        size="18"
                      />
                    </VAvatar>
                    <div class="min-w-0">
                      <div class="text-caption text-medium-emphasis">
                        Mã khách hàng
                      </div>
                      <div class="text-body-1 font-weight-semibold text-primary">
                        #{{ selectedCustomer.id }}
                      </div>
                    </div>
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                >
                  <div class="customer-info-tile pa-3 rounded d-flex align-center gap-3">
                    <VAvatar
                      color="info"
                      variant="tonal"
                      rounded
                      size="34"
                    >
                      <VIcon
                        icon="tabler-user"
                        size="18"
                      />
                    </VAvatar>
                    <div class="min-w-0">
                      <div class="text-caption text-medium-emphasis">
                        Họ và tên
                      </div>
                      <div class="text-body-1 font-weight-semibold text-high-emphasis text-truncate">
                        {{ selectedCustomer.name }}
                      </div>
                    </div>
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                >
                  <div class="customer-info-tile pa-3 rounded d-flex align-center gap-3">
                    <VAvatar
                      color="success"
                      variant="tonal"
                      rounded
                      size="34"
                    >
                      <VIcon
                        icon="tabler-phone"
                        size="18"
                      />
                    </VAvatar>
                    <div class="min-w-0">
                      <div class="text-caption text-medium-emphasis">
                        Số điện thoại
                      </div>
                      <div
                        class="text-body-1 font-weight-semibold"
                        :class="selectedCustomer.phone ? 'text-success' : 'text-medium-emphasis'"
                      >
                        {{ selectedCustomer.phone || 'Chưa cập nhật' }}
                      </div>
                    </div>
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                >
                  <div class="customer-info-tile pa-3 rounded d-flex align-center gap-3">
                    <VAvatar
                      :color="selectedCustomer.is_active === false ? 'secondary' : 'success'"
                      variant="tonal"
                      rounded
                      size="34"
                    >
                      <VIcon
                        icon="tabler-shield-check"
                        size="18"
                      />
                    </VAvatar>
                    <div class="min-w-0">
                      <div class="text-caption text-medium-emphasis mb-1">
                        Trạng thái
                      </div>
                      <OrderStatusChip
                        size="small"
                        :color="selectedCustomer.is_active === false ? 'secondary' : 'success'"
                        dot
                        :label="selectedCustomer.is_active === false ? 'Ngưng hoạt động' : 'Đang hoạt động'"
                      />
                    </div>
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                >
                  <div class="customer-info-tile pa-3 rounded d-flex align-center gap-3">
                    <VAvatar
                      color="warning"
                      variant="tonal"
                      rounded
                      size="34"
                    >
                      <VIcon
                        icon="tabler-clock"
                        size="18"
                      />
                    </VAvatar>
                    <div class="min-w-0">
                      <div class="text-caption text-medium-emphasis">
                        Đơn hàng gần nhất
                      </div>
                      <div
                        class="text-body-1 font-weight-medium"
                        :class="selectedCustomer.last_order ? 'text-warning' : 'text-medium-emphasis'"
                      >
                        {{ formatLastOrder(selectedCustomer.last_order) }}
                      </div>
                    </div>
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                >
                  <div class="customer-info-tile pa-3 rounded d-flex align-center gap-3">
                    <VAvatar
                      color="error"
                      variant="tonal"
                      rounded
                      size="34"
                    >
                      <VIcon
                        icon="tabler-map-pin"
                        size="18"
                      />
                    </VAvatar>
                    <div class="min-w-0">
                      <div class="text-caption text-medium-emphasis">
                        Địa chỉ
                      </div>
                      <div class="text-body-1 text-high-emphasis">
                        {{ selectedCustomer.address || 'Chưa cập nhật' }}
                      </div>
                    </div>
                  </div>
                </VCol>

                <VCol cols="12">
                  <div class="customer-info-tile pa-3 rounded d-flex align-start gap-3">
                    <VAvatar
                      color="secondary"
                      variant="tonal"
                      rounded
                      size="34"
                    >
                      <VIcon
                        icon="tabler-notes"
                        size="18"
                      />
                    </VAvatar>
                    <div class="min-w-0">
                      <div class="text-caption text-medium-emphasis">
                        Ghi chú khách hàng
                      </div>
                      <div class="text-body-1 text-high-emphasis">
                        {{ selectedCustomer.note || 'Không có ghi chú' }}
                      </div>
                    </div>
                  </div>
                </VCol>
              </VRow>
            </div>

            <OrderConversationSelect
              v-model="form.conversation_id"
              :customer-id="selectedCustomer.id"
              :disabled="disabled"
              :error-messages="props.errors.conversation_id"
              class="mt-4"
            />
          </VCol>
        </template>

        <template v-else>
          <VCol
            cols="12"
            md="6"
          >
            <VLabel class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis">
              Họ và tên<span class="text-error ms-1">*</span>
            </VLabel>
            <AppTextField
              v-model="form.customer_name"
              placeholder="Trần Thị Mai"
              maxlength="191"
              :disabled="disabled"
              :rules="[v => customerMode !== 'new' || !!(v && v.trim()) || 'Vui lòng nhập họ và tên']"
              :error-messages="props.errors.customer_name"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <VLabel class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis">
              Số điện thoại<span class="text-error ms-1">*</span>
            </VLabel>
            <AppTextField
              v-model="form.customer_phone"
              placeholder="0901 234 567"
              maxlength="30"
              :disabled="disabled"
              :rules="[v => customerMode !== 'new' || !form.create_customer || !!(v && v.trim()) || 'Vui lòng nhập số điện thoại']"
              :error-messages="props.errors.customer_phone"
            />
          </VCol>

          <VCol cols="12">
            <VLabel class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis">
              Thương hiệu
            </VLabel>
            <AppTextField
              v-model="form.customer_brand_name"
              placeholder="Ví dụ: Tiệm trà sữa ABC, Hải sản Tú Cá..."
              maxlength="191"
              :disabled="disabled"
              :error-messages="props.errors.customer_brand_name"
            />
          </VCol>

          <VCol cols="12">
            <VLabel class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis">
              Địa chỉ
            </VLabel>
            <AppTextarea
              v-model="form.customer_address"
              placeholder="123 Lê Lợi, TP. Quy Nhơn, Bình Định"
              rows="2"
              auto-grow
              :disabled="disabled"
              :error-messages="props.errors.customer_address"
            />
          </VCol>

          <VCol cols="12">
            <VLabel class="mb-1 d-block text-body-2 font-weight-medium text-high-emphasis">
              Ghi chú khách hàng
            </VLabel>
            <AppTextarea
              v-model="form.customer_note"
              placeholder="Nhập ghi chú về khách hàng..."
              rows="3"
              auto-grow
              :disabled="disabled"
              :error-messages="props.errors.customer_note"
            />
          </VCol>
        </template>
      </VRow>
    </VCardText>
  </VCard>
</template>

<style scoped>
.customer-type-toggle {
  display: inline-flex;
  overflow: hidden;
  align-items: stretch;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 8px;
  background-color: rgb(var(--v-theme-surface));
  block-size: 40px;
}

.customer-type-toggle :deep(.customer-type-btn) {
  border-radius: 0 !important;
  block-size: 100%;
  box-shadow: none !important;
  letter-spacing: normal;
}

.customer-type-toggle :deep(.customer-type-btn:not(.customer-type-btn--active)) {
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
}

.customer-menu-search {
  position: sticky;
  z-index: 2;
  background-color: rgb(var(--v-theme-surface));
  inset-block-start: 0;
}

.customer-detail-box {
  border: 1px solid rgba(var(--v-theme-primary), 0.22);
  background-color: rgba(var(--v-theme-primary), 0.04);
}

.customer-info-tile {
  border: 1px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.65));
  background-color: rgb(var(--v-theme-surface));
  block-size: 100%;
}
</style>
