<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột phải Studio — Bảng Thông số Properties (khổ giấy,
  kích thước mm, offset, bleed, khe bế), Kết quả bình bài & Tạm tính giá
  DC-A3 và Thanh hành động (Gắn đơn hàng, Xuất PDF/PLT/SVG, Tải file).
  =====================================================================
  PROPS : project, presets, layout, pricing, selectedMaterial, loadingLayout, exporting.
  EMITS : apply-params, change-material, open-link-order, trigger-export, download-file, open-preset-settings.
  =====================================================================
-->
<script setup>
import { computed, reactive, shallowRef, watch } from 'vue'

const props = defineProps({
  project: { type: Object, default: null },
  draftParams: { type: Object, default: null },
  studioMode: { type: String, default: 'artwork' },
  presets: { type: Array, default: () => [] },
  layout: { type: Object, default: null },
  pricing: { type: Object, default: null },
  selectedMaterial: { type: String, default: 'NHUA' },
  loadingLayout: { type: Boolean, default: false },
  exporting: { type: Boolean, default: false },
  downloadingFormat: { type: String, default: null },
  hasBlockingErrors: { type: Boolean, default: false },
})

const emit = defineEmits([
  'changeStudioMode',
  'applyParams',
  'changeMaterial',
  'openLinkOrder',
  'triggerExport',
  'downloadFile',
  'openPresetSettings',
])

const lockRatio = shallowRef(true)
const lockedAspectRatio = shallowRef(1)

const form = reactive({
  sheet_preset_id: null,
  shape: 'circle',
  width_mm: 42,
  height_mm: 42,
  offset_mm: -0.5,
  bleed_mm: 0,
  gap_x_mm: 0,
  gap_y_mm: 0,
  layout_mode: 'auto',
  multi_item_policy: 'separate_sheets',
  cutline_style: 'per_item',
  cutline_overcut_mm: 0,
})

const shapeOptions = [
  { value: 'circle', label: 'Tròn', icon: 'tabler-circle', tip: 'Khuôn bế hình tròn chuẩn đồng tâm' },
  { value: 'rectangle', label: 'Vuông/CN', icon: 'tabler-square', tip: 'Khuôn bế hình vuông hoặc chữ nhật chuẩn' },
  { value: 'ellipse', label: 'Elip', icon: 'tabler-oval-vertical', tip: 'Khuôn bế hình Elip / Oval chuẩn đồng tâm' },
  { value: 'freeform', label: 'Bế theo viền', icon: 'tabler-vector-bezier-2', tip: 'Tự động bế bám sát viền đối tượng sau khi tách nền (Die-cut)' },
]

const layoutModes = [
  { title: 'Tự động tối ưu', value: 'auto' },
  { title: 'Tổ ong ngang (Honeycomb H)', value: 'honeycomb_h' },
  { title: 'Tổ ong dọc (Honeycomb V)', value: 'honeycomb_v' },
  { title: 'Lưới tròn thẳng (Circle Grid)', value: 'circle_grid' },
  { title: 'Lưới thẳng 0° (Grid 0)', value: 'grid_0' },
  { title: 'Lưới xoay 90° (Grid 90)', value: 'grid_90' },
  { title: 'Guillotine 2 khối', value: 'guillotine_2block' },
  { title: 'Die-cut đảo đầu 180°', value: 'freeform_pair_180' },
]

const policyOptions = [
  { title: 'Tách tờ riêng từng mẫu (Mặc định)', value: 'separate_sheets' },
  { title: 'Bình gộp chung tờ', value: 'combined_sheets' },
]

const materialOptions = [
  { title: 'Decal Nhựa sữa (NHUA)', value: 'NHUA' },
  { title: 'Decal Giấy (GIAY)', value: 'GIAY' },
  { title: 'Decal Trong suốt (TRONG)', value: 'TRONG' },
  { title: 'Decal Kraft (KRAFT)', value: 'KRAFT' },
  { title: 'Decal Xi bạc (XI_BAC)', value: 'XI_BAC' },
  { title: 'Decal Hologram (HOLO)', value: 'HOLO' },
]

watch(
  [() => props.project, () => props.draftParams],
  ([p, draft]) => {
    const src = p || draft
    if (!src)
      return

    form.sheet_preset_id = src.sheet_preset_id
    form.shape = src.shape || 'circle'
    form.width_mm = Number(src.width_mm ?? 42)
    form.height_mm = Number(src.height_mm ?? 42)
    if (form.width_mm > 0 && form.height_mm > 0)
      lockedAspectRatio.value = form.width_mm / form.height_mm
    form.offset_mm = Number(src.offset_mm ?? -0.5)
    form.bleed_mm = Number(src.bleed_mm ?? 0)
    form.gap_x_mm = Number(src.gap_x_mm ?? 0)
    form.gap_y_mm = Number(src.gap_y_mm ?? 0)
    form.layout_mode = src.layout_mode || 'auto'
    form.multi_item_policy = src.multi_item_policy || 'separate_sheets'
    form.cutline_style = src.cutline_style || 'per_item'
    form.cutline_overcut_mm = Number(src.cutline_overcut_mm ?? 0)
  },
  { immediate: true },
)

const isCircle = computed(() => form.shape === 'circle')
const canUseSharedGrid = computed(() =>
  form.shape === 'rectangle' && (Number(form.gap_x_mm) <= 0.01 || Number(form.gap_y_mm) <= 0.01),
)
const sharedCutLineCount = computed(() => Array.isArray(props.layout?.shared_cut_lines) ? props.layout.shared_cut_lines.length : 0)
const quickOvercuts = [0, 0.5, 1, 1.5, 2]
const isBlankArtworkDraft = computed(() =>
  props.studioMode === 'artwork' && (!props.project || !(props.project.items?.length > 0)),
)
const itemsPerSheet = computed(() => (isBlankArtworkDraft.value ? 0 : (Number(props.layout?.items_per_sheet) || 0)))
const totalSheets = computed(() => Number(props.layout?.plan?.total_sheets) || (itemsPerSheet.value > 0 ? 1 : 0))
const strategyLabel = computed(() => props.layout?.selected_strategy || props.layout?.strategy || '')
const efficiencyPct = computed(() => {
  const val = Number(props.layout?.utilization_percent ?? props.layout?.efficiency_pct)
  return Number.isFinite(val) ? val.toFixed(1) : '0.0'
})
const breakdown = computed(() => props.layout?.plan?.breakdown ?? [])

const exportsState = computed(() => props.project?.exports ?? { has_pdf: false, has_plt: false, has_svg: false, item_pdfs: [] })
const itemPdfExports = computed(() => Array.isArray(exportsState.value?.item_pdfs) ? exportsState.value.item_pdfs : [])
const hasMultiItemPdfs = computed(() => itemPdfExports.value.length > 1)

function toggleLockRatio() {
  lockRatio.value = !lockRatio.value
  if (lockRatio.value && form.width_mm > 0 && form.height_mm > 0)
    lockedAspectRatio.value = form.width_mm / form.height_mm
}

function onHeightChange(val) {
  const h = Number(val)
  if (!Number.isFinite(h) || h <= 0)
    return

  if (isCircle.value) {
    form.width_mm = h
  } else if (lockRatio.value && lockedAspectRatio.value > 0) {
    form.width_mm = Math.round(h * lockedAspectRatio.value * 10) / 10
  } else if (form.width_mm > 0) {
    lockedAspectRatio.value = form.width_mm / h
  }
  form.height_mm = h
}

function onWidthChange(val) {
  const w = Number(val)
  if (!Number.isFinite(w) || w <= 0)
    return

  if (isCircle.value) {
    form.height_mm = w
  } else if (lockRatio.value && lockedAspectRatio.value > 0) {
    form.height_mm = Math.round((w / lockedAspectRatio.value) * 10) / 10
  } else if (form.height_mm > 0) {
    lockedAspectRatio.value = w / form.height_mm
  }
  form.width_mm = w
}

function onShapeChange(val) {
  form.shape = val
  if (val === 'circle')
    form.height_mm = form.width_mm
  if (val !== 'rectangle' && form.cutline_style === 'shared_grid')
    form.cutline_style = 'per_item'
  applyParams()
}

function setCutlineStyle(style) {
  if (style === 'shared_grid' && !canUseSharedGrid.value)
    return

  form.cutline_style = style
  applyParams()
}

function applyParams() {
  const effectiveCutlineStyle = (form.cutline_style === 'shared_grid' && canUseSharedGrid.value)
    ? 'shared_grid'
    : 'per_item'

  emit('applyParams', {
    sheet_preset_id: form.sheet_preset_id,
    shape: form.shape,
    width_mm: Number(form.width_mm),
    height_mm: isCircle.value ? Number(form.width_mm) : Number(form.height_mm),
    offset_mm: Number(form.offset_mm),
    bleed_mm: Number(form.bleed_mm),
    gap_x_mm: Number(form.gap_x_mm),
    gap_y_mm: Number(form.gap_y_mm),
    layout_mode: form.layout_mode,
    multi_item_policy: form.multi_item_policy,
    cutline_style: effectiveCutlineStyle,
    cutline_overcut_mm: effectiveCutlineStyle === 'shared_grid'
      ? Math.max(0, Math.min(5, Number(form.cutline_overcut_mm) || 0))
      : 0,
  })
}

function formatVnd(amount) {
  return `${Math.round(Number(amount) || 0).toLocaleString('vi-VN')} đ`
}
</script>

<template>
  <div class="imposition-properties d-flex flex-column h-100 overflow-y-auto">
    <!-- Thông số Phôi & Kích thước -->
    <div class="pa-3 border-b">
      <div class="d-flex align-center justify-space-between mb-2">
        <span class="text-subtitle-2 font-weight-semibold">Thông số Bình bài</span>
        <VTooltip text="Cài đặt phôi khổ giấy & bon PDF/PLT">
          <template #activator="{ props: tip }">
            <VBtn
              v-bind="tip"
              icon="tabler-settings"
              size="x-small"
              variant="text"
              color="secondary"
              @click="emit('openPresetSettings')"
            />
          </template>
        </VTooltip>
      </div>

      <VSelect
        v-model="form.sheet_preset_id"
        :items="presets"
        item-title="name"
        item-value="id"
        label="Khổ giấy & Phôi bon"
        density="compact"
        variant="outlined"
        hide-details
        class="mb-3"
        @update:model-value="applyParams"
      />

      <!-- Chế độ làm việc: Bình ảnh (trang trắng tới khi tải ảnh) vs Chỉ bình đường bế -->
      <div class="text-caption text-medium-emphasis mb-1">
        Chế độ bình file
      </div>
      <VBtnToggle
        :model-value="studioMode"
        mandatory
        density="compact"
        color="primary"
        variant="outlined"
        class="w-100 mb-3"
        @update:model-value="emit('changeStudioMode', $event)"
      >
        <VBtn
          value="artwork"
          size="x-small"
          prepend-icon="tabler-photo"
          class="flex-grow-1"
        >
          Bình ảnh
        </VBtn>
        <VBtn
          value="cutline_only"
          size="x-small"
          prepend-icon="tabler-cut"
          class="flex-grow-1"
        >
          Bình đường bế
        </VBtn>
      </VBtnToggle>

      <!-- Chọn hình dạng -->
      <div class="text-caption text-medium-emphasis mb-1">
        Hình dạng con tem
      </div>
      <div class="shape-grid gap-1 mb-3">
        <VBtn
          v-for="opt in shapeOptions"
          :key="opt.value"
          size="x-small"
          :color="form.shape === opt.value ? 'primary' : 'secondary'"
          :variant="form.shape === opt.value ? 'flat' : 'tonal'"
          :prepend-icon="opt.icon"
          :title="opt.tip"
          class="shape-btn"
          @click="onShapeChange(opt.value)"
        >
          {{ opt.label }}
        </VBtn>
      </div>

      <!-- Kích thước Cao × Rộng -->
      <VRow
        dense
        class="mb-1"
      >
        <VCol cols="5">
          <VTextField
            :model-value="form.height_mm"
            type="number"
            step="1"
            min="5"
            :label="isCircle ? 'Đường kính (mm)' : 'Cao (mm)'"
            density="compact"
            variant="outlined"
            hide-details
            @update:model-value="onHeightChange"
            @keydown.enter="applyParams"
          />
        </VCol>
        <VCol
          cols="2"
          class="d-flex align-center justify-center"
        >
          <VBtn
            :icon="lockRatio || isCircle ? 'tabler-lock' : 'tabler-lock-open'"
            size="x-small"
            variant="text"
            :color="lockRatio || isCircle ? 'primary' : 'secondary'"
            :disabled="isCircle"
            @click="toggleLockRatio"
          />
        </VCol>
        <VCol cols="5">
          <VTextField
            :model-value="form.width_mm"
            type="number"
            step="1"
            min="5"
            label="Rộng (mm)"
            :disabled="isCircle"
            density="compact"
            variant="outlined"
            hide-details
            @update:model-value="onWidthChange"
            @keydown.enter="applyParams"
          />
        </VCol>
      </VRow>

      <!-- Offset / Bleed / Gap -->
      <VRow
        dense
        class="mt-2"
      >
        <VCol cols="6">
          <VTextField
            v-model.number="form.offset_mm"
            type="number"
            step="0.5"
            label="Offset bế (mm)"
            density="compact"
            variant="outlined"
            hide-details
            @keydown.enter="applyParams"
          />
        </VCol>
        <VCol cols="6">
          <VTextField
            v-model.number="form.bleed_mm"
            type="number"
            step="0.5"
            min="0"
            label="Tràn lề (mm)"
            density="compact"
            variant="outlined"
            hide-details
            @keydown.enter="applyParams"
          />
        </VCol>
        <VCol cols="6">
          <VTextField
            v-model.number="form.gap_x_mm"
            type="number"
            step="0.5"
            min="0"
            label="Khe bế X (mm)"
            density="compact"
            variant="outlined"
            hide-details
            @keydown.enter="applyParams"
          />
        </VCol>
        <VCol cols="6">
          <VTextField
            v-model.number="form.gap_y_mm"
            type="number"
            step="0.5"
            min="0"
            label="Khe bế Y (mm)"
            density="compact"
            variant="outlined"
            hide-details
            @keydown.enter="applyParams"
          />
        </VCol>
      </VRow>

      <VSelect
        v-model="form.layout_mode"
        :items="layoutModes"
        label="Thuật toán bình"
        density="compact"
        variant="outlined"
        hide-details
        class="mt-2"
      />

      <VSelect
        v-model="form.multi_item_policy"
        :items="policyOptions"
        label="Chính sách nhiều mẫu"
        density="compact"
        variant="outlined"
        hide-details
        class="mt-2"
      />

      <!-- Kiểu đường bế: Bế từng con vs Đường bế liền cắt chung cạnh -->
      <div class="mt-3 pt-2 border-t">
        <div class="d-flex align-center justify-space-between mb-1.5">
          <span class="text-caption font-weight-medium text-medium-emphasis">Kiểu đường bế</span>
          <VChip
            v-if="form.cutline_style === 'shared_grid' && canUseSharedGrid && sharedCutLineCount > 0"
            size="x-small"
            color="success"
            variant="tonal"
          >
            {{ sharedCutLineCount }} nét liền
          </VChip>
        </div>

        <div class="cutline-style-grid">
          <VBtn
            size="x-small"
            :variant="form.cutline_style !== 'shared_grid' || !canUseSharedGrid ? 'flat' : 'tonal'"
            :color="form.cutline_style !== 'shared_grid' || !canUseSharedGrid ? 'primary' : 'secondary'"
            prepend-icon="tabler-box-multiple"
            @click="setCutlineStyle('per_item')"
          >
            Bế từng con
          </VBtn>
          <VBtn
            size="x-small"
            :variant="form.cutline_style === 'shared_grid' && canUseSharedGrid ? 'flat' : 'tonal'"
            :color="form.cutline_style === 'shared_grid' && canUseSharedGrid ? 'primary' : 'secondary'"
            prepend-icon="tabler-grid-4x4"
            :disabled="!canUseSharedGrid"
            @click="setCutlineStyle('shared_grid')"
          >
            Đường bế liền
          </VBtn>
        </div>

        <div
          v-if="!canUseSharedGrid"
          class="text-caption text-disabled mt-1"
        >
          Đường bế liền chỉ bật cho tem <strong>Vuông/CN</strong> có Khe X hoặc Khe Y = <code>0 mm</code>.
        </div>

        <div
          v-else-if="form.cutline_style === 'shared_grid'"
          class="mt-2 pa-2 rounded shared-cut-box"
        >
          <div class="d-flex align-center justify-space-between gap-2 mb-1.5">
            <span class="text-caption font-weight-medium">Cắt quá mép đầu ngoài</span>
            <VTextField
              v-model.number="form.cutline_overcut_mm"
              type="number"
              min="0"
              max="5"
              step="0.5"
              suffix="mm"
              density="compact"
              variant="outlined"
              hide-details
              style="max-width: 88px;"
              @keydown.enter="applyParams"
            />
          </div>
          <div class="d-flex flex-wrap gap-1 mb-1">
            <VChip
              v-for="ov in quickOvercuts"
              :key="ov"
              size="x-small"
              :variant="Math.abs(Number(form.cutline_overcut_mm) - ov) < 0.05 ? 'flat' : 'tonal'"
              :color="Math.abs(Number(form.cutline_overcut_mm) - ov) < 0.05 ? 'primary' : 'secondary'"
              class="cursor-pointer"
              @click="form.cutline_overcut_mm = ov; applyParams()"
            >
              +{{ ov }}mm
            </VChip>
          </div>
          <div class="text-caption text-medium-emphasis">
            Cắt hết nét ngang (→) rồi tới nét dọc (↓); tự né 4 dấu bon đen.
          </div>
        </div>
      </div>

      <VBtn
        block
        color="primary"
        variant="tonal"
        size="small"
        prepend-icon="tabler-calculator"
        :loading="loadingLayout"
        :disabled="isBlankArtworkDraft"
        class="mt-3"
        @click="applyParams"
      >
        {{ isBlankArtworkDraft ? 'Tải ảnh mẫu để tính bố cục' : 'Cập nhật & Tính lại bố cục' }}
      </VBtn>
    </div>

    <!-- Kết quả Bình bài & Báo giá DC-A3 -->
    <div class="pa-3 border-b">
      <div class="d-flex align-center justify-space-between mb-2">
        <span class="text-subtitle-2 font-weight-semibold">Kết quả & Tạm tính</span>
        <VChip
          v-if="strategyLabel"
          size="x-small"
          color="success"
          variant="tonal"
        >
          {{ strategyLabel }}
        </VChip>
      </div>

      <div class="kpi-grid gap-2 mb-3">
        <div class="kpi-box rounded pa-2 text-center">
          <div class="text-h5 font-weight-bold text-primary">
            {{ itemsPerSheet }}
          </div>
          <div class="text-caption text-medium-emphasis">
            Con / tờ
          </div>
        </div>
        <div class="kpi-box rounded pa-2 text-center">
          <div class="text-h5 font-weight-bold text-success">
            {{ totalSheets }}
          </div>
          <div class="text-caption text-medium-emphasis">
            Tổng tờ
          </div>
        </div>
        <div class="kpi-box rounded pa-2 text-center">
          <div class="text-h6 font-weight-bold text-info">
            {{ efficiencyPct }}%
          </div>
          <div class="text-caption text-medium-emphasis">
            Hiệu suất
          </div>
        </div>
      </div>

      <!-- Bảng chia tờ từng mẫu -->
      <div
        v-if="breakdown.length"
        class="mb-3"
      >
        <div class="text-caption font-weight-medium text-medium-emphasis mb-1">
          Bảng tách tờ theo từng mẫu:
        </div>
        <VTable
          density="compact"
          class="breakdown-table rounded border"
        >
          <thead>
            <tr>
              <th class="text-caption px-2">
                Mẫu
              </th>
              <th class="text-caption px-1 text-end">
                Đặt
              </th>
              <th class="text-caption px-1 text-end">
                Tờ
              </th>
              <th class="text-caption px-2 text-end">
                Thực in
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="(row, idx) in breakdown"
              :key="idx"
            >
              <td class="text-caption px-2 text-truncate" style="max-width: 100px;">
                {{ row.label }}
              </td>
              <td class="text-caption px-1 text-end">
                {{ row.requested_qty ?? row.requested }}
              </td>
              <td class="text-caption px-1 text-end font-weight-bold text-primary">
                {{ row.sheets_needed ?? row.sheets }}
              </td>
              <td class="text-caption px-2 text-end">
                {{ row.actual_qty ?? row.produced }}
              </td>
            </tr>
          </tbody>
        </VTable>
      </div>

      <!-- Chọn chất liệu & tạm tính giá DC-A3 -->
      <VSelect
        :model-value="selectedMaterial"
        :items="materialOptions"
        label="Chất liệu tạm tính (DC-A3)"
        density="compact"
        variant="outlined"
        hide-details
        class="mb-2"
        @update:model-value="emit('changeMaterial', $event)"
      />

      <div
        v-if="pricing?.found"
        class="pricing-card rounded pa-2"
      >
        <div class="d-flex justify-space-between text-caption">
          <span class="text-medium-emphasis">Đơn giá bậc sỉ:</span>
          <strong>{{ formatVnd(pricing.unit_price) }} / tờ</strong>
        </div>
        <div class="d-flex justify-space-between align-center mt-1">
          <span class="text-caption text-medium-emphasis">Thành tiền ({{ pricing.total_sheets }} tờ):</span>
          <span class="text-subtitle-1 font-weight-bold text-success">{{ formatVnd(pricing.subtotal) }}</span>
        </div>
        <div
          v-if="pricing.warnings?.length"
          class="text-caption text-warning mt-1"
        >
          {{ pricing.warnings[0] }}
        </div>
      </div>
      <div
        v-else
        class="text-caption text-medium-emphasis"
      >
        Chưa khớp bảng giá DC-A3 cho chất liệu đang chọn.
      </div>
    </div>

    <!-- Hành động & Xuất file sản xuất -->
    <div class="pa-3">
      <div class="d-flex align-center justify-space-between mb-2">
        <span class="text-subtitle-2 font-weight-semibold">Xuất file & Đơn hàng</span>
        <VChip
          v-if="project?.order_id"
          size="x-small"
          color="info"
          variant="tonal"
          prepend-icon="tabler-link"
        >
          Đơn #{{ project.order_id }}
        </VChip>
      </div>

      <VAlert
        v-if="project?.status === 'failed' && project?.last_error"
        type="error"
        variant="tonal"
        density="compact"
        class="mb-2 text-caption"
      >
        {{ project.last_error }}
      </VAlert>

      <VBtn
        block
        variant="outlined"
        color="secondary"
        size="small"
        prepend-icon="tabler-shopping-cart-plus"
        :disabled="!project?.id"
        class="mb-2"
        @click="emit('openLinkOrder')"
      >
        {{ project?.order_id ? `Đổi / Gỡ Đơn #${project.order_id}` : 'Gắn vào Đơn hàng' }}
      </VBtn>

      <VAlert
        v-if="hasBlockingErrors"
        type="error"
        variant="tonal"
        density="compact"
        class="mb-2 text-caption"
      >
        Đường bế đang có lỗi nghiêm trọng (Preflight). Hãy kiểm tra cột bên trái trước khi xuất file sản xuất.
      </VAlert>

      <VBtn
        block
        color="primary"
        prepend-icon="tabler-file-export"
        :loading="exporting || project?.status === 'exporting'"
        :disabled="itemsPerSheet <= 0 || hasBlockingErrors"
        class="mb-2"
        @click="emit('triggerExport')"
      >
        {{ exporting || project?.status === 'exporting' ? 'Đang dựng PDF & PLT...' : 'Xuất PDF In & Bế + PLT' }}
      </VBtn>

      <!-- Khi có từ 2 mẫu trở lên: mỗi mẫu tải 1 file PDF 1-Artboard 6-layer độc lập (không gộp) -->
      <div
        v-if="hasMultiItemPdfs"
        class="d-flex flex-column gap-1 mb-2"
      >
        <div class="text-caption text-medium-emphasis">
          Tải PDF riêng từng mẫu (6 layer Illustrator):
        </div>
        <VBtn
          v-for="(pdfItem, idx) in itemPdfExports"
          :key="pdfItem.item_id ?? idx"
          block
          size="small"
          color="error"
          variant="tonal"
          prepend-icon="tabler-file-type-pdf"
          class="justify-start text-none"
          :loading="downloadingFormat === `pdf:${pdfItem.item_id}`"
          :disabled="exporting || project?.status === 'exporting' || Boolean(downloadingFormat)"
          @click="emit('downloadFile', { format: 'pdf', itemId: pdfItem.item_id, filename: pdfItem.filename })"
        >
          <span class="text-truncate">{{ idx + 1 }}. {{ pdfItem.label }} ({{ pdfItem.copies }} tờ)</span>
        </VBtn>
      </div>

      <div class="d-flex gap-1">
        <VBtn
          v-if="!hasMultiItemPdfs"
          size="small"
          color="error"
          variant="tonal"
          class="flex-grow-1"
          prepend-icon="tabler-file-type-pdf"
          :loading="downloadingFormat === 'pdf'"
          :disabled="!exportsState.has_pdf || exporting || project?.status === 'exporting' || Boolean(downloadingFormat)"
          @click="emit('downloadFile', { format: 'pdf' })"
        >
          PDF
        </VBtn>
        <VBtn
          size="small"
          color="info"
          variant="tonal"
          class="flex-grow-1"
          prepend-icon="tabler-cut"
          :loading="downloadingFormat === 'plt'"
          :disabled="!exportsState.has_plt || exporting || project?.status === 'exporting' || Boolean(downloadingFormat)"
          @click="emit('downloadFile', { format: 'plt' })"
        >
          {{ hasMultiItemPdfs ? 'PLT cắt chung' : 'PLT' }}
        </VBtn>
        <VBtn
          size="small"
          color="success"
          variant="tonal"
          class="flex-grow-1"
          prepend-icon="tabler-vector"
          :loading="downloadingFormat === 'svg'"
          :disabled="!exportsState.has_svg || exporting || project?.status === 'exporting' || Boolean(downloadingFormat)"
          @click="emit('downloadFile', { format: 'svg' })"
        >
          SVG
        </VBtn>
      </div>
    </div>
  </div>
</template>

<style scoped>
.imposition-properties {
  min-block-size: 0;
  overflow-y: auto;
  background: rgb(var(--v-theme-surface));
  border-inline-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.shape-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.shape-btn {
  width: 100%;
  min-width: 0;
}

.kpi-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
}

.kpi-box {
  background: rgba(var(--v-theme-primary), 0.05);
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.pricing-card {
  background: rgba(var(--v-theme-success), 0.08);
  border: 1px solid rgba(var(--v-theme-success), 0.25);
}

.cutline-style-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 6px;
}

.shared-cut-box {
  background: rgba(var(--v-theme-primary), 0.04);
  border: 1px solid rgba(var(--v-theme-primary), 0.16);
}
</style>
