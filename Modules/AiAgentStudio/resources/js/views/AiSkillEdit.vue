<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Chi tiết & Chỉnh sửa Skill AI Agent (`AiSkillEdit.vue`).
  =====================================================================

  Nạp chi tiết Skill theo `route.params.id`, khóa trường `code` khi
  `is_system === true` và cho phép cập nhật hướng dẫn Markdown, mô tả,
  phạm vi module cùng trạng thái kích hoạt.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - hydrateForm(skill): đồng bộ dữ liệu API vào `form`.
  - loadSkill(): gọi `skillStore.fetchSkill(skillId)`.
  - goBackToList(): điều hướng về danh sách Skill.
  - handleUpdate(): validate và gửi `skillStore.updateSkill()`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id` từ `/admin/ai-agent-studio/skills/edit/:id`.
  - OUTPUT: Cập nhật Skill qua API và phản hồi snackbar.
  =====================================================================
-->
<script setup>
import { computed, onMounted, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import AiSkillFormFields from '../components/AiSkillFormFields.vue'
import AiSkillImpactDialog from '../components/dialogs/AiSkillImpactDialog.vue'
import AiSkillVersionsDialog from '../components/dialogs/AiSkillVersionsDialog.vue'
import { aiSkillApi } from '../services/aiSkillApi'
import { useAiAgentsStore } from '../stores/aiAgents'
import { useAiSkillsStore } from '../stores/aiSkills'
import { filesListToPayload, filesMapToList } from '../utils/skillFiles'

defineOptions({ name: 'AiSkillEdit' })

const route = useRoute()
const router = useRouter()
const skillStore = useAiSkillsStore()
const agentStore = useAiAgentsStore()
const snackbar = useSnackbar()

const skillId = computed(() => String(route.params.id ?? ''))
const isSystemSkill = computed(() => Boolean(skillStore.currentSkill?.is_system))

/* eslint-disable camelcase -- schema fields match UpdateAiAgentSkillRequest */
const blankForm = () => ({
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

const form = ref(blankForm())
const versionsOpen = shallowRef(false)
const impactOpen = shallowRef(false)
const impactData = ref(null)
const pendingPayload = ref(null)

function onRolledBack(restored) {
  if (!restored)
    return

  skillStore.currentSkill = restored
  hydrateForm(restored)
}

/**
 * CHỨC NĂNG: Nạp thông tin Skill từ API vào state `form`.
 * INPUT: skill (Object). OUTPUT: void.
 */
function hydrateForm(skill) {
  if (!skill)
    return

  /* eslint-disable camelcase -- map fields from AiAgentSkillResource */
  form.value = {
    code: skill.code || '',
    name: skill.name || '',
    module_scope: skill.module_scope || 'general',
    description: skill.description || '',
    instructions: skill.instructions || '',
    files_list: filesMapToList(skill.files_json),
    dependencies_json: skill.dependencies_json ?? null,
    is_active: skill.is_active !== false,
  }
  /* eslint-enable camelcase */
}

/**
 * CHỨC NĂNG: Tải chi tiết Skill theo `skillId` hiện tại trên URL.
 */
async function loadSkill() {
  if (!skillId.value)
    return

  try {
    const data = await skillStore.fetchSkill(skillId.value)

    hydrateForm(data)
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Không tải được thông tin Skill.')
  }
}

/**
 * CHỨC NĂNG: Điều hướng quay lại trang danh sách Skill.
 */
function goBackToList() {
  router.push({ name: 'admin-ai-agent-studio-skills' })
}

async function executeUpdate(payload) {
  try {
    const updated = await skillStore.updateSkill(skillId.value, payload)

    hydrateForm(updated)
    snackbar.success(`Đã cập nhật Skill "${updated?.name || ''}".`)
  } catch (e) {
    const errs = e?.data?.errors ?? e?.errors

    const msg = errs
      ? Object.values(errs).flat()[0]
      : (e?.data?.message ?? e?.message ?? 'Không thể cập nhật Skill.')

    snackbar.error(msg)
  }
}

async function confirmDisableAndSave() {
  const payload = pendingPayload.value

  pendingPayload.value = null
  if (payload)
    await executeUpdate(payload)
}

/**
 * CHỨC NĂNG: Kiểm tra dữ liệu hợp lệ và gửi API cập nhật Skill.
 */
async function handleUpdate() {
  const code = String(form.value.code || '').trim()
  const name = String(form.value.name || '').trim()
  const description = String(form.value.description || '').trim()
  const instructions = String(form.value.instructions || '').trim()

  if (!name || (!isSystemSkill.value && !code) || !description || !instructions) {
    snackbar.error('Vui lòng nhập đầy đủ Tên, Mã code, Mô tả và Nội dung hướng dẫn Skill.')

    return
  }

  if (!isSystemSkill.value && !/^[a-z0-9][a-z0-9._-]*$/.test(code)) {
    snackbar.error('Mã code chỉ được dùng chữ thường không dấu, số và ký tự ".", "_", "-".')

    return
  }

  const { payload: filesPayload, error: filesError } = filesListToPayload(form.value.files_list)
  if (filesError) {
    snackbar.error(filesError)

    return
  }

  /* eslint-disable camelcase -- payload backend UpdateAiAgentSkillRequest */
  const payload = {
    name,
    module_scope: form.value.module_scope || 'general',
    description,
    instructions,
    files_json: filesPayload,
    dependencies_json: form.value.dependencies_json ?? null,
    is_active: Boolean(form.value.is_active),
  }

  if (!isSystemSkill.value)
    payload.code = code
  /* eslint-enable camelcase */

  const wasActive = Boolean(skillStore.currentSkill?.is_active)
  if (wasActive && !payload.is_active && skillStore.currentSkill?.code) {
    try {
      /* eslint-disable camelcase -- payload backend AiSkillReadinessController */
      const impact = await aiSkillApi.previewImpact({ skill_code: skillStore.currentSkill.code })
      /* eslint-enable camelcase */

      if (impact?.impacts?.length) {
        impactData.value = impact
        pendingPayload.value = payload
        impactOpen.value = true

        return
      }
    } catch {
      // Fallback: không chặn lưu nếu endpoint preview impact tạm lỗi mạng.
    }
  }

  await executeUpdate(payload)
}

onMounted(() => {
  agentStore.fetchMeta()
})

watch(skillId, loadSkill, { immediate: true })
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <div class="d-flex align-center gap-3 flex-wrap mb-1">
          <h4 class="text-h4 font-weight-medium">
            {{ skillStore.currentSkill ? `Chỉnh sửa Skill: ${skillStore.currentSkill.name}` : 'Chỉnh sửa Skill' }}
          </h4>
          <VChip
            v-if="skillStore.currentSkill"
            size="small"
            variant="tonal"
            :color="isSystemSkill ? 'info' : 'primary'"
          >
            {{ isSystemSkill ? 'Hệ thống' : 'Tùy chỉnh' }}
          </VChip>
        </div>
        <div class="text-body-1 text-medium-emphasis">
          {{ isSystemSkill ? 'Skill hệ thống (khóa mã code, cho phép tinh chỉnh hướng dẫn & bật/tắt)' : 'Cập nhật tài liệu hướng dẫn Markdown nạp động cho AI Agent' }}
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
          v-if="skillStore.currentSkill"
          variant="tonal"
          color="info"
          prepend-icon="tabler-history"
          :disabled="skillStore.saving"
          @click="versionsOpen = true"
        >
          Lịch sử phiên bản (v{{ skillStore.currentSkill.version }})
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="skillStore.saving"
          :disabled="skillStore.loading || !skillStore.currentSkill"
          @click="handleUpdate"
        >
          Lưu thay đổi
        </VBtn>
      </div>
    </div>

    <div
      v-if="skillStore.loading && !skillStore.currentSkill"
      class="d-flex justify-center py-12"
    >
      <VProgressCircular
        indeterminate
        color="primary"
        size="42"
      />
    </div>

    <AiSkillFormFields
      v-else-if="skillStore.currentSkill"
      v-model="form"
      is-edit
      :is-system-skill="isSystemSkill"
      :version="skillStore.currentSkill.version"
      :disabled="skillStore.saving"
    />

    <VAlert
      v-else
      type="warning"
      variant="tonal"
    >
      Không tìm thấy Skill được yêu cầu.
    </VAlert>

    <AiSkillVersionsDialog
      v-model="versionsOpen"
      :skill-id="skillStore.currentSkill?.id"
      :skill-name="skillStore.currentSkill?.name || ''"
      :current-version="skillStore.currentSkill?.version || 1"
      @rolled-back="onRolledBack"
    />

    <AiSkillImpactDialog
      v-model="impactOpen"
      :impact="impactData"
      :title="`Tạm tắt Skill &quot;${skillStore.currentSkill?.name || ''}&quot;?`"
      confirm-label="Vẫn tạm tắt & lưu"
      confirm-color="error"
      @confirm="confirmDisableAndSave"
      @cancel="pendingPayload = null"
    />
  </div>
</template>
