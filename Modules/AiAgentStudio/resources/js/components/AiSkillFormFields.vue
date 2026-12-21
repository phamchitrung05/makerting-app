<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối form dùng chung cho Tạo mới / Chỉnh sửa AI Agent Skill
  (`AiSkillFormFields.vue`).
  =====================================================================

  Hiển thị 2 cột chuẩn Vuexy (8 / 4):
  - Cột trái: Thông tin định danh Skill (Tên, Mã code, Mô tả ngắn) và khung
  soạn nội dung hướng dẫn Markdown (`instructions`).
  - Cột phải: Phạm vi module, trạng thái kích hoạt và thông tin phiên bản.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - slugifyCode(input): tự sinh mã code chuẩn `[a-z0-9._-]` từ tên Skill khi tạo mới.
  - handleNameInput(val) / handleCodeInput(val): đồng bộ tên & code theo cờ chỉnh tay.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Object form), props `isEdit`, `isSystemSkill`, `version`, `disabled`.
  - OUTPUT: Cập nhật 2 chiều `form` qua `defineModel`.
  =====================================================================
-->
<script setup>
import { computed, shallowRef, watch } from 'vue'
import { useAiAgentsStore } from '../stores/aiAgents'
import { summarizeDependencies } from '../utils/aiSkillMeta'
import AiSkillDependenciesEditor from './AiSkillDependenciesEditor.vue'
import AiSkillFilesEditor from './AiSkillFilesEditor.vue'

const props = defineProps({
  isEdit: { type: Boolean, default: false },
  isSystemSkill: { type: Boolean, default: false },
  version: { type: [Number, String], default: null },
  disabled: { type: Boolean, default: false },
})

const form = defineModel({ type: Object, required: true })

defineOptions({ name: 'AiSkillFormFields' })

const agentStore = useAiAgentsStore()
const codeManuallyEdited = shallowRef(props.isEdit)
const activeContentTab = shallowRef('instructions')

const dependencyCount = computed(() => summarizeDependencies(form.value?.dependencies_json).total)

const scopeItems = computed(() => {
  if (agentStore.moduleScopes.length)
    return agentStore.moduleScopes

  return [{ value: 'general', label: 'Đa năng (Chung)' }]
})

const instructionLength = computed(() => String(form.value?.instructions || '').length)

watch(
  () => props.isEdit,
  editing => {
    codeManuallyEdited.value = Boolean(editing)
  },
)

/**
 * CHỨC NĂNG: Chuyển tên tiếng Việt sang mã code ASCII chuẩn `[a-z0-9._-]`.
 * INPUT: input (string). OUTPUT: string.
 */
function slugifyCode(input) {
  return String(input || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036F]/g, '')
    .replace(/đ/g, 'd')
    .replace(/Đ/g, 'd')
    .toLowerCase()
    .replace(/[^a-z0-9._-]+/g, '_')
    .replace(/^[._-]+|[._-]+$/g, '')
    .slice(0, 100)
}

/**
 * CHỨC NĂNG: Cập nhật tên Skill và tự sinh mã code khi đang tạo mới (nếu chưa sửa tay).
 * INPUT: val (string). OUTPUT: void.
 */
function handleNameInput(val) {
  form.value.name = val
  if (!props.isEdit && !codeManuallyEdited.value)
    form.value.code = slugifyCode(val)
}

/**
 * CHỨC NĂNG: Đánh dấu người dùng đã tự sửa mã code và cập nhật giá trị.
 * INPUT: val (string). OUTPUT: void.
 */
function handleCodeInput(val) {
  codeManuallyEdited.value = true
  form.value.code = val
}
</script>

<template>
  <VRow>
    <!-- Cột trái: Thông tin chính & Instructions Markdown -->
    <VCol
      cols="12"
      md="8"
    >
      <VCard class="mb-6">
        <VCardItem>
          <VCardTitle>Thông tin Skill</VCardTitle>
          <VCardSubtitle>
            Khai báo tên, mã định danh SDK và mô tả ngắn để AI Agent nhận diện lúc cần nạp Skill
          </VCardSubtitle>
        </VCardItem>

        <VDivider />

        <VCardText>
          <VRow>
            <VCol
              cols="12"
              md="7"
            >
              <AppTextField
                :model-value="form.name"
                label="Tên Skill *"
                placeholder="vd: Kỹ năng Chốt đơn & Xử lý Từ chối"
                :disabled="props.disabled"
                @update:model-value="handleNameInput"
              />
            </VCol>

            <VCol
              cols="12"
              md="5"
            >
              <AppTextField
                :model-value="form.code"
                label="Mã Code (định danh SDK) *"
                placeholder="vd: custom.sales_closing"
                :disabled="props.disabled || props.isSystemSkill"
                :hint="props.isSystemSkill ? 'Khóa đổi code với Skill hệ thống' : 'Chỉ dùng a-z, 0-9, dấu chấm, gạch dưới, gạch ngang'"
                persistent-hint
                @update:model-value="handleCodeInput"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.description"
                label="Mô tả ngắn (giúp AI quyết định khi nào nạp Skill) *"
                placeholder="Mô tả rõ tình huống và mục đích để AI Agent biết lúc nào cần đọc Skill này..."
                rows="3"
                auto-grow
                :disabled="props.disabled"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VCard>

      <VCard>
        <VTabs v-model="activeContentTab">
          <VTab
            value="instructions"
            prepend-icon="tabler-file-text"
          >
            Nội dung hướng dẫn
            <VChip
              size="x-small"
              color="primary"
              variant="tonal"
              class="ms-2"
            >
              {{ instructionLength.toLocaleString('vi-VN') }}
            </VChip>
          </VTab>
          <VTab
            value="dependencies"
            prepend-icon="tabler-tool"
          >
            Công cụ &amp; Dữ liệu cần dùng
            <VChip
              v-if="dependencyCount > 0"
              size="x-small"
              color="primary"
              variant="tonal"
              class="ms-2"
            >
              {{ dependencyCount }}
            </VChip>
          </VTab>
        </VTabs>

        <VDivider />

        <VCardText>
          <VWindow v-model="activeContentTab">
            <VWindowItem value="instructions">
              <div class="text-body-2 text-medium-emphasis mb-3">
                Viết quy trình, quy tắc và ví dụ chuẩn (Markdown) để AI Agent nạp động khi suy luận.
              </div>
              <AppTextarea
                v-model="form.instructions"
                placeholder="# Quy trình thực hiện&#10;- Bước 1: ...&#10;- Bước 2: ..."
                rows="14"
                auto-grow
                :disabled="props.disabled"
              />
            </VWindowItem>

            <VWindowItem value="dependencies">
              <AiSkillDependenciesEditor
                v-model="form.dependencies_json"
                :skill-code="String(form.code || '')"
                :disabled="props.disabled"
              />
            </VWindowItem>
          </VWindow>
        </VCardText>
      </VCard>

      <AiSkillFilesEditor
        v-model="form.files_list"
        :disabled="props.disabled"
      />
    </VCol>

    <!-- Cột phải: Phạm vi & Trạng thái -->
    <VCol
      cols="12"
      md="4"
    >
      <VCard class="mb-6">
        <VCardItem>
          <VCardTitle>Cấu hình áp dụng</VCardTitle>
        </VCardItem>

        <VDivider />

        <VCardText class="d-flex flex-column gap-4">
          <AppSelect
            v-model="form.module_scope"
            :items="scopeItems"
            item-title="label"
            item-value="value"
            label="Phạm vi Module"
            :disabled="props.disabled"
          />

          <VSwitch
            v-model="form.is_active"
            label="Kích hoạt Skill cho Agent sử dụng"
            color="primary"
            inset
            hide-details
            :disabled="props.disabled"
          />
        </VCardText>
      </VCard>

      <VCard v-if="props.isEdit">
        <VCardItem>
          <VCardTitle>Thông tin phiên bản</VCardTitle>
        </VCardItem>

        <VDivider />

        <VCardText class="d-flex flex-column gap-3 text-body-2">
          <div class="d-flex justify-space-between align-center">
            <span class="text-medium-emphasis">Phân loại</span>
            <VChip
              size="x-small"
              variant="tonal"
              :color="props.isSystemSkill ? 'info' : 'primary'"
            >
              {{ props.isSystemSkill ? 'Hệ thống' : 'Tùy chỉnh' }}
            </VChip>
          </div>
          <div class="d-flex justify-space-between align-center">
            <span class="text-medium-emphasis">Phiên bản</span>
            <span class="font-weight-semibold">v{{ props.version ?? 1 }}</span>
          </div>
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>
