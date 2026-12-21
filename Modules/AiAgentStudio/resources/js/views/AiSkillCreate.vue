<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Tạo Skill AI Agent mới (`AiSkillCreate.vue`).
  =====================================================================

  Hiển thị tiêu đề chuẩn Vuexy, nút quay lại danh sách, nút Lưu Skill và
  nhúng form dùng chung `AiSkillFormFields` để tạo Skill tùy chỉnh.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - goBackToList(): điều hướng về danh sách Skill.
  - handleSave(): validate cơ bản, gọi `skillStore.createSkill()` và chuyển sang trang edit.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/ai-agent-studio/skills/create`.
  - OUTPUT: Tạo Skill mới qua API và điều hướng tới `/admin/ai-agent-studio/skills/edit/:id`.
  =====================================================================
-->
<script setup>
import { onMounted, ref } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import AiSkillFormFields from '../components/AiSkillFormFields.vue'
import { useAiAgentsStore } from '../stores/aiAgents'
import { useAiSkillsStore } from '../stores/aiSkills'
import { filesListToPayload } from '../utils/skillFiles'

defineOptions({ name: 'AiSkillCreate' })

const router = useRouter()
const skillStore = useAiSkillsStore()
const agentStore = useAiAgentsStore()
const snackbar = useSnackbar()

/* eslint-disable camelcase -- schema fields match StoreAiAgentSkillRequest */
const form = ref({
  code: '',
  name: '',
  module_scope: 'general',
  description: '',
  instructions: '',
  files_list: [],
  dependencies_json: null,
  is_active: true,
})
/* eslint-enable camelcase */

/**
 * CHỨC NĂNG: Điều hướng quay lại trang danh sách Skill.
 */
function goBackToList() {
  router.push({ name: 'admin-ai-agent-studio-skills' })
}

/**
 * CHỨC NĂNG: Kiểm tra dữ liệu bắt buộc và gửi API tạo mới Skill.
 */
async function handleSave() {
  const code = String(form.value.code || '').trim()
  const name = String(form.value.name || '').trim()
  const description = String(form.value.description || '').trim()
  const instructions = String(form.value.instructions || '').trim()

  if (!name || !code || !description || !instructions) {
    snackbar.error('Vui lòng nhập đầy đủ Tên, Mã code, Mô tả và Nội dung hướng dẫn Skill.')

    return
  }

  if (!/^[a-z0-9][a-z0-9._-]*$/.test(code)) {
    snackbar.error('Mã code chỉ được dùng chữ thường không dấu, số và ký tự ".", "_", "-".')

    return
  }

  const { payload: filesPayload, error: filesError } = filesListToPayload(form.value.files_list)
  if (filesError) {
    snackbar.error(filesError)

    return
  }

  try {
    /* eslint-disable camelcase -- payload backend StoreAiAgentSkillRequest */
    const created = await skillStore.createSkill({
      code,
      name,
      module_scope: form.value.module_scope || 'general',
      description,
      instructions,
      files_json: filesPayload,
      dependencies_json: form.value.dependencies_json ?? null,
      is_active: Boolean(form.value.is_active),
    })
    /* eslint-enable camelcase */

    snackbar.success(`Đã tạo Skill "${created.name}" thành công.`)
    router.push({ name: 'admin-ai-agent-studio-skills-edit-id', params: { id: created.id } })
  } catch (e) {
    const errs = e?.data?.errors ?? e?.errors

    const msg = errs
      ? Object.values(errs).flat()[0]
      : (e?.data?.message ?? e?.message ?? 'Không thể tạo Skill.')

    snackbar.error(msg)
  }
}

onMounted(() => {
  agentStore.fetchMeta()
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Tạo Skill mới
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Soạn thảo tài liệu hướng dẫn Markdown nạp động cho AI Agent khi suy luận
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          :disabled="skillStore.saving"
          @click="goBackToList"
        >
          Quay lại danh sách
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="skillStore.saving"
          @click="handleSave"
        >
          Lưu Skill
        </VBtn>
      </div>
    </div>

    <AiSkillFormFields
      v-model="form"
      :disabled="skillStore.saving"
    />
  </div>
</template>
