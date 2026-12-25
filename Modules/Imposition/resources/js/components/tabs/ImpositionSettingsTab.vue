<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Cài đặt "Bình file & Phôi in" nhúng trong trang
  Cài đặt hệ thống (`Modules/Settings`).
  =====================================================================
  - Hiển thị trạng thái kết nối thời gian thực của Python Graphics Engine.
  - Quản lý danh sách phôi khổ giấy (33×42, 33×48...): mỗi khổ có file
    `.pdf` bon & `.plt` máy bế riêng, vùng làm việc an toàn `safe_box`,
    4 tọa độ bon và nút đặt mặc định / sửa / xóa.
  =====================================================================
-->
<script setup>
import { computed, onMounted, shallowRef } from 'vue'
import { firstErrorMessage } from '@/utils/api'
import { deletePreset, setDefaultPreset } from '../../services/impositionApi'
import { useImpositionStore } from '../../stores/imposition'
import SheetPresetDialog from '../dialogs/SheetPresetDialog.vue'

const store = useImpositionStore()
const snackbar = useSnackbar()
const router = useRouter()

const dialogOpen = shallowRef(false)
const editingPreset = shallowRef(null)
const busyId = shallowRef(null)
const checkingHealth = shallowRef(false)

const engineOnline = computed(() =>
  Boolean(store.engineHealth?.reachable || store.engineHealth?.ok || store.engineHealth?.status === 'ok'),
)

onMounted(async () => {
  await Promise.all([
    refreshHealth(),
    store.fetchPresets(false),
  ])
})

async function refreshHealth() {
  checkingHealth.value = true
  try {
    await store.fetchEngineHealth()
  } finally {
    checkingHealth.value = false
  }
}

function openCreateDialog() {
  editingPreset.value = null
  dialogOpen.value = true
}

function openEditDialog(preset) {
  editingPreset.value = preset
  dialogOpen.value = true
}

async function onPresetSaved(result) {
  await store.fetchPresets(false)
  if (Array.isArray(result?.inspect_warnings) && result.inspect_warnings.length > 0)
    snackbar.warning(`Cảnh báo đọc phôi: ${result.inspect_warnings[0]}`)
}

async function handleSetDefault(preset) {
  busyId.value = preset.id
  try {
    await setDefaultPreset(preset.id)
    await store.fetchPresets(false)
    snackbar.success(`Đã đặt "${preset.name}" làm khổ giấy mặc định.`)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function handleDelete(preset) {
  // eslint-disable-next-line no-alert
  if (!window.confirm(`Xóa phôi khổ giấy "${preset.name}"?`))
    return

  busyId.value = preset.id
  try {
    await deletePreset(preset.id)
    await store.fetchPresets(false)
    snackbar.success('Đã xóa phôi khổ giấy.')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

function formatSafeBox(preset) {
  const sb = preset?.safe_box_json
  if (!sb)
    return 'Tự tính theo lề'

  return `${sb.width} × ${sb.height} mm (gốc ${sb.x}, ${sb.y})`
}
</script>

<template>
  <div class="d-flex flex-column gap-5">
    <!-- Trạng thái Python Graphics Engine -->
    <VCard>
      <VCardText class="d-flex flex-wrap align-center justify-space-between gap-4">
        <div class="d-flex align-center gap-3">
          <VAvatar
            :color="engineOnline ? 'success' : 'error'"
            variant="tonal"
            size="44"
            rounded
          >
            <VIcon
              :icon="engineOnline ? 'tabler-cpu' : 'tabler-cpu-off'"
              size="24"
            />
          </VAvatar>
          <div>
            <div class="d-flex align-center gap-2">
              <span class="text-subtitle-1 font-weight-semibold">Python Graphics Engine (OpenCV + PyMuPDF)</span>
              <VChip
                :color="engineOnline ? 'success' : 'error'"
                size="x-small"
                variant="tonal"
              >
                {{ engineOnline ? 'Đang hoạt động' : 'Chưa kết nối' }}
              </VChip>
            </div>
            <div class="text-body-2 text-medium-emphasis">
              <template v-if="engineOnline">
                Phiên bản {{ store.engineHealth?.version || '1.0' }} · Dịch vụ nội bộ sẵn sàng bình bài, tách nền Flood-Fill & xuất PDF/PLT.
              </template>
              <template v-else>
                {{ store.engineHealth?.error || 'Hãy khởi động python-engine tại 127.0.0.1:8001 (run-dev.ps1).' }}
              </template>
            </div>
          </div>
        </div>

        <div class="d-flex align-center gap-2">
          <VBtn
            variant="tonal"
            color="secondary"
            size="small"
            prepend-icon="tabler-refresh"
            :loading="checkingHealth"
            @click="refreshHealth"
          >
            Kiểm tra lại
          </VBtn>
          <VBtn
            color="primary"
            size="small"
            prepend-icon="tabler-layout-grid-add"
            @click="router.push({ name: 'admin-imposition' })"
          >
            Mở Bình File Studio
          </VBtn>
        </div>
      </VCardText>
    </VCard>

    <!-- Danh sách phôi khổ giấy & Bon máy bế -->
    <VCard>
      <VCardTitle class="d-flex flex-wrap align-center justify-space-between gap-3 pa-5 pb-3">
        <div>
          <div class="text-h6 font-weight-medium">
            Danh sách Phôi Khổ Giấy & Bon Máy Bế
          </div>
          <div class="text-body-2 text-medium-emphasis">
            Mỗi khổ giấy (33×42, 33×48...) lưu riêng file `.PDF` chứa 4 dấu bon và `.PLT` mẫu để xuất file in-bế khớp 100%.
          </div>
        </div>
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="openCreateDialog"
        >
          Thêm khổ giấy
        </VBtn>
      </VCardTitle>

      <VDivider />

      <VCardText
        v-if="store.loadingPresets"
        class="py-8 text-center"
      >
        <VProgressCircular
          indeterminate
          color="primary"
        />
      </VCardText>

      <VCardText
        v-else-if="!store.presets.length"
        class="py-8 text-center text-medium-emphasis"
      >
        Chưa có phôi khổ giấy nào. Hãy bấm <strong>Thêm khổ giấy</strong> để khởi tạo.
      </VCardText>

      <VTable
        v-else
        density="comfortable"
      >
        <thead>
          <tr>
            <th>Khổ giấy / Mã</th>
            <th>Kích thước & Vùng an toàn</th>
            <th>Phôi Bon & Máy bế</th>
            <th>Khe bế</th>
            <th>Trạng thái</th>
            <th class="text-end">
              Thao tác
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="preset in store.presets"
            :key="preset.id"
          >
            <td>
              <div class="d-flex align-center gap-2 py-2">
                <div>
                  <div class="font-weight-medium d-flex align-center gap-2">
                    <span>{{ preset.name }}</span>
                    <VChip
                      v-if="preset.is_default"
                      color="warning"
                      size="x-small"
                      variant="tonal"
                      prepend-icon="tabler-star-filled"
                    >
                      Mặc định
                    </VChip>
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    <code>{{ preset.code }}</code>
                  </div>
                </div>
              </div>
            </td>
            <td>
              <div class="text-body-2 font-weight-medium">
                {{ preset.width_mm }} × {{ preset.height_mm }} mm
              </div>
              <div class="text-caption text-medium-emphasis">
                Vùng an toàn: {{ formatSafeBox(preset) }}
              </div>
            </td>
            <td>
              <div class="d-flex flex-wrap gap-1">
                <VChip
                  size="x-small"
                  :color="preset.has_template_pdf ? 'success' : 'secondary'"
                  variant="tonal"
                  prepend-icon="tabler-file-type-pdf"
                >
                  {{ preset.has_template_pdf ? 'PDF Bon ✓' : 'Chưa có PDF' }}
                </VChip>
                <VChip
                  size="x-small"
                  :color="preset.has_template_plt ? 'info' : 'secondary'"
                  variant="tonal"
                  prepend-icon="tabler-cut"
                >
                  {{ preset.has_template_plt ? 'PLT Mẫu ✓' : 'PLT mặc định' }}
                </VChip>
                <VChip
                  v-if="Array.isArray(preset.marks_json) && preset.marks_json.length"
                  size="x-small"
                  color="primary"
                  variant="tonal"
                >
                  {{ preset.marks_json.length }} bon
                </VChip>
              </div>
            </td>
            <td>
              <span class="text-body-2">{{ preset.default_gap_mm }} mm</span>
            </td>
            <td>
              <VChip
                size="x-small"
                :color="preset.is_active ? 'success' : 'secondary'"
                variant="tonal"
              >
                {{ preset.is_active ? 'Hoạt động' : 'Tạm ẩn' }}
              </VChip>
            </td>
            <td class="text-end">
              <div class="d-inline-flex align-center gap-1">
                <VTooltip
                  v-if="!preset.is_default"
                  text="Đặt làm khổ mặc định"
                >
                  <template #activator="{ props: tip }">
                    <VBtn
                      v-bind="tip"
                      icon="tabler-star"
                      size="small"
                      variant="text"
                      color="warning"
                      :loading="busyId === preset.id"
                      @click="handleSetDefault(preset)"
                    />
                  </template>
                </VTooltip>
                <VTooltip text="Chỉnh sửa / Tải file PDF & PLT">
                  <template #activator="{ props: tip }">
                    <VBtn
                      v-bind="tip"
                      icon="tabler-edit"
                      size="small"
                      variant="text"
                      color="primary"
                      @click="openEditDialog(preset)"
                    />
                  </template>
                </VTooltip>
                <VTooltip text="Xóa phôi khổ giấy">
                  <template #activator="{ props: tip }">
                    <VBtn
                      v-bind="tip"
                      icon="tabler-trash"
                      size="small"
                      variant="text"
                      color="error"
                      :disabled="preset.is_default"
                      :loading="busyId === preset.id"
                      @click="handleDelete(preset)"
                    />
                  </template>
                </VTooltip>
              </div>
            </td>
          </tr>
        </tbody>
      </VTable>
    </VCard>

    <SheetPresetDialog
      v-model="dialogOpen"
      :preset="editingPreset"
      @saved="onPresetSaved"
    />
  </div>
</template>
