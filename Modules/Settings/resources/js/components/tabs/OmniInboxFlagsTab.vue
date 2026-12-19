<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Danh mục Cờ" trong trang Cài đặt OmniInbox
  (`OmniInboxFlagsTab.vue`) — bố cục lưới thẻ gọn gàng kèm lọc/tìm kiếm.
  =====================================================================

  Hiển thị tập trung 3 nhóm cờ để Admin bật/tắt nhanh và lập trình viên
  tra cứu trong 1 màn hình:
  1. Cờ công tắc chính sách (bật/tắt được, lưới 2 cột).
  2. Cờ đầu ra JSON — Output Contract (chỉ xem / khóa, lưới 3 cột).
  3. Cờ trạng thái & ngữ cảnh chạy — Runtime / State (chỉ xem / khóa, lưới 3 cột).

  CÁC HÀM/COMPUTED TRONG FILE:
  - matchesQuery(): lọc metadata cờ theo từ khóa tìm kiếm.
  - filteredPolicyFlags / filteredOutputFlags / filteredRuntimeFlags: danh sách cờ theo bộ lọc hiện tại.
  - enabledPolicyCount / groupFilters: đếm nhanh số cờ đang bật và bộ lọc nhóm.
  - handleToggle(): phát sự kiện bật/tắt 1 cờ công tắc về tab cha.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `policyFlags` (Object), `configSummaries` (Object), `loading` (Boolean).
  - OUTPUT: emit `updatePolicyFlag` ({ key, value }) và `openFlagConfig` (key).
  =====================================================================
-->
<script setup>
import { computed, shallowRef } from 'vue'
import {
  OUTPUT_FLAG_ITEMS,
  POLICY_FLAG_ITEMS,
  RUNTIME_FLAG_ITEMS,
} from '../../data/omniInboxFlagsStaticData'

const props = defineProps({
  policyFlags: {
    type: Object,
    required: true,
  },
  configSummaries: {
    type: Object,
    default: () => ({}),
  },
  loading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['updatePolicyFlag', 'openFlagConfig'])

defineOptions({ name: 'OmniInboxFlagsTab' })

const selectedGroup = shallowRef('all')
const searchQuery = shallowRef('')

const normalizedQuery = computed(() => String(searchQuery.value || '').trim().toLowerCase())

/**
 * CHỨC NĂNG: Kiểm tra 1 mục cờ có khớp từ khóa tìm kiếm hiện tại hay không.
 * INPUT: Object item. OUTPUT: boolean.
 */
function matchesQuery(item) {
  const q = normalizedQuery.value
  if (!q)
    return true

  return [item.key, item.label, item.description, item.source, item.type, item.values, item.layerLabel]
    .filter(Boolean)
    .some(val => String(val).toLowerCase().includes(q))
}

const filteredPolicyFlags = computed(() => POLICY_FLAG_ITEMS.filter(matchesQuery))
const filteredOutputFlags = computed(() => OUTPUT_FLAG_ITEMS.filter(matchesQuery))
const filteredRuntimeFlags = computed(() => RUNTIME_FLAG_ITEMS.filter(matchesQuery))

const enabledPolicyCount = computed(() =>
  POLICY_FLAG_ITEMS.filter(item => Boolean(props.policyFlags[item.key])).length,
)

const groupFilters = computed(() => [
  { key: 'all', label: 'Tất cả', count: POLICY_FLAG_ITEMS.length + OUTPUT_FLAG_ITEMS.length + RUNTIME_FLAG_ITEMS.length },
  { key: 'policy', label: 'Công tắc', count: POLICY_FLAG_ITEMS.length },
  { key: 'output', label: 'Đầu ra JSON', count: OUTPUT_FLAG_ITEMS.length },
  { key: 'runtime', label: 'Runtime', count: RUNTIME_FLAG_ITEMS.length },
])

const showPolicy = computed(() => (selectedGroup.value === 'all' || selectedGroup.value === 'policy') && filteredPolicyFlags.value.length > 0)
const showOutput = computed(() => (selectedGroup.value === 'all' || selectedGroup.value === 'output') && filteredOutputFlags.value.length > 0)
const showRuntime = computed(() => (selectedGroup.value === 'all' || selectedGroup.value === 'runtime') && filteredRuntimeFlags.value.length > 0)
const hasAnyMatch = computed(() => showPolicy.value || showOutput.value || showRuntime.value)

/**
 * CHỨC NĂNG: Emit sự kiện cập nhật giá trị bật/tắt của 1 cờ chính sách về tab cha.
 * INPUT: string key, boolean value. OUTPUT: void.
 */
function handleToggle(key, value) {
  emit('updatePolicyFlag', { key, value: Boolean(value) })
}
</script>

<template>
  <div class="d-flex flex-column gap-5">
    <!-- Thanh lọc nhanh theo nhóm & tìm kiếm mã cờ -->
    <VCard :loading="props.loading">
      <VCardText class="py-3 px-4">
        <div class="d-flex flex-wrap align-center justify-space-between gap-3">
          <div class="d-flex flex-wrap align-center gap-2">
            <VChip
              v-for="chip in groupFilters"
              :key="chip.key"
              size="small"
              :color="selectedGroup === chip.key ? 'primary' : 'secondary'"
              :variant="selectedGroup === chip.key ? 'flat' : 'tonal'"
              label
              class="cursor-pointer"
              @click="selectedGroup = chip.key"
            >
              {{ chip.label }} ({{ chip.count }})
            </VChip>
          </div>

          <AppTextField
            v-model="searchQuery"
            placeholder="Tìm mã cờ, ý nghĩa, file nguồn..."
            prepend-inner-icon="tabler-search"
            clearable
            density="compact"
            hide-details
            class="flags-search-field"
          />
        </div>
      </VCardText>
    </VCard>

    <!-- Nhóm 1: Cờ công tắc chính sách (bật / tắt được — lưới 2 cột) -->
    <VCard v-if="showPolicy">
      <VCardItem class="py-3 px-4">
        <template #title>
          <div class="d-flex align-center gap-2 text-subtitle-1 font-weight-semibold">
            <VIcon
              icon="tabler-toggle-right"
              size="18"
              color="primary"
            />
            Cờ công tắc chính sách
          </div>
        </template>
        <template #subtitle>
          Cho phép bật/tắt trên UI và lưu cùng nút Lưu cài đặt OmniInbox
        </template>
        <template #append>
          <VChip
            size="x-small"
            color="success"
            variant="tonal"
            label
          >
            {{ enabledPolicyCount }}/{{ POLICY_FLAG_ITEMS.length }} đang bật
          </VChip>
        </template>
      </VCardItem>

      <VDivider />

      <VCardText class="pa-4">
        <VRow dense>
          <VCol
            v-for="item in filteredPolicyFlags"
            :key="item.key"
            cols="12"
            md="6"
          >
            <div
              class="flags-tile flags-tile--editable h-100 rounded border pa-3 d-flex flex-column justify-space-between gap-2"
              :class="{ 'flags-tile--active': Boolean(props.policyFlags[item.key]) }"
            >
              <div>
                <div class="d-flex align-center justify-space-between gap-2 mb-1">
                  <div class="d-flex align-center flex-wrap gap-2 min-w-0">
                    <code class="text-body-2 font-weight-semibold text-primary text-truncate">{{ item.key }}</code>
                    <VChip
                      size="x-small"
                      color="secondary"
                      variant="tonal"
                      label
                    >
                      {{ item.scope }}
                    </VChip>
                  </div>
                  <div class="d-flex align-center gap-1 flex-shrink-0">
                    <IconBtn
                      v-if="item.hasConfig"
                      size="small"
                      color="secondary"
                      :disabled="!Boolean(props.policyFlags[item.key])"
                      :title="Boolean(props.policyFlags[item.key]) ? 'Cấu hình chi tiết' : 'Bật cờ để cấu hình'"
                      :aria-label="`Cấu hình ${item.label}`"
                      @click="emit('openFlagConfig', item.key)"
                    >
                      <VIcon
                        icon="tabler-settings"
                        size="18"
                      />
                    </IconBtn>
                    <VSwitch
                      :model-value="Boolean(props.policyFlags[item.key])"
                      color="primary"
                      hide-details
                      density="compact"
                      :aria-label="item.label"
                      @update:model-value="val => handleToggle(item.key, val)"
                    />
                  </div>
                </div>

                <div class="text-body-2 font-weight-medium text-high-emphasis">
                  {{ item.label }}
                </div>
                <div class="text-caption text-medium-emphasis mt-1">
                  {{ item.description }}
                </div>
                <div
                  v-if="props.configSummaries[item.key]"
                  class="text-caption mt-2"
                  :class="Boolean(props.policyFlags[item.key]) ? 'text-primary' : 'text-disabled'"
                >
                  {{ props.configSummaries[item.key] }}
                </div>
              </div>

              <div class="flags-source text-caption text-disabled text-truncate">
                {{ item.source }}
              </div>
            </div>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Nhóm 2: Cờ đầu ra JSON — Output Contract (chỉ xem — lưới 3 cột) -->
    <VCard v-if="showOutput">
      <VCardItem class="py-3 px-4">
        <template #title>
          <div class="d-flex align-center gap-2 text-subtitle-1 font-weight-semibold">
            <VIcon
              icon="tabler-braces"
              size="18"
              color="info"
            />
            Cờ đầu ra JSON (Output Contract)
          </div>
        </template>
        <template #subtitle>
          Ép chung qua overrideOutputSchema cho mọi Agent Tư vấn (gốc &amp; bản sao)
        </template>
        <template #append>
          <VChip
            size="x-small"
            color="secondary"
            variant="tonal"
            prepend-icon="tabler-lock"
            label
          >
            Chỉ xem
          </VChip>
        </template>
      </VCardItem>

      <VDivider />

      <VCardText class="pa-4">
        <VRow dense>
          <VCol
            v-for="item in filteredOutputFlags"
            :key="item.key"
            cols="12"
            md="6"
            lg="4"
          >
            <div class="flags-tile flags-tile--locked h-100 rounded border pa-3 d-flex flex-column justify-space-between gap-2">
              <div>
                <div class="d-flex align-center justify-space-between gap-2 mb-1">
                  <code class="text-body-2 font-weight-medium text-high-emphasis text-truncate">{{ item.key }}</code>
                  <VChip
                    size="x-small"
                    :color="item.layerColor"
                    variant="tonal"
                    label
                    class="flex-shrink-0"
                  >
                    {{ item.layerLabel }}
                  </VChip>
                </div>

                <div class="d-flex align-center gap-2 mb-1">
                  <code class="flags-type-pill text-caption text-medium-emphasis">{{ item.type }}</code>
                  <span class="text-body-2 font-weight-medium text-high-emphasis text-truncate">
                    {{ item.label }}
                  </span>
                </div>

                <div class="text-caption text-medium-emphasis">
                  {{ item.description }}
                </div>
              </div>

              <div class="flags-source text-caption text-disabled text-truncate">
                {{ item.source }}
              </div>
            </div>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Nhóm 3: Cờ trạng thái & ngữ cảnh chạy — Runtime / State (chỉ xem — lưới 3 cột) -->
    <VCard v-if="showRuntime">
      <VCardItem class="py-3 px-4">
        <template #title>
          <div class="d-flex align-center gap-2 text-subtitle-1 font-weight-semibold">
            <VIcon
              icon="tabler-activity"
              size="18"
              color="secondary"
            />
            Cờ trạng thái &amp; ngữ cảnh chạy (Runtime)
          </div>
        </template>
        <template #subtitle>
          Hệ thống tự tính từ Database và phiên chạy hiện tại, không chỉnh ở Cài đặt chung
        </template>
        <template #append>
          <VChip
            size="x-small"
            color="secondary"
            variant="tonal"
            prepend-icon="tabler-lock"
            label
          >
            Chỉ xem
          </VChip>
        </template>
      </VCardItem>

      <VDivider />

      <VCardText class="pa-4">
        <VRow dense>
          <VCol
            v-for="item in filteredRuntimeFlags"
            :key="item.key"
            cols="12"
            md="6"
            lg="4"
          >
            <div class="flags-tile flags-tile--locked h-100 rounded border pa-3 d-flex flex-column justify-space-between gap-2">
              <div>
                <div class="d-flex align-center justify-space-between gap-2 mb-1">
                  <code class="text-body-2 font-weight-medium text-high-emphasis text-truncate">{{ item.key }}</code>
                  <code class="flags-type-pill text-caption text-medium-emphasis flex-shrink-0">{{ item.type }}</code>
                </div>

                <div class="text-body-2 font-weight-medium text-high-emphasis">
                  {{ item.label }}
                </div>

                <div class="text-caption text-medium-emphasis mt-1">
                  {{ item.description }}
                </div>
              </div>

              <div class="d-flex flex-column gap-1">
                <div class="text-caption text-disabled text-truncate">
                  Giá trị: {{ item.values }}
                </div>
                <div class="flags-source text-caption text-disabled text-truncate">
                  {{ item.source }}
                </div>
              </div>
            </div>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <VCard v-if="!hasAnyMatch">
      <VCardText class="text-center py-8 text-medium-emphasis">
        Không tìm thấy cờ nào khớp từ khóa "{{ searchQuery }}".
      </VCardText>
    </VCard>
  </div>
</template>

<style scoped lang="scss">
.flags-search-field {
  min-inline-size: 240px;
  max-inline-size: 320px;
}

.flags-tile {
  background: rgb(var(--v-theme-surface));
  transition: border-color 0.15s ease, background-color 0.15s ease;
}

.flags-tile--editable.flags-tile--active {
  border-color: rgba(var(--v-theme-primary), 0.45) !important;
  background: rgba(var(--v-theme-primary), 0.035);
}

.flags-tile--locked {
  background: rgba(var(--v-theme-on-surface), 0.02);
  opacity: 0.92;
}

.flags-type-pill {
  padding-block: 1px;
  padding-inline: 6px;
  border-radius: 4px;
  background: rgba(var(--v-theme-on-surface), 0.06);
}

.flags-source {
  padding-block-start: 6px;
  border-block-start: 1px dashed rgba(var(--v-border-color), var(--v-border-opacity));
  font-size: 11px;
}
</style>
