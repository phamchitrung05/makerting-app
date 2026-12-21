<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xem lịch sử phiên bản & khôi phục (rollback)
  1 click cho AI Agent Skill (`AiSkillVersionsDialog.vue`).
  =====================================================================
-->
<script setup>
import { ref, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { aiSkillApi } from '../../services/aiSkillApi'
import { getMappingModeMeta } from '../../utils/aiSkillMeta'

const props = defineProps({
  skillId: { type: [Number, String], default: null },
  skillName: { type: String, default: '' },
  currentVersion: { type: [Number, String], default: 1 },
})

const emit = defineEmits(['rolledBack'])

const isOpen = defineModel({ type: Boolean, default: false })

defineOptions({ name: 'AiSkillVersionsDialog' })

const snackbar = useSnackbar()

const loading = shallowRef(false)
const rollingBackVersion = shallowRef(null)
const items = ref([])

function formatDate(iso) {
  if (!iso)
    return '—'

  try {
    return new Date(iso).toLocaleString('vi-VN')
  } catch {
    return iso
  }
}

async function fetchVersions() {
  if (!props.skillId)
    return

  loading.value = true
  try {
    const res = await aiSkillApi.listVersions(props.skillId)

    items.value = Array.isArray(res?.items) ? res.items : []
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Không tải được lịch sử phiên bản Skill.')
  } finally {
    loading.value = false
  }
}

async function handleRollback(version) {
  if (!props.skillId || !version)
    return

  rollingBackVersion.value = version
  try {
    const restored = await aiSkillApi.rollback(props.skillId, version)

    snackbar.success(`Đã khôi phục nội dung về phiên bản v${version} (tạo bản mới v${restored?.version ?? ''}).`)
    emit('rolledBack', restored)
    await fetchVersions()
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Khôi phục phiên bản Skill thất bại.')
  } finally {
    rollingBackVersion.value = null
  }
}

function close() {
  isOpen.value = false
}

watch(isOpen, open => {
  if (open)
    fetchVersions()
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    width="820"
    max-width="95vw"
  >
    <AppDialogLayout
      close-label="Đóng lịch sử phiên bản Skill"
      @close="close"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              rounded="lg"
              size="40"
            >
              <VIcon
                icon="tabler-history"
                size="22"
              />
            </VAvatar>
          </template>
          <VCardTitle class="text-h5 font-weight-semibold">
            Lịch sử phiên bản Skill
          </VCardTitle>
          <VCardSubtitle>
            {{ props.skillName }} — Hiện tại: <strong>v{{ props.currentVersion }}</strong>
          </VCardSubtitle>
        </VCardItem>
      </template>

      <div class="pa-6 d-flex flex-column gap-4">
        <VAlert
          type="info"
          variant="tonal"
          density="compact"
        >
          Khôi phục (rollback) chỉ đưa lại <strong>nội dung hướng dẫn, file phụ và khai báo phụ thuộc</strong> thành 1 phiên bản mới — <strong>không làm thay đổi quyền Tool của các Agent</strong>.
        </VAlert>

        <div
          v-if="loading"
          class="d-flex justify-center py-8"
        >
          <VProgressCircular
            indeterminate
            color="primary"
          />
        </div>

        <div
          v-else-if="items.length"
          class="rounded border overflow-hidden"
        >
          <VTable density="comfortable">
            <thead>
              <tr>
                <th>Phiên bản</th>
                <th>Ghi chú &amp; Thời gian</th>
                <th>Cấu trúc</th>
                <th class="text-end">
                  Thao tác
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in items"
                :key="row.id"
              >
                <td>
                  <div class="d-flex align-center gap-2">
                    <VChip
                      size="small"
                      :color="Number(row.version) === Number(props.currentVersion) ? 'success' : 'secondary'"
                      variant="tonal"
                      label
                    >
                      v{{ row.version }}
                    </VChip>
                    <code class="text-caption text-medium-emphasis">{{ (row.checksum || '').slice(0, 8) }}</code>
                  </div>
                </td>
                <td>
                  <div class="text-body-2 font-weight-medium">
                    {{ row.change_note || 'Bản lưu phiên bản' }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ formatDate(row.published_at || row.created_at) }}
                  </div>
                </td>
                <td>
                  <div class="d-flex align-center gap-1 flex-wrap">
                    <VChip
                      size="x-small"
                      variant="tonal"
                      :color="getMappingModeMeta(row.mapping_mode).color"
                    >
                      {{ getMappingModeMeta(row.mapping_mode).shortLabel }}
                    </VChip>
                    <VChip
                      v-if="row.files_count > 0"
                      size="x-small"
                      variant="outlined"
                      color="info"
                    >
                      {{ row.files_count }} file
                    </VChip>
                    <span class="text-caption text-medium-emphasis">
                      {{ Number(row.instructions_size || 0).toLocaleString('vi-VN') }} ký tự
                    </span>
                  </div>
                </td>
                <td class="text-end">
                  <VChip
                    v-if="Number(row.version) === Number(props.currentVersion)"
                    size="small"
                    color="success"
                    variant="tonal"
                  >
                    Hiện hành
                  </VChip>
                  <VBtn
                    v-else
                    size="small"
                    variant="tonal"
                    color="primary"
                    prepend-icon="tabler-rotate-2"
                    :loading="rollingBackVersion === row.version"
                    :disabled="rollingBackVersion !== null"
                    @click="handleRollback(row.version)"
                  >
                    Khôi phục
                  </VBtn>
                </td>
              </tr>
            </tbody>
          </VTable>
        </div>

        <div
          v-else
          class="text-center py-8 text-medium-emphasis"
        >
          Chưa có bản snapshot nào cho Skill này.
        </div>
      </div>

      <template #footer>
        <VCardActions class="justify-end w-100">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="close"
          >
            Đóng
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
