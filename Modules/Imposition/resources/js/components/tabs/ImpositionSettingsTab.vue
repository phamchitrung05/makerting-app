<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Cài đặt "Bình file & Phôi in" nhúng trong trang
  Cài đặt hệ thống (`Modules/Settings`).
  =====================================================================
  - Quản lý cấu hình tự động dọn file bình bài quá N ngày (`group = 'imposition'`)
    qua `useSettingsGroup('imposition')`.
  - Quản lý danh sách phôi khổ giấy (33×42, 33×48...): mỗi khổ có file
    `.pdf` bon & `.plt` máy bế riêng, vùng làm việc an toàn `safe_box`,
    4 tọa độ bon và nút đặt mặc định / sửa / xóa.
  - Trạng thái hạ tầng Python Engine dùng chung được quản lý riêng tại
    tab "API & Tích hợp" (`Modules/Settings`).
  =====================================================================
-->
<script setup>
import { onMounted, shallowRef } from 'vue'
import { useSettingsGroup } from '@modules/Settings/resources/js/composables/useSettingsGroup'
import { firstErrorMessage } from '@/utils/api'
import { deletePreset, setDefaultPreset } from '../../services/impositionApi'
import { useImpositionStore } from '../../stores/imposition'
import SheetPresetDialog from '../dialogs/SheetPresetDialog.vue'

const store = useImpositionStore()
const snackbar = useSnackbar()
const router = useRouter()

const {
  form: retentionForm,
  loading: loadingRetention,
  saving: savingRetention,
  conflict: retentionConflict,
  errors: retentionErrors,
  snack: retentionSnack,
  load: loadRetentionSettings,
  save: saveRetentionSettings,
} = useSettingsGroup('imposition')

const dialogOpen = shallowRef(false)
const editingPreset = shallowRef(null)
const busyId = shallowRef(null)

onMounted(async () => {
  await Promise.all([
    store.fetchPresets(false),
    loadRetentionSettings(),
  ])
})

async function saveSettings() {
  const days = Number(retentionForm.value.file_retention_days)
  retentionForm.value.file_retention_days = Number.isFinite(days) ? Math.max(0, Math.min(365, Math.trunc(days))) : 7

  return await saveRetentionSettings()
}

defineExpose({ saveSettings })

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

  const base = `${sb.width} × ${sb.height} mm (gốc ${sb.x}, ${sb.y})`
  const keepoutCount = Array.isArray(sb.keepout_rects) ? sb.keepout_rects.length : 0

  return keepoutCount > 0 ? `${base} · né ${keepoutCount} góc bon` : base
}
</script>

<template>
  <div class="d-flex flex-column gap-5">
    <!-- Cấu hình dọn file bình bài quá N ngày -->
    <VCard :loading="loadingRetention">
      <VCardTitle class="d-flex flex-wrap align-center justify-space-between gap-3 pa-5 pb-3">
        <div>
          <div class="text-h6 font-weight-medium">
            Tự động dọn file bình bài quá hạn
          </div>
          <div class="text-body-2 text-medium-emphasis">
            Cấu hình số ngày giữ file xuất (PDF/PLT/SVG) và phiên nháp chưa gắn đơn hàng để tránh đầy dung lượng VPS.
          </div>
        </div>
        <VBtn
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="savingRetention"
          :disabled="loadingRetention"
          @click="saveSettings"
        >
          Lưu cấu hình
        </VBtn>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5">
        <VAlert
          v-if="retentionConflict"
          type="warning"
          variant="tonal"
          class="mb-4"
        >
          Cấu hình Bình file vừa được cập nhật từ phiên khác.
          <template #append>
            <VBtn
              size="small"
              variant="tonal"
              @click="loadRetentionSettings"
            >
              Tải lại
            </VBtn>
          </template>
        </VAlert>

        <VRow align="center">
          <VCol
            cols="12"
            md="5"
          >
            <AppTextField
              v-model.number="retentionForm.file_retention_days"
              type="number"
              min="0"
              max="365"
              step="1"
              label="Số ngày giữ file bình bài (N ngày)"
              suffix="ngày"
              hint="Nhập 0 để tạm tắt tự động xóa. Mặc định: 7 ngày."
              persistent-hint
              :error-messages="retentionErrors.file_retention_days"
            />
          </VCol>
          <VCol
            cols="12"
            md="7"
          >
            <VAlert
              type="info"
              variant="tonal"
              density="compact"
              icon="tabler-terminal-2"
              class="mb-0"
            >
              <div class="text-body-2">
                Lệnh <code>php artisan imposition:cleanup-temp</code> tự động chạy mỗi ngày lúc <strong>03:30</strong>:
                xóa các file xuất nặng (PDF/PLT/SVG) quá <strong>{{ retentionForm.file_retention_days ?? 7 }} ngày</strong> (vẫn giữ lịch sử &amp; đơn hàng),
                dọn phiên nháp/lỗi chưa gắn đơn và thư mục tạm mồ côi.
              </div>
            </VAlert>
          </VCol>
        </VRow>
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
        <div class="d-flex align-center gap-2">
          <VBtn
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-layout-grid-add"
            @click="router.push({ name: 'admin-imposition' })"
          >
            Mở Bình File Studio
          </VBtn>
          <VBtn
            color="primary"
            prepend-icon="tabler-plus"
            @click="openCreateDialog"
          >
            Thêm khổ giấy
          </VBtn>
        </div>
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

    <VSnackbar
      v-model="retentionSnack.show"
      :color="retentionSnack.color"
      location="bottom end"
      timeout="3000"
    >
      {{ retentionSnack.text }}
    </VSnackbar>
  </div>
</template>
