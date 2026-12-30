<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel Lịch sử Phiên bản bất biến & Khôi phục (Rollback)
  1 chạm cho Visual Style V2 (`VisualStyleVersionsPanel.vue`).
  =====================================================================
-->
<script setup>
import { onMounted, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { visualStyleV2Api } from '../../services/visualStyleV2Api'

const props = defineProps({
  styleId: {
    type: Number,
    required: true,
  },
})

const emit = defineEmits(['rolledBack'])

const snackbar = useSnackbar()
const loading = shallowRef(false)
const busyVersion = shallowRef(null)
const activeVersion = ref(1)
const versions = ref([])

async function loadVersions() {
  loading.value = true
  try {
    const res = await visualStyleV2Api.listVersions(props.styleId)

    activeVersion.value = Number(res?.active_version_number ?? 1)
    versions.value = Array.isArray(res?.items) ? res.items : []
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    loading.value = false
  }
}

async function handleRollback(ver) {
  busyVersion.value = ver.version_number
  try {
    const res = await visualStyleV2Api.rollback(props.styleId, ver.version_number)

    snackbar.success(`Đã khôi phục về v${ver.version_number} (ghi nhận audit v${res?.version?.version_number}).`)
    await loadVersions()
    emit('rolledBack', res)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyVersion.value = null
  }
}

onMounted(loadVersions)

defineExpose({ loadVersions })
</script>

<template>
  <VCard>
    <VCardItem>
      <VCardTitle>Lịch sử Phiên bản &amp; Hoàn tác (Rollback)</VCardTitle>
      <VCardSubtitle>
        Phiên bản đang chạy: <strong>v{{ activeVersion }}</strong>. Khi hoàn tác, bản nháp đang so dở (nếu có) vẫn được giữ nguyên.
      </VCardSubtitle>
      <template #append>
        <VBtn
          size="small"
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-refresh"
          :loading="loading"
          @click="loadVersions"
        >
          Làm mới
        </VBtn>
      </template>
    </VCardItem>

    <VCardText>
      <VTable
        v-if="versions.length"
        density="compact"
      >
        <thead>
          <tr>
            <th>Phiên bản</th>
            <th>Schema / Preset</th>
            <th>Ghi chú thay đổi</th>
            <th>Nguồn ảnh</th>
            <th>Thời gian</th>
            <th class="text-end">
              Thao tác
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="v in versions"
            :key="v.id"
          >
            <td>
              <VChip
                size="small"
                :color="v.version_number === activeVersion ? 'success' : 'secondary'"
                :variant="v.version_number === activeVersion ? 'flat' : 'tonal'"
              >
                v{{ v.version_number }}
                <template v-if="v.version_number === activeVersion">
                  · Đang dùng
                </template>
              </VChip>
            </td>
            <td class="text-caption">
              v{{ v.schema_version }} · {{ v.design_type }}
            </td>
            <td class="text-body-2">
              {{ v.change_note || '—' }}
            </td>
            <td class="text-caption">
              <span v-if="v.source_reference_ids_json?.length">
                #{{ v.source_reference_ids_json.join(', #') }}
              </span>
              <span v-else>—</span>
            </td>
            <td class="text-caption text-medium-emphasis">
              {{ v.published_at || v.created_at }}
            </td>
            <td class="text-end">
              <VBtn
                v-if="v.version_number !== activeVersion"
                size="x-small"
                variant="tonal"
                color="warning"
                prepend-icon="tabler-arrow-back-up"
                :loading="busyVersion === v.version_number"
                @click="handleRollback(v)"
              >
                Khôi phục
              </VBtn>
            </td>
          </tr>
        </tbody>
      </VTable>

      <div
        v-else
        class="text-center py-6 text-medium-emphasis"
      >
        Chưa có bản chụp phiên bản nào.
      </div>
    </VCardText>
  </VCard>
</template>
