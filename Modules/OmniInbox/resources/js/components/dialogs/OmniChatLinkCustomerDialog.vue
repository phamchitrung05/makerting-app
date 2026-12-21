<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại đồng bộ, chọn khách trùng SĐT, tìm thủ công
  hoặc tạo mới khách hàng CRM (`customers`) cho hội thoại OmniInbox.
  =====================================================================

  Hỗ trợ 3 trạng thái:
  - `ambiguous`: cảnh báo trùng nhiều khách cùng SĐT, liệt kê nút "Đồng bộ".
  - `search` / `not_found` / `missing_phone`: tìm tay trong CRM hoặc tạo mới.
  - `linked`: xem hồ sơ CRM đã gắn, so sánh trường lệch (`phone`/`address`),
  cập nhật sang CRM, chuyển khách khác hoặc gỡ liên kết.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `modelValue`, `conversation`, `mode`, `candidates`, `diffs`, `busy`.
  - OUTPUT: emit `update:modelValue`, `link`, `createAndLink`, `unlink`, `pushFields`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, shallowRef, watch } from 'vue'
import { omniInboxApi } from '../../services/omniInboxApi'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  conversation: {
    type: Object,
    default: null,
  },
  mode: {
    type: String,
    default: 'search',
  },
  candidates: {
    type: Array,
    default: () => [],
  },
  diffs: {
    type: Array,
    default: () => [],
  },
  busy: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits([
  'update:modelValue',
  'link',
  'createAndLink',
  'unlink',
  'pushFields',
])

const searchText = ref('')
const searchResults = ref([])
const searching = shallowRef(false)
const showCreateForm = shallowRef(false)
const showSwitchSearch = shallowRef(false)
const selectedDiffFields = ref([])

const createForm = reactive({
  name: '',
  brand_name: '',
  phone: '',
  address: '',
  note: '',
})

let searchTimer = null

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const linkedCustomer = computed(() => props.conversation?.crmCustomer || null)

const isDuplicateMode = computed(() => props.mode === 'ambiguous' && !linkedCustomer.value)

const displayedCandidates = computed(() => {
  if (searchText.value.trim() !== '')
    return searchResults.value

  if (isDuplicateMode.value && props.candidates.length > 0)
    return props.candidates

  return searchResults.value
})

const dialogTitle = computed(() => {
  if (linkedCustomer.value && !showSwitchSearch.value)
    return 'Khách hàng CRM đã liên kết'

  if (isDuplicateMode.value)
    return 'Chọn khách hàng trùng số điện thoại'

  return 'Đồng bộ khách hàng CRM'
})

const linkSourceLabel = computed(() => {
  const source = props.conversation?.customerLinkSource
  if (source === 'auto_phone')
    return 'Tự động khớp SĐT'
  if (source === 'created_from_chat')
    return 'Tạo từ box chat'
  if (source === 'manual')
    return 'Gắn thủ công'

  return ''
})

function prefillCreateForm() {
  createForm.name = props.conversation?.name || ''
  createForm.brand_name = ''
  createForm.phone = props.conversation?.rawPhone || ''
  createForm.address = props.conversation?.rawAddress || ''
  createForm.note = props.conversation?.rawNotes || ''
}

function formatDate(iso) {
  if (!iso)
    return '—'

  const d = new Date(iso)
  if (Number.isNaN(d.getTime()))
    return '—'

  return d.toLocaleDateString('vi-VN')
}

function formatCurrency(value) {
  if (value === null || value === undefined)
    return null

  return new Intl.NumberFormat('vi-VN').format(Math.round(Number(value) || 0)) + ' đ'
}

async function runSearch(query = '') {
  const convId = props.conversation?.id
  if (!convId)
    return

  searching.value = true
  try {
    const res = await omniInboxApi.listCustomerCandidates(convId, {
      search: query.trim(),
      limit: 20,
    })

    searchResults.value = Array.isArray(res?.items) ? res.items : []
  } catch {
    searchResults.value = []
  } finally {
    searching.value = false
  }
}

watch(() => props.modelValue, open => {
  if (!open)
    return

  searchText.value = ''
  showCreateForm.value = false
  showSwitchSearch.value = false
  selectedDiffFields.value = props.diffs.map(item => item.field)
  prefillCreateForm()

  if (!linkedCustomer.value && !isDuplicateMode.value)
    runSearch('')
})

watch(() => props.diffs, list => {
  selectedDiffFields.value = Array.isArray(list) ? list.map(item => item.field) : []
})

watch(searchText, val => {
  if (!isOpen.value)
    return

  if (searchTimer)
    clearTimeout(searchTimer)

  searchTimer = setTimeout(() => {
    runSearch(val)
  }, 250)
})

function openSwitchSearch() {
  showSwitchSearch.value = true
  showCreateForm.value = false
  searchText.value = ''
  runSearch('')
}

function submitCreate() {
  if (!createForm.name.trim())
    return

  emit('createAndLink', {
    name: createForm.name.trim(),
    brand_name: createForm.brand_name.trim() || null,
    phone: createForm.phone.trim() || null,
    address: createForm.address.trim() || null,
    note: createForm.note.trim() || null,
  })
}

function submitPushFields() {
  if (!selectedDiffFields.value.length)
    return

  emit('pushFields', [...selectedDiffFields.value])
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="640"
    scrollable
  >
    <VCard>
      <VCardTitle class="d-flex align-center justify-space-between px-5 py-4 border-b">
        <div class="d-flex align-center gap-2">
          <VIcon
            :icon="isDuplicateMode ? 'tabler-users' : 'tabler-user-check'"
            :color="isDuplicateMode ? 'warning' : 'primary'"
            size="22"
          />
          <span class="text-h6">{{ dialogTitle }}</span>
        </div>
        <IconBtn
          size="small"
          @click="isOpen = false"
        >
          <VIcon icon="tabler-x" />
        </IconBtn>
      </VCardTitle>

      <VCardText class="pa-5">
        <!-- Chế độ đã liên kết CRM -->
        <template v-if="linkedCustomer && !showSwitchSearch">
          <VCard
            variant="outlined"
            class="mb-4"
          >
            <VCardText class="d-flex flex-column gap-2 pa-4">
              <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                <div class="d-flex align-center gap-2">
                  <VChip
                    size="x-small"
                    color="success"
                    variant="tonal"
                    label
                  >
                    CRM #{{ linkedCustomer.id }}
                  </VChip>
                  <span class="text-subtitle-1 font-weight-medium text-high-emphasis">
                    {{ linkedCustomer.name }}
                  </span>
                  <VChip
                    v-if="linkedCustomer.brand_name"
                    size="x-small"
                    color="info"
                    variant="tonal"
                    prepend-icon="tabler-building-store"
                  >
                    {{ linkedCustomer.brand_name }}
                  </VChip>
                </div>
                <VChip
                  v-if="linkSourceLabel"
                  size="x-small"
                  color="primary"
                  variant="tonal"
                >
                  {{ linkSourceLabel }}
                </VChip>
              </div>

              <div class="text-body-2 text-medium-emphasis d-flex flex-wrap gap-x-4 gap-y-1">
                <span>
                  <VIcon
                    icon="tabler-phone"
                    size="15"
                    class="me-1"
                  />
                  {{ linkedCustomer.phone || 'Chưa có SĐT' }}
                </span>
                <span v-if="linkedCustomer.orders_count !== null">
                  <VIcon
                    icon="tabler-shopping-bag"
                    size="15"
                    class="me-1"
                  />
                  {{ linkedCustomer.orders_count }} đơn
                  <template v-if="formatCurrency(linkedCustomer.total_spent)">
                    • {{ formatCurrency(linkedCustomer.total_spent) }}
                  </template>
                </span>
                <span v-if="linkedCustomer.last_order">
                  Đơn gần nhất: {{ formatDate(linkedCustomer.last_order) }}
                </span>
              </div>

              <div
                v-if="linkedCustomer.address"
                class="text-body-2 text-medium-emphasis"
              >
                <VIcon
                  icon="tabler-map-pin"
                  size="15"
                  class="me-1"
                />
                {{ linkedCustomer.address }}
              </div>

              <div
                v-if="linkedCustomer.note"
                class="text-caption bg-var-theme-background rounded pa-2"
              >
                <strong>Ghi chú CRM:</strong> {{ linkedCustomer.note }}
              </div>

              <div class="d-flex flex-wrap gap-2 mt-2">
                <VBtn
                  size="small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-external-link"
                  :to="{ name: 'admin-customer-edit-id', params: { id: linkedCustomer.id } }"
                >
                  Mở hồ sơ khách
                </VBtn>
                <VBtn
                  size="small"
                  variant="tonal"
                  color="secondary"
                  prepend-icon="tabler-switch-horizontal"
                  @click="openSwitchSearch"
                >
                  Đổi khách khác
                </VBtn>
                <VBtn
                  size="small"
                  variant="text"
                  color="error"
                  prepend-icon="tabler-unlink"
                  :loading="busy"
                  @click="emit('unlink')"
                >
                  Gỡ liên kết
                </VBtn>
              </div>
            </VCardText>
          </VCard>

          <!-- Trường dữ liệu khác nhau giữa box chat và CRM -->
          <VAlert
            v-if="diffs.length > 0"
            type="info"
            variant="tonal"
            class="mb-2"
          >
            <div class="text-body-2 font-weight-medium mb-2">
              Phát hiện thông tin khác nhau giữa box chat và CRM. Chọn trường muốn cập nhật sang CRM:
            </div>
            <div
              v-for="diff in diffs"
              :key="diff.field"
              class="d-flex align-start gap-2 mb-1"
            >
              <VCheckbox
                v-model="selectedDiffFields"
                :value="diff.field"
                density="compact"
                hide-details
                class="mt-0"
              />
              <div class="text-caption pt-1">
                <strong>{{ diff.label }}:</strong>
                CRM <code>{{ diff.crm_value }}</code>
                → Chat <code>{{ diff.chat_value }}</code>
              </div>
            </div>
            <div class="mt-3">
              <VBtn
                size="small"
                color="primary"
                :disabled="selectedDiffFields.length === 0"
                :loading="busy"
                prepend-icon="tabler-upload"
                @click="submitPushFields"
              >
                Cập nhật sang CRM
              </VBtn>
            </div>
          </VAlert>
        </template>

        <!-- Chế độ trùng nhiều / tìm thủ công / tạo mới -->
        <template v-else>
          <VAlert
            v-if="isDuplicateMode"
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            Có <strong>{{ candidates.length }}</strong> khách hàng CRM trùng số điện thoại
            <strong>{{ conversation?.rawPhone }}</strong>. Hãy chọn đúng khách hàng để đồng bộ.
          </VAlert>

          <VAlert
            v-else-if="mode === 'not_found'"
            type="info"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            Không tìm thấy khách CRM khớp SĐT <strong>{{ conversation?.rawPhone }}</strong>. Bạn có thể tìm thủ công hoặc tạo khách hàng mới.
          </VAlert>

          <VAlert
            v-else-if="mode === 'missing_phone'"
            type="info"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            Liên hệ chưa có SĐT hợp lệ (hoặc là số <code>000...</code>) để tự khớp. Bạn có thể tìm theo tên hoặc tạo khách mới.
          </VAlert>

          <div class="d-flex align-center gap-2 mb-3">
            <AppTextField
              v-model="searchText"
              placeholder="Tìm khách CRM theo tên, SĐT, địa chỉ..."
              prepend-inner-icon="tabler-search"
              density="compact"
              clearable
              hide-details
              class="flex-grow-1"
            />
            <VBtn
              size="small"
              :variant="showCreateForm ? 'tonal' : 'outlined'"
              :color="showCreateForm ? 'secondary' : 'primary'"
              :prepend-icon="showCreateForm ? 'tabler-x' : 'tabler-user-plus'"
              class="flex-shrink-0"
              @click="showCreateForm = !showCreateForm"
            >
              {{ showCreateForm ? 'Đóng' : 'Tạo mới' }}
            </VBtn>
          </div>

          <!-- Form tạo khách hàng CRM mới -->
          <VCard
            v-if="showCreateForm"
            variant="outlined"
            class="mb-4"
          >
            <VCardText class="pa-4">
              <div class="text-subtitle-2 mb-3">
                Tạo khách hàng CRM mới từ box chat
              </div>
              <VForm
                class="d-flex flex-column gap-3"
                @submit.prevent="submitCreate"
              >
                <AppTextField
                  v-model="createForm.name"
                  label="Tên khách hàng"
                  placeholder="Nhập tên người liên hệ (VD: Chị Thùy)..."
                  required
                />
                <AppTextField
                  v-model="createForm.brand_name"
                  label="Thương hiệu / Tên quán"
                  placeholder="VD: Ship Coffee"
                />
                <AppTextField
                  v-model="createForm.phone"
                  label="Số điện thoại"
                  placeholder="09xx..."
                />
                <AppTextField
                  v-model="createForm.address"
                  label="Địa chỉ"
                  placeholder="Địa chỉ giao hàng..."
                />
                <AppTextField
                  v-model="createForm.note"
                  label="Ghi chú"
                  placeholder="Ghi chú khách hàng..."
                />
                <div class="d-flex justify-end gap-2">
                  <VBtn
                    size="small"
                    variant="tonal"
                    color="secondary"
                    @click="showCreateForm = false"
                  >
                    Hủy
                  </VBtn>
                  <VBtn
                    type="submit"
                    size="small"
                    color="primary"
                    :loading="busy"
                    :disabled="!createForm.name.trim()"
                  >
                    Tạo &amp; đồng bộ
                  </VBtn>
                </div>
              </VForm>
            </VCardText>
          </VCard>

          <!-- Danh sách ứng viên -->
          <div
            v-if="searching"
            class="text-center py-6"
          >
            <VProgressCircular
              indeterminate
              color="primary"
              size="28"
            />
          </div>

          <div
            v-else-if="displayedCandidates.length === 0"
            class="text-center py-6 text-body-2 text-medium-emphasis"
          >
            Không có khách hàng CRM phù hợp.
          </div>

          <div
            v-else
            class="d-flex flex-column gap-2"
          >
            <VCard
              v-for="item in displayedCandidates"
              :key="item.id"
              variant="outlined"
            >
              <VCardText class="d-flex align-start justify-space-between gap-3 pa-3">
                <div class="min-w-0">
                  <div class="d-flex align-center flex-wrap gap-2 mb-1">
                    <VChip
                      size="x-small"
                      color="primary"
                      variant="tonal"
                      label
                    >
                      #{{ item.id }}
                    </VChip>
                    <span class="text-subtitle-2 font-weight-medium text-high-emphasis">
                      {{ item.name }}
                    </span>
                    <VChip
                      v-if="item.brand_name"
                      size="x-small"
                      color="info"
                      variant="tonal"
                      prepend-icon="tabler-building-store"
                    >
                      {{ item.brand_name }}
                    </VChip>
                    <VChip
                      v-if="!item.is_active"
                      size="x-small"
                      color="secondary"
                      variant="tonal"
                    >
                      Ngưng HĐ
                    </VChip>
                  </div>

                  <div class="text-caption text-medium-emphasis d-flex flex-wrap gap-x-3 gap-y-1">
                    <span>
                      <VIcon
                        icon="tabler-phone"
                        size="13"
                        class="me-1"
                      />
                      {{ item.phone || 'Chưa có SĐT' }}
                    </span>
                    <span v-if="item.orders_count !== null">
                      {{ item.orders_count }} đơn
                    </span>
                    <span v-if="item.last_order">
                      Gần nhất: {{ formatDate(item.last_order) }}
                    </span>
                  </div>

                  <div
                    v-if="item.address"
                    class="text-caption text-medium-emphasis mt-1"
                  >
                    <VIcon
                      icon="tabler-map-pin"
                      size="13"
                      class="me-1"
                    />
                    {{ item.address }}
                  </div>

                  <div
                    v-if="item.note"
                    class="text-caption text-medium-emphasis mt-1"
                  >
                    <VIcon
                      icon="tabler-note"
                      size="13"
                      class="me-1"
                    />
                    {{ item.note }}
                  </div>
                </div>

                <VBtn
                  size="small"
                  color="primary"
                  variant="tonal"
                  class="flex-shrink-0"
                  :loading="busy"
                  :disabled="linkedCustomer?.id === item.id"
                  @click="emit('link', item.id)"
                >
                  {{ linkedCustomer?.id === item.id ? 'Đang gắn' : 'Đồng bộ' }}
                </VBtn>
              </VCardText>
            </VCard>
          </div>
        </template>
      </VCardText>
    </VCard>
  </VDialog>
</template>
