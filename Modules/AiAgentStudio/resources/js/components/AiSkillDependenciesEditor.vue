<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện chọn Công cụ & Dữ liệu mà Skill cần dùng
  (`AiSkillDependenciesEditor.vue`).
  =====================================================================

  Thiết kế gọn, dễ hiểu cho chủ shop / admin:
  - 2 lựa chọn chính:
  1. Chỉ là hướng dẫn (không cần công cụ hay xem dữ liệu)
  2. Có cần dùng công cụ / xem dữ liệu
  - Giữ tương thích ngầm nếu Skill cũ chưa phân loại (`dependencies_json = null`).
  - Gom các mục ít dùng (Nhánh điều kiện, Skill liên quan, Kiểm tra hợp lệ)
  vào phần "Cấu hình nâng cao" thu gọn sẵn.
  =====================================================================
-->
<script setup>
import { computed, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { aiSkillApi } from '../services/aiSkillApi'
import { useAiAgentsStore } from '../stores/aiAgents'
import {
  DEFAULT_ALLOWED_CONDITIONS,
  RESOURCE_OPERATION_OPTIONS,
  detectMappingMode,
  emptyDependencies,
  normalizeDependencies,
} from '../utils/aiSkillMeta'

const props = defineProps({
  skillCode: { type: String, default: '' },
  disabled: { type: Boolean, default: false },
})

const depsModel = defineModel({ type: [Object, null], default: null })

defineOptions({ name: 'AiSkillDependenciesEditor' })

const agentStore = useAiAgentsStore()
const snackbar = useSnackbar()

const validating = shallowRef(false)
const validationResult = ref(null)
const showAdvanced = shallowRef(false)
const showDeclaredForm = shallowRef(detectMappingMode(depsModel.value) === 'declared')

const currentMode = computed(() => detectMappingMode(depsModel.value))
const isLegacy = computed(() => depsModel.value === null)
const isDeclaredSelected = computed(() => currentMode.value === 'declared' || (depsModel.value !== null && showDeclaredForm.value))
const isPureSelected = computed(() => !isLegacy.value && !isDeclaredSelected.value)

watch(currentMode, mode => {
  if (mode === 'declared')
    showDeclaredForm.value = true
  else if (mode === 'legacy_unmapped')
    showDeclaredForm.value = false
})

const toolOptions = computed(() => (agentStore.tools || []).map(item => ({
  value: item.key,
  title: `${item.label} (${item.key})`,
})))

const entityOptions = computed(() => (agentStore.queryEntities || []).map(item => ({
  value: item.entity,
  title: `${item.label} (${item.entity})`,
})))

const skillOptions = computed(() => (agentStore.skills || [])
  .filter(item => item.code !== props.skillCode)
  .map(item => ({
    value: item.code,
    title: `${item.name} (${item.code})`,
  })))

const conditionLabels = {
  /* eslint-disable camelcase -- mã điều kiện khớp config/skills.php */
  auto_generate_image_enabled: 'Khi kênh bật tự tạo ảnh',
  discount_requested: 'Khi khách hỏi chiết khấu',
  is_group_chat: 'Khi đang ở nhóm chat',
  allow_knowledge_write: 'Khi được phép lưu ghi nhớ nội bộ',
  /* eslint-enable camelcase */
}

const conditionOptions = computed(() => {
  const source = agentStore.skillConditions?.length ? agentStore.skillConditions : DEFAULT_ALLOWED_CONDITIONS

  return source.map(code => ({
    value: code,
    title: conditionLabels[code] || code,
  }))
})

const safeDeps = computed(() => normalizeDependencies(depsModel.value) || emptyDependencies())

const advancedCount = computed(() => (
  safeDeps.value.tools.conditional.length + safeDeps.value.skills.length
))

function updateDeps(mutator) {
  const draft = normalizeDependencies(depsModel.value) || emptyDependencies()

  mutator(draft)
  depsModel.value = draft
  validationResult.value = null
}

function selectPureInstruction() {
  showDeclaredForm.value = false
  depsModel.value = emptyDependencies()
  validationResult.value = null
}

function selectNeedsTools() {
  showDeclaredForm.value = true
  if (depsModel.value === null)
    depsModel.value = emptyDependencies()
  validationResult.value = null
}

function setToolList(group, nextValues) {
  updateDeps(draft => {
    draft.tools[group] = Array.isArray(nextValues) ? [...nextValues] : []
  })
}

function setRequiredSkills(nextValues) {
  updateDeps(draft => {
    draft.skills = Array.isArray(nextValues) ? [...nextValues] : []
  })
}

function addConditionalRow() {
  const firstTool = toolOptions.value[0]?.value || ''
  const firstWhen = conditionOptions.value[0]?.value || 'auto_generate_image_enabled'

  updateDeps(draft => {
    draft.tools.conditional.push({ tool: firstTool, when: firstWhen })
  })
}

function updateConditionalRow(index, key, val) {
  updateDeps(draft => {
    if (draft.tools.conditional[index])
      draft.tools.conditional[index][key] = val
  })
}

function removeConditionalRow(index) {
  updateDeps(draft => {
    draft.tools.conditional.splice(index, 1)
  })
}

function addResourceRow() {
  const firstEntity = entityOptions.value[0]?.value || 'order'

  updateDeps(draft => {
    draft.resources.push({ resource: firstEntity, operation: 'query', required: false })
  })
}

function updateResourceRow(index, key, val) {
  updateDeps(draft => {
    if (draft.resources[index])
      draft.resources[index][key] = val
  })
}

function removeResourceRow(index) {
  updateDeps(draft => {
    draft.resources.splice(index, 1)
  })
}

async function handleValidate() {
  validating.value = true
  try {
    /* eslint-disable camelcase -- payload backend AiSkillReadinessController */
    const res = await aiSkillApi.validateDependencies({
      code: props.skillCode || undefined,
      dependencies_json: depsModel.value,
    })
    /* eslint-enable camelcase */

    validationResult.value = res
    if (res?.valid)
      snackbar.success('Cấu hình hợp lệ.')
    else
      snackbar.warning(`Có ${res?.errors?.length ?? 0} điểm cần kiểm tra lại.`)
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Không thể kiểm tra lúc này.')
  } finally {
    validating.value = false
  }
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <!-- Câu hỏi chính dễ hiểu -->
    <div>
      <div class="text-body-2 font-weight-medium mb-2">
        Skill này có cần AI dùng công cụ hoặc xem dữ liệu không?
      </div>
      <div class="d-flex flex-wrap gap-3">
        <div
          class="flex-grow-1 rounded-lg border pa-3 cursor-pointer"
          :class="isPureSelected ? 'border-info bg-var-theme-surface' : 'border-opacity-50'"
          style="min-inline-size: 220px;"
          @click="!props.disabled && selectPureInstruction()"
        >
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-file-text"
              :color="isPureSelected ? 'info' : 'secondary'"
              size="18"
            />
            <span class="text-body-2 font-weight-semibold">Chỉ là hướng dẫn</span>
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            Chỉ dạy văn phong, kiến thức — không cần bật công cụ nào.
          </div>
        </div>

        <div
          class="flex-grow-1 rounded-lg border pa-3 cursor-pointer"
          :class="isDeclaredSelected ? 'border-primary bg-var-theme-surface' : 'border-opacity-50'"
          style="min-inline-size: 220px;"
          @click="!props.disabled && selectNeedsTools()"
        >
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-tool"
              :color="isDeclaredSelected ? 'primary' : 'secondary'"
              size="18"
            />
            <span class="text-body-2 font-weight-semibold">Có cần công cụ / dữ liệu</span>
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            Hệ thống sẽ báo trước nếu Agent chưa đủ quyền khi gắn Skill này.
          </div>
        </div>
      </div>
    </div>

    <!-- Thông báo nhẹ khi Skill cũ chưa phân loại -->
    <VAlert
      v-if="isLegacy"
      type="info"
      variant="tonal"
      density="compact"
    >
      Skill cũ này chưa được phân loại nên hệ thống tạm bỏ qua kiểm tra. Chọn một trong hai mục phía trên nếu bạn muốn chuẩn hóa.
    </VAlert>

    <!-- Trạng thái gọn khi Chỉ là hướng dẫn -->
    <VAlert
      v-else-if="isPureSelected"
      type="info"
      variant="tonal"
      density="compact"
      icon="tabler-circle-check"
    >
      Gắn Skill này vào bất kỳ Agent nào cũng dùng được ngay, không cần cấp thêm công cụ hay quyền xem dữ liệu.
    </VAlert>

    <!-- Trạng thái Có cần công cụ / dữ liệu -->
    <template v-else-if="isDeclaredSelected">
      <div class="text-caption text-medium-emphasis">
        Lưu ý: Mục này chỉ dùng để <strong>kiểm tra &amp; cảnh báo</strong>, không tự cấp quyền cho Agent.
      </div>

      <VRow>
        <VCol
          cols="12"
          md="6"
        >
          <AppSelect
            :model-value="safeDeps.tools.required"
            :items="toolOptions"
            item-title="title"
            item-value="value"
            label="Công cụ bắt buộc"
            placeholder="Chọn công cụ không thể thiếu"
            hint="Agent thiếu sẽ báo chưa đủ điều kiện"
            persistent-hint
            multiple
            chips
            closable-chips
            :disabled="props.disabled"
            @update:model-value="setToolList('required', $event)"
          />
        </VCol>

        <VCol
          cols="12"
          md="6"
        >
          <AppSelect
            :model-value="safeDeps.tools.optional"
            :items="toolOptions"
            item-title="title"
            item-value="value"
            label="Công cụ phụ (có thì tốt hơn)"
            placeholder="Chọn công cụ hỗ trợ thêm"
            hint="Agent thiếu vẫn dùng được, chỉ giảm vài tính năng"
            persistent-hint
            multiple
            chips
            closable-chips
            :disabled="props.disabled"
            @update:model-value="setToolList('optional', $event)"
          />
        </VCol>
      </VRow>

      <!-- Bảng dữ liệu cần xem -->
      <div class="rounded border pa-4">
        <div class="d-flex justify-space-between align-center flex-wrap gap-2 mb-3">
          <div>
            <div class="text-body-2 font-weight-semibold">
              Bảng dữ liệu cần xem
            </div>
            <div class="text-caption text-medium-emphasis">
              Chỉ chọn nếu hướng dẫn có yêu cầu AI tra cứu đơn hàng, khách hàng, sản phẩm...
            </div>
          </div>
          <VBtn
            size="x-small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-plus"
            :disabled="props.disabled || !entityOptions.length"
            @click="addResourceRow"
          >
            Thêm bảng
          </VBtn>
        </div>

        <div
          v-if="!safeDeps.resources.length"
          class="text-caption text-disabled"
        >
          Chưa chọn bảng dữ liệu nào.
        </div>

        <div
          v-for="(row, idx) in safeDeps.resources"
          :key="`res-${idx}`"
          class="d-flex flex-wrap align-center gap-3 mb-2"
        >
          <AppSelect
            :model-value="row.resource"
            :items="entityOptions"
            item-title="title"
            item-value="value"
            density="compact"
            hide-details
            class="flex-grow-1"
            style="min-inline-size: 200px;"
            :disabled="props.disabled"
            @update:model-value="updateResourceRow(idx, 'resource', $event)"
          />
          <AppSelect
            :model-value="row.operation"
            :items="RESOURCE_OPERATION_OPTIONS"
            item-title="label"
            item-value="value"
            density="compact"
            hide-details
            style="min-inline-size: 155px;"
            :disabled="props.disabled"
            @update:model-value="updateResourceRow(idx, 'operation', $event)"
          />
          <VCheckboxBtn
            :model-value="Boolean(row.required)"
            label="Bắt buộc"
            density="compact"
            hide-details
            :disabled="props.disabled"
            @update:model-value="updateResourceRow(idx, 'required', Boolean($event))"
          />
          <IconBtn
            size="small"
            color="error"
            aria-label="Xóa bảng dữ liệu"
            :disabled="props.disabled"
            @click="removeResourceRow(idx)"
          >
            <VIcon icon="tabler-trash" />
          </IconBtn>
        </div>
      </div>

      <!-- Mục nâng cao thu gọn sẵn -->
      <div class="rounded border">
        <div
          class="d-flex align-center justify-space-between px-4 py-3 cursor-pointer"
          @click="showAdvanced = !showAdvanced"
        >
          <div class="d-flex align-center gap-2">
            <VIcon
              :icon="showAdvanced ? 'tabler-chevron-down' : 'tabler-chevron-right'"
              size="18"
            />
            <span class="text-body-2 font-weight-medium">Cấu hình nâng cao</span>
            <span class="text-caption text-medium-emphasis">(tùy chọn — dành cho kỹ thuật)</span>
            <VChip
              v-if="advancedCount > 0"
              size="x-small"
              color="primary"
              variant="tonal"
            >
              {{ advancedCount }}
            </VChip>
          </div>
        </div>

        <VExpandTransition>
          <div v-show="showAdvanced">
            <VDivider />
            <div class="pa-4 d-flex flex-column gap-4">
              <!-- Công cụ bật theo điều kiện -->
              <div>
                <div class="d-flex justify-space-between align-center flex-wrap gap-2 mb-2">
                  <div class="text-body-2 font-weight-medium">
                    Công cụ bật theo điều kiện
                  </div>
                  <VBtn
                    size="x-small"
                    variant="tonal"
                    color="primary"
                    prepend-icon="tabler-plus"
                    :disabled="props.disabled || !toolOptions.length"
                    @click="addConditionalRow"
                  >
                    Thêm điều kiện
                  </VBtn>
                </div>

                <div
                  v-if="!safeDeps.tools.conditional.length"
                  class="text-caption text-disabled"
                >
                  Chưa có nhánh điều kiện nào.
                </div>

                <div
                  v-for="(row, idx) in safeDeps.tools.conditional"
                  :key="`cond-${idx}`"
                  class="d-flex flex-wrap align-center gap-3 mb-2"
                >
                  <AppSelect
                    :model-value="row.tool"
                    :items="toolOptions"
                    item-title="title"
                    item-value="value"
                    density="compact"
                    hide-details
                    class="flex-grow-1"
                    style="min-inline-size: 210px;"
                    :disabled="props.disabled"
                    @update:model-value="updateConditionalRow(idx, 'tool', $event)"
                  />
                  <AppSelect
                    :model-value="row.when"
                    :items="conditionOptions"
                    item-title="title"
                    item-value="value"
                    density="compact"
                    hide-details
                    style="min-inline-size: 220px;"
                    :disabled="props.disabled"
                    @update:model-value="updateConditionalRow(idx, 'when', $event)"
                  />
                  <IconBtn
                    size="small"
                    color="error"
                    aria-label="Xóa nhánh điều kiện"
                    :disabled="props.disabled"
                    @click="removeConditionalRow(idx)"
                  >
                    <VIcon icon="tabler-trash" />
                  </IconBtn>
                </div>
              </div>

              <!-- Skill liên quan -->
              <AppSelect
                :model-value="safeDeps.skills"
                :items="skillOptions"
                item-title="title"
                item-value="value"
                label="Skill liên quan khác"
                hint="Hệ thống tự phát hiện nếu hai Skill phụ thuộc vòng nhau"
                persistent-hint
                multiple
                chips
                closable-chips
                :disabled="props.disabled"
                @update:model-value="setRequiredSkills"
              />

              <div class="d-flex align-center gap-3">
                <VBtn
                  size="small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-shield-check"
                  :loading="validating"
                  :disabled="props.disabled"
                  @click="handleValidate"
                >
                  Kiểm tra hợp lệ
                </VBtn>
              </div>

              <VAlert
                v-if="validationResult"
                :type="validationResult.valid ? 'success' : 'error'"
                variant="tonal"
                density="compact"
              >
                <div
                  v-if="validationResult.valid"
                  class="text-body-2"
                >
                  Cấu hình hợp lệ — không có công cụ/bảng dữ liệu lỗi hoặc vòng lặp Skill.
                </div>
                <ul
                  v-else
                  class="ps-4 mb-0 text-body-2"
                >
                  <li
                    v-for="(err, i) in validationResult.errors"
                    :key="`err-${i}`"
                  >
                    {{ err.message }}
                  </li>
                </ul>
              </VAlert>
            </div>
          </div>
        </VExpandTransition>
      </div>
    </template>
  </div>
</template>
