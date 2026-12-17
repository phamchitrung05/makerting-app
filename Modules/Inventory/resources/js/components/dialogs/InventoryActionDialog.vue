<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog thao tác Nhập kho / Xuất kho / Kiểm kê / Ngưỡng cảnh báo (`InventoryActionDialog`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, shallowRef, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { INVENTORY_ACTION_META, formatInventoryNumber } from '../../data/inventoryStaticData'
import { useInventoryStore } from '../../stores/inventory'

defineOptions({ name: 'InventoryActionDialog' })

const props = defineProps({
  item: { type: Object, default: null },
  actionMode: { type: String, default: 'import' },
})

const emit = defineEmits(['updated'])

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useInventoryStore()
const formId = useId()
const formRef = ref(null)

const quantity = shallowRef(100)
const targetOnHand = shallowRef(0)
const threshold = shallowRef(10)
const note = shallowRef('')
const saving = shallowRef(false)
const errors = ref({})

const meta = computed(() => INVENTORY_ACTION_META[props.actionMode] || INVENTORY_ACTION_META.import)

const previewOnHand = computed(() => {
  const current = Number(props.item?.on_hand_qty ?? 0)
  const qty = Math.max(0, Math.round(Number(quantity.value || 0)))

  if (props.actionMode === 'import')
    return current + qty
  if (props.actionMode === 'export')
    return current - qty
  if (props.actionMode === 'adjust')
    return Math.max(0, Math.round(Number(targetOnHand.value || 0)))

  return current
})

const previewAvailable = computed(() => previewOnHand.value - Number(props.item?.reserved_qty ?? 0))

function requestClose() {
  if (!saving.value)
    isOpen.value = false
}

function resetAfterLeave() {
  if (isOpen.value)
    return

  errors.value = {}
  note.value = ''
}

async function handleSubmit() {
  const check = await formRef.value?.validate()
  if ((check && !check.valid) || !props.item?.id)
    return

  errors.value = {}
  saving.value = true

  try {
    let payload = {}
    if (props.actionMode === 'import' || props.actionMode === 'export') {
      payload = {
        quantity: Math.round(Number(quantity.value || 0)),
        note: note.value.trim() || null,
      }
    } else if (props.actionMode === 'adjust') {
      payload = {
        on_hand_qty: Math.round(Number(targetOnHand.value || 0)),
        note: note.value.trim(),
      }
    } else {
      payload = {
        low_stock_threshold: Math.max(0, Math.round(Number(threshold.value || 0))),
      }
    }

    const updated = await store.applyAction(props.actionMode, props.item.id, payload)

    snackbar.success(`Đã cập nhật tồn kho ${props.item.product_name}`)
    emit('updated', updated)
    isOpen.value = false
  } catch (error) {
    errors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    saving.value = false
  }
}

watch(isOpen, open => {
  if (!open || !props.item)
    return

  errors.value = {}
  quantity.value = 100
  targetOnHand.value = Number(props.item.on_hand_qty ?? 0)
  threshold.value = Number(props.item.low_stock_threshold ?? 10)
  note.value = ''
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="580"
    scrollable
    :persistent="saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :title="meta.title"
      :subtitle="item ? `${item.product_name}${item.variant_name ? ` (${item.variant_name})` : ''}` : ''"
      :close-disabled="saving"
      @close="requestClose"
    >
      <VCardText>
        <VAlert
          v-if="item"
          :color="meta.color"
          variant="tonal"
          class="mb-4"
        >
          <div class="d-flex flex-wrap justify-space-between gap-2 text-body-2">
            <span>Thực tế: <strong>{{ formatInventoryNumber(item.on_hand_qty) }}</strong> → <strong>{{ formatInventoryNumber(previewOnHand) }}</strong> {{ item.unit }}</span>
            <span>Giữ chỗ đơn: <strong>{{ formatInventoryNumber(item.reserved_qty) }}</strong></span>
            <span>Khả dụng sau: <strong :class="previewAvailable < 0 ? 'text-error' : ''">{{ formatInventoryNumber(previewAvailable) }}</strong> {{ item.unit }}</span>
          </div>
        </VAlert>

        <VForm
          :id="formId"
          ref="formRef"
          @submit.prevent="handleSubmit"
        >
          <VRow>
            <VCol
              v-if="actionMode === 'import' || actionMode === 'export'"
              cols="12"
            >
              <AppTextField
                v-model.number="quantity"
                type="number"
                min="1"
                step="1"
                :label="actionMode === 'import' ? 'Số lượng nhập thêm' : 'Số lượng xuất kho'"
                :suffix="item?.unit || 'cái'"
                :disabled="saving"
                :rules="[
                  v => (Number(v) >= 1 && Number.isInteger(Number(v))) || 'Số lượng phải là số nguyên >= 1',
                  v => actionMode !== 'export' || Number(v) <= Number(item?.available_qty ?? 0) || 'Không thể xuất vượt quá tồn khả dụng',
                ]"
                :error-messages="errors.quantity"
              />
            </VCol>

            <VCol
              v-else-if="actionMode === 'adjust'"
              cols="12"
            >
              <AppTextField
                v-model.number="targetOnHand"
                type="number"
                min="0"
                step="1"
                label="Số lượng thực tế kiểm kê được"
                :suffix="item?.unit || 'cái'"
                :disabled="saving"
                :rules="[
                  v => (Number(v) >= 0 && Number.isInteger(Number(v))) || 'Số lượng phải là số nguyên >= 0',
                  v => Number(v) >= Number(item?.reserved_qty ?? 0) || 'Không thể nhỏ hơn lượng đang giữ chỗ cho đơn hàng',
                ]"
                :error-messages="errors.on_hand_qty"
              />
            </VCol>

            <VCol
              v-else
              cols="12"
            >
              <AppTextField
                v-model.number="threshold"
                type="number"
                min="0"
                step="1"
                label="Ngưỡng cảnh báo sắp hết hàng"
                :suffix="item?.unit || 'cái'"
                :disabled="saving"
                :error-messages="errors.low_stock_threshold"
              />
            </VCol>

            <VCol
              v-if="actionMode !== 'threshold'"
              cols="12"
            >
              <AppTextarea
                v-model="note"
                :label="actionMode === 'adjust' ? 'Lý do kiểm kê / chênh lệch *' : 'Ghi chú (nhà cung cấp, phiếu nhập/hỏng...)'"
                rows="3"
                auto-grow
                maxlength="500"
                :disabled="saving"
                :rules="actionMode === 'adjust' ? [v => !!(v && v.trim()) || 'Vui lòng nhập lý do kiểm kê'] : []"
                :error-messages="errors.note"
              />
            </VCol>
          </VRow>
        </VForm>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="saving"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            variant="flat"
            :color="meta.color"
            :prepend-icon="meta.icon"
            :loading="saving"
          >
            {{ meta.buttonText }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
