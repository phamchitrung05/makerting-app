<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Tạo / Chỉnh sửa AI Agent Skill
  (`AiSkillEditorDialog.vue`).
  =====================================================================

  Dùng `AppDialogLayout` 3 vùng và kết nối `useAiSkillsStore`:
  - Khóa chỉnh sửa `code` khi `is_system === true` (khớp `UpdateAiAgentSkillRequest`).
  - Hỗ trợ tự sinh `code` chuẩn `[a-z0-9._-]` từ tên khi tạo mới (nếu chưa sửa tay).
  - Cho phép chỉnh Markdown `instructions`, `description`, `module_scope`, `is_active`.
  =====================================================================
-->
<script setup>
import { computed, ref, shallowRef, useId, watch } from 'vue'
import { useAiAgentsStore } from '../../stores/aiAgents'
import { useAiSkillsStore } from '../../stores/aiSkills'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  editingSkill: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const skillStore = useAiSkillsStore()
const agentStore = useAiAgentsStore()
const formId = useId()

const errorMessage = shallowRef('')
const codeManuallyEdited = shallowRef(false)

const blankForm = () => ({
  code: '',
  name: '',
  moduleScope: 'general',
  description: '',
  instructions: '',
  isActive: true,
})

const form = ref(blankForm())

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const isEdit = computed(() => Boolean(props.editingSkill?.id))
const isSystemSkill = computed(() => Boolean(props.editingSkill?.is_system))

const scopeItems = computed(() => {
  if (agentStore.moduleScopes.length)
    return agentStore.moduleScopes

  return [{ value: 'general', label: 'Đa năng (Chung)' }]
})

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

function hydrateForm() {
  errorMessage.value = ''

  const item = props.editingSkill

  if (item?.id) {
    codeManuallyEdited.value = true
    form.value = {
      code: item.code || '',
      name: item.name || '',
      moduleScope: item.module_scope || 'general',
      description: item.description || '',
      instructions: item.instructions || '',
      isActive: item.is_active !== undefined ? Boolean(item.is_active) : true,
    }

    return
  }

  codeManuallyEdited.value = false
  form.value = blankForm()
}

function handleNameInput(val) {
  form.value.name = val
  if (!isEdit.value && !codeManuallyEdited.value)
    form.value.code = slugifyCode(val)
}

function handleCodeInput(val) {
  codeManuallyEdited.value = true
  form.value.code = val
}

function requestClose() {
  if (!skillStore.saving)
    isOpen.value = false
}

async function saveSkill() {
  const code = form.value.code.trim()
  const name = form.value.name.trim()
  const description = form.value.description.trim()
  const instructions = form.value.instructions.trim()

  if (!name || !code || !description || !instructions) {
    errorMessage.value = 'Vui lòng nhập đầy đủ Tên, Mã code, Mô tả và Nội dung hướng dẫn Skill.'

    return
  }

  if (!/^[a-z0-9][a-z0-9._-]*$/.test(code)) {
    errorMessage.value = 'Mã code chỉ được dùng chữ thường không dấu, số và ký tự ".", "_", "-".'

    return
  }

  errorMessage.value = ''

  /* eslint-disable camelcase -- payload backend Store/UpdateAiAgentSkillRequest */
  const payload = {
    name,
    module_scope: form.value.moduleScope || 'general',
    description,
    instructions,
    is_active: Boolean(form.value.isActive),
  }

  if (!isSystemSkill.value)
    payload.code = code
  /* eslint-enable camelcase */

  try {
    const saved = isEdit.value
      ? await skillStore.updateSkill(props.editingSkill.id, payload)
      : await skillStore.createSkill(payload)

    isOpen.value = false
    emit('saved', saved)
  } catch (e) {
    const firstFieldError = e?.data?.errors
      ? Object.values(e.data.errors).flat()[0]
      : null

    errorMessage.value = firstFieldError ?? e?.data?.message ?? e?.message ?? 'Không thể lưu Skill.'
  }
}

watch(
  () => [props.modelValue, props.editingSkill?.id],
  ([open]) => {
    if (open)
      hydrateForm()
  },
  { immediate: true },
)
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="820"
    :persistent="skillStore.saving"
  >
    <AppDialogLayout
      :title="isEdit ? `Chỉnh sửa Skill: ${editingSkill?.name || ''}` : 'Tạo Skill mới cho AI Agent'"
      :subtitle="isSystemSkill ? 'Skill hệ thống (khóa mã code, cho phép tinh chỉnh hướng dẫn & bật/tắt)' : 'Tài liệu hướng dẫn Markdown nạp động cho Agent khi cần'"
      :close-disabled="skillStore.saving"
      @close="requestClose"
    >
      <VCardText>
        <VAlert
          v-if="errorMessage"
          color="error"
          variant="tonal"
          class="mb-4"
          closable
          @click:close="errorMessage = ''"
        >
          {{ errorMessage }}
        </VAlert>

        <VForm
          :id="formId"
          @submit.prevent="saveSkill"
        >
          <VRow>
            <VCol
              cols="12"
              md="7"
            >
              <AppTextField
                :model-value="form.name"
                label="Tên Skill"
                placeholder="vd: Kỹ năng Chốt đơn & Xử lý Từ chối"
                required
                @update:model-value="handleNameInput"
              />
            </VCol>

            <VCol
              cols="12"
              md="5"
            >
              <AppTextField
                :model-value="form.code"
                label="Mã Code (định danh SDK)"
                placeholder="vd: custom.sales_closing"
                :disabled="isSystemSkill"
                :hint="isSystemSkill ? 'Khóa đổi code với Skill hệ thống' : 'Chỉ dùng a-z, 0-9, dấu chấm, gạch dưới, gạch ngang'"
                persistent-hint
                required
                @update:model-value="handleCodeInput"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="form.moduleScope"
                :items="scopeItems"
                item-title="label"
                item-value="value"
                label="Phạm vi Module"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
              class="d-flex align-center"
            >
              <VSwitch
                v-model="form.isActive"
                label="Kích hoạt Skill cho Agent sử dụng"
                color="primary"
                inset
                hide-details
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.description"
                label="Mô tả ngắn (giúp AI quyết định khi nào nạp Skill)"
                placeholder="Mô tả rõ tình huống và mục đích để AI Agent biết lúc nào cần đọc Skill này..."
                rows="2"
                auto-grow
                required
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.instructions"
                label="Nội dung hướng dẫn (Markdown Instructions)"
                placeholder="# Quy trình thực hiện&#10;- Bước 1: ...&#10;- Bước 2: ..."
                rows="10"
                auto-grow
                required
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
            :disabled="skillStore.saving"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            variant="flat"
            color="primary"
            :loading="skillStore.saving"
          >
            {{ isEdit ? 'Lưu cập nhật' : 'Tạo Skill' }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
