<!--
  =====================================================================
  CHỨC NĂNG FILE: Component Field Repeater dùng chung toàn hệ thống (`AppRepeaterField`).
  =====================================================================

  Cho phép lặp động một mảng phần tử (`v-model`) với các thao tác chuẩn:
  thêm dòng mới từ `defaultItem`, xóa dòng (có kiểm soát `minItems`),
  đổi thứ tự lên/xuống (`reorderable`), giới hạn `maxItems`, hiển thị
  trạng thái rỗng và lỗi validation cấp trường. Sử dụng scoped slot
  `#default` để mỗi module tự đặt `AppTextField`, `AppSelect`, `MediaSlotField`...

  Tuân thủ `docs/architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` §2, §3.4, §7.4.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - canAdd / canRemove / normalizedErrors (computed): điều kiện nút và lỗi.
  - getRowKey(item, index): tạo key ổn định giúp giữ focus khi sắp xếp/xóa dòng.
  - buildNewItem(): clone sâu `defaultItem` (hoặc gọi factory function).
  - addItem() / removeItem(index) / moveItem(from, to) / duplicateItem(index):
  cập nhật mảng `modelValue` bất biến và emit sự kiện tương ứng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `modelValue` (Array), `label`, `subtitle`, `defaultItem`, `minItems`,
  `maxItems`, `addLabel`, `emptyText`, `itemKey`, `reorderable`,
  `showIndex`, `disabled`, `readonly`, `errorMessages`.
  - OUTPUT: `update:modelValue`, `add`, `remove`, `reorder`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  label: { type: String, default: '' },
  subtitle: { type: String, default: '' },
  defaultItem: {
    type: [Function, Object, String, Number, Boolean],
    default: () => ({}),
  },
  minItems: { type: Number, default: 0 },
  maxItems: { type: [Number, null], default: null },
  addLabel: { type: String, default: 'Thêm dòng' },
  emptyText: { type: String, default: 'Chưa có mục nào.' },
  itemKey: { type: String, default: '' },
  reorderable: { type: Boolean, default: true },
  showIndex: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
  readonly: { type: Boolean, default: false },
  errorMessages: { type: [String, Array], default: '' },
})

const emit = defineEmits(['add', 'remove', 'reorder'])

defineOptions({ name: 'AppRepeaterField' })

const items = defineModel({ type: Array, default: () => [] })

const objectKeys = new WeakMap()
let keySequence = 0

const totalItems = computed(() => (Array.isArray(items.value) ? items.value.length : 0))

const effectiveMax = computed(() => {
  const raw = Number(props.maxItems)

  return Number.isFinite(raw) && raw > 0 ? raw : null
})

const isLocked = computed(() => props.disabled || props.readonly)

const canAdd = computed(() => {
  if (isLocked.value)
    return false

  return effectiveMax.value === null || totalItems.value < effectiveMax.value
})

const canRemove = computed(() => {
  if (isLocked.value)
    return false

  return totalItems.value > Math.max(0, Number(props.minItems) || 0)
})

const normalizedErrors = computed(() => {
  if (Array.isArray(props.errorMessages))
    return props.errorMessages.filter(Boolean)

  return props.errorMessages ? [String(props.errorMessages)] : []
})

/**
 * CHỨC NĂNG: Trả về key ổn định cho từng phần tử trong `v-for` (ưu tiên `props.itemKey`,
 * sau đó dùng `WeakMap` theo object reference để tránh mất focus khi di chuyển dòng).
 * INPUT: item (any), index (number). OUTPUT: string|number.
 */
function getRowKey(item, index) {
  if (props.itemKey && item && typeof item === 'object' && item[props.itemKey] !== undefined && item[props.itemKey] !== null)
    return item[props.itemKey]

  if (item && typeof item === 'object') {
    if (!objectKeys.has(item)) {
      keySequence += 1
      objectKeys.set(item, `rep-row-${keySequence}`)
    }

    return objectKeys.get(item)
  }

  return `rep-prim-${index}`
}

/**
 * CHỨC NĂNG: Tạo bản sao dữ liệu mới từ `props.defaultItem` (hỗ trợ function hoặc object).
 * INPUT: không. OUTPUT: any.
 */
function buildNewItem() {
  if (typeof props.defaultItem === 'function')
    return props.defaultItem()

  if (props.defaultItem && typeof props.defaultItem === 'object')
    return JSON.parse(JSON.stringify(props.defaultItem))

  return props.defaultItem
}

/**
 * CHỨC NĂNG: Thêm một dòng mới vào cuối danh sách `items` và phát sự kiện `add`.
 * INPUT: không. OUTPUT: void.
 * SIDE EFFECT: cập nhật `items.value` và emit `add(newItem, newIndex)`.
 */
function addItem() {
  if (!canAdd.value)
    return

  const current = Array.isArray(items.value) ? [...items.value] : []
  const created = buildNewItem()

  current.push(created)
  items.value = current
  emit('add', created, current.length - 1)
}

/**
 * CHỨC NĂNG: Xóa phần tử tại vị trí `index` nếu chưa chạm ngưỡng `minItems`.
 * INPUT: index (number). OUTPUT: void.
 * SIDE EFFECT: cập nhật `items.value` và emit `remove(removedItem, index)`.
 */
function removeItem(index) {
  if (!canRemove.value)
    return

  const current = Array.isArray(items.value) ? [...items.value] : []
  if (index < 0 || index >= current.length)
    return

  const [removed] = current.splice(index, 1)

  items.value = current
  emit('remove', removed, index)
}

/**
 * CHỨC NĂNG: Đổi vị trí phần tử từ `fromIndex` sang `toIndex`.
 * INPUT: fromIndex (number), toIndex (number). OUTPUT: void.
 * SIDE EFFECT: cập nhật `items.value` và emit `reorder(fromIndex, toIndex)`.
 */
function moveItem(fromIndex, toIndex) {
  if (isLocked.value || !props.reorderable)
    return

  const current = Array.isArray(items.value) ? [...items.value] : []
  if (fromIndex < 0 || toIndex < 0 || fromIndex >= current.length || toIndex >= current.length || fromIndex === toIndex)
    return

  const [moved] = current.splice(fromIndex, 1)

  current.splice(toIndex, 0, moved)
  items.value = current
  emit('reorder', fromIndex, toIndex)
}

/**
 * CHỨC NĂNG: Nhân bản một dòng hiện có ngay bên dưới vị trí `index`.
 * INPUT: index (number). OUTPUT: void.
 * SIDE EFFECT: chèn bản sao vào `items.value` nếu chưa vượt `maxItems`.
 */
function duplicateItem(index) {
  if (!canAdd.value)
    return

  const current = Array.isArray(items.value) ? [...items.value] : []
  if (index < 0 || index >= current.length)
    return

  const source = current[index]
  const cloned = source && typeof source === 'object' ? JSON.parse(JSON.stringify(source)) : source

  current.splice(index + 1, 0, cloned)
  items.value = current
  emit('add', cloned, index + 1)
}
</script>

<template>
  <div class="app-repeater-field">
    <slot
      name="header"
      :total="totalItems"
      :can-add="canAdd"
      :add="addItem"
    >
      <div
        v-if="label || subtitle || $slots['header-append']"
        class="d-flex flex-wrap justify-space-between align-center gap-2 mb-3"
      >
        <div>
          <VLabel
            v-if="label"
            class="text-body-2 font-weight-medium text-high-emphasis"
          >
            {{ label }}
          </VLabel>
          <div
            v-if="subtitle"
            class="text-caption text-medium-emphasis mt-1"
          >
            {{ subtitle }}
          </div>
        </div>

        <slot
          name="header-append"
          :total="totalItems"
          :can-add="canAdd"
          :add="addItem"
        />
      </div>
    </slot>

    <div
      v-if="!totalItems"
      class="pa-4 rounded border text-body-2 text-medium-emphasis"
    >
      <slot name="empty">
        {{ emptyText }}
      </slot>
    </div>

    <div
      v-else
      class="d-flex flex-column gap-3"
    >
      <div
        v-for="(item, index) in items"
        :key="getRowKey(item, index)"
        class="pa-3 rounded border app-repeater-field__row"
      >
        <div class="d-flex align-start gap-3">
          <div class="flex-grow-1 app-repeater-field__content">
            <div
              v-if="showIndex"
              class="text-caption font-weight-medium text-medium-emphasis mb-2"
            >
              #{{ index + 1 }}
            </div>

            <slot
              :item="item"
              :index="index"
              :total="totalItems"
              :can-remove="canRemove"
              :can-move-up="reorderable && !isLocked && index > 0"
              :can-move-down="reorderable && !isLocked && index < totalItems - 1"
              :remove="() => removeItem(index)"
              :move-up="() => moveItem(index, index - 1)"
              :move-down="() => moveItem(index, index + 1)"
              :duplicate="() => duplicateItem(index)"
              :disabled="disabled"
              :readonly="readonly"
            />
          </div>

          <div
            v-if="!isLocked"
            class="d-flex align-center gap-1 flex-shrink-0 pt-1"
          >
            <template v-if="reorderable && totalItems > 1">
              <IconBtn
                size="small"
                :disabled="index === 0"
                aria-label="Di chuyển lên"
                @click="moveItem(index, index - 1)"
              >
                <VIcon
                  icon="tabler-arrow-up"
                  size="18"
                />
                <VTooltip activator="parent">
                  Lên trên
                </VTooltip>
              </IconBtn>

              <IconBtn
                size="small"
                :disabled="index === totalItems - 1"
                aria-label="Di chuyển xuống"
                @click="moveItem(index, index + 1)"
              >
                <VIcon
                  icon="tabler-arrow-down"
                  size="18"
                />
                <VTooltip activator="parent">
                  Xuống dưới
                </VTooltip>
              </IconBtn>
            </template>

            <IconBtn
              v-if="canRemove"
              size="small"
              color="error"
              aria-label="Xóa dòng"
              @click="removeItem(index)"
            >
              <VIcon
                icon="tabler-trash"
                size="18"
              />
              <VTooltip activator="parent">
                Xóa dòng
              </VTooltip>
            </IconBtn>
          </div>
        </div>
      </div>
    </div>

    <div
      v-if="normalizedErrors.length"
      class="text-caption text-error mt-2"
    >
      {{ normalizedErrors[0] }}
    </div>

    <div
      v-if="!isLocked"
      class="mt-3"
    >
      <slot
        name="footer"
        :total="totalItems"
        :can-add="canAdd"
        :add="addItem"
      >
        <VBtn
          variant="tonal"
          color="primary"
          size="small"
          prepend-icon="tabler-plus"
          :disabled="!canAdd"
          @click="addItem"
        >
          {{ addLabel }}
        </VBtn>
      </slot>
    </div>
  </div>
</template>

<style scoped>
.app-repeater-field__content {
  min-inline-size: 0;
}
</style>
