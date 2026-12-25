<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại Tạo / Chỉnh sửa Phôi Khổ Giấy & Upload cặp
  file `.pdf` chứa bon + `.plt` máy bế mẫu cho từng khổ (33×42, 33×48...).
  =====================================================================
  PROPS : modelValue (boolean), preset (object|null).
  EMITS : update:modelValue, saved ({ preset, inspect_warnings }).
  =====================================================================
-->
<script setup>
import { computed, reactive, shallowRef, watch } from 'vue'
import { firstErrorMessage } from '@/utils/api'
import { createPreset, updatePreset } from '../../services/impositionApi'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  preset: { type: Object, default: null },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const snackbar = useSnackbar()
const saving = shallowRef(false)
const pdfFile = shallowRef(null)
const pltFile = shallowRef(null)
const inspectWarnings = shallowRef([])

const form = reactive({
  name: '',
  code: '',
  width_mm: 330,
  height_mm: 420,
  default_gap_mm: 2.0,
  margin_top_mm: 2.5,
  margin_right_mm: 12.0,
  margin_bottom_mm: 2.5,
  margin_left_mm: 12.0,
  is_active: true,
  is_default: false,
  extract_clean_pdf: true,
})

const isEdit = computed(() => Boolean(props.preset?.id))
const dialogTitle = computed(() => (isEdit.value ? `Cập nhật phôi: ${props.preset.name}` : 'Thêm phôi khổ giấy mới'))

watch(
  () => [props.modelValue, props.preset],
  ([open]) => {
    if (!open)
      return

    pdfFile.value = null
    pltFile.value = null
    inspectWarnings.value = []

    const p = props.preset
    form.name = p?.name ?? ''
    form.code = p?.code ?? ''
    form.width_mm = p?.width_mm ?? 330
    form.height_mm = p?.height_mm ?? 420
    form.default_gap_mm = p?.default_gap_mm ?? 2.0
    form.margin_top_mm = p?.margin_top_mm ?? 2.5
    form.margin_right_mm = p?.margin_right_mm ?? 12.0
    form.margin_bottom_mm = p?.margin_bottom_mm ?? 2.5
    form.margin_left_mm = p?.margin_left_mm ?? 12.0
    form.is_active = p ? Boolean(p.is_active) : true
    form.is_default = p ? Boolean(p.is_default) : false
    form.extract_clean_pdf = true
  },
  { immediate: true },
)

function close() {
  emit('update:modelValue', false)
}

function unwrapSingleFile(val) {
  if (Array.isArray(val))
    return val[0] ?? null

  return val instanceof File ? val : null
}

async function submit() {
  if (!form.name.trim() || !form.code.trim()) {
    snackbar.warning('Vui lòng nhập Tên khổ giấy và Mã phôi.')
    return
  }

  saving.value = true
  try {
    const fd = new FormData()
    fd.append('name', form.name.trim())
    fd.append('code', form.code.trim())
    fd.append('width_mm', String(form.width_mm))
    fd.append('height_mm', String(form.height_mm))
    fd.append('default_gap_mm', String(form.default_gap_mm))
    fd.append('margin_top_mm', String(form.margin_top_mm))
    fd.append('margin_right_mm', String(form.margin_right_mm))
    fd.append('margin_bottom_mm', String(form.margin_bottom_mm))
    fd.append('margin_left_mm', String(form.margin_left_mm))
    fd.append('is_active', form.is_active ? '1' : '0')
    fd.append('is_default', form.is_default ? '1' : '0')
    fd.append('extract_clean_pdf', form.extract_clean_pdf ? '1' : '0')

    const pdf = unwrapSingleFile(pdfFile.value)
    const plt = unwrapSingleFile(pltFile.value)
    if (pdf)
      fd.append('template_pdf', pdf)
    if (plt)
      fd.append('template_plt', plt)

    const result = isEdit.value
      ? await updatePreset(props.preset.id, fd)
      : await createPreset(fd)

    inspectWarnings.value = result?.inspect_warnings ?? []
    snackbar.success(isEdit.value ? 'Đã cập nhật phôi khổ giấy.' : 'Đã tạo phôi khổ giấy mới.')
    emit('saved', result)
    close()
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="760"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard>
      <VCardTitle class="d-flex align-center justify-space-between pa-5 pb-3">
        <div class="d-flex align-center gap-2">
          <VIcon
            icon="tabler-file-vector"
            color="primary"
          />
          <span class="text-h6">{{ dialogTitle }}</span>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          @click="close"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5">
        <VRow dense>
          <VCol
            cols="12"
            sm="7"
          >
            <AppTextField
              v-model="form.name"
              label="Tên khổ giấy *"
              placeholder="VD: Khổ 33×42 cm (Malibu chuẩn)"
            />
          </VCol>
          <VCol
            cols="12"
            sm="5"
          >
            <AppTextField
              v-model="form.code"
              label="Mã định danh *"
              placeholder="VD: malibu_330x420"
            />
          </VCol>

          <VCol
            cols="6"
            sm="4"
          >
            <AppTextField
              v-model.number="form.width_mm"
              type="number"
              step="0.5"
              label="Chiều rộng (mm)"
            />
          </VCol>
          <VCol
            cols="6"
            sm="4"
          >
            <AppTextField
              v-model.number="form.height_mm"
              type="number"
              step="0.5"
              label="Chiều cao (mm)"
            />
          </VCol>
          <VCol
            cols="12"
            sm="4"
          >
            <AppTextField
              v-model.number="form.default_gap_mm"
              type="number"
              step="0.5"
              label="Khe bế mặc định (mm)"
            />
          </VCol>

          <VCol
            cols="6"
            sm="3"
          >
            <AppTextField
              v-model.number="form.margin_left_mm"
              type="number"
              step="0.5"
              label="Lề trái (mm)"
            />
          </VCol>
          <VCol
            cols="6"
            sm="3"
          >
            <AppTextField
              v-model.number="form.margin_right_mm"
              type="number"
              step="0.5"
              label="Lề phải (mm)"
            />
          </VCol>
          <VCol
            cols="6"
            sm="3"
          >
            <AppTextField
              v-model.number="form.margin_top_mm"
              type="number"
              step="0.5"
              label="Lề trên (mm)"
            />
          </VCol>
          <VCol
            cols="6"
            sm="3"
          >
            <AppTextField
              v-model.number="form.margin_bottom_mm"
              type="number"
              step="0.5"
              label="Lề dưới (mm)"
            />
          </VCol>
        </VRow>

        <VDivider class="my-4" />

        <div class="text-subtitle-2 font-weight-medium mb-2 d-flex align-center gap-2">
          <VIcon
            icon="tabler-upload"
            size="18"
            color="primary"
          />
          <span>Tải file phôi bon `.PDF` & file máy bế `.PLT` riêng cho khổ này</span>
        </div>

        <VAlert
          type="info"
          variant="tonal"
          density="compact"
          class="mb-4"
        >
          Khi tải file `.PDF` (dù là phôi trắng hay file đã bình sẵn) và `.PLT`, Python Engine sẽ tự động đọc kích thước trang, tọa độ 4 dấu bon, vùng an toàn `safe_box` và header/footer máy bế.
        </VAlert>

        <VRow dense>
          <VCol
            cols="12"
            sm="6"
          >
            <VFileInput
              v-model="pdfFile"
              accept=".pdf,application/pdf"
              label="File phôi PDF chứa bon (.pdf)"
              prepend-icon=""
              prepend-inner-icon="tabler-file-type-pdf"
              variant="outlined"
              density="compact"
              clearable
              :hint="preset?.has_template_pdf ? `Đang dùng: ${preset.template_pdf_path}` : 'Chưa có file PDF'"
              persistent-hint
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
          >
            <VFileInput
              v-model="pltFile"
              accept=".plt,.hpgl,.txt"
              label="File mẫu máy bế (.plt)"
              prepend-icon=""
              prepend-inner-icon="tabler-cut"
              variant="outlined"
              density="compact"
              clearable
              :hint="preset?.has_template_plt ? `Đang dùng: ${preset.template_plt_path}` : 'Chưa có file PLT'"
              persistent-hint
            />
          </VCol>
        </VRow>

        <div class="d-flex flex-wrap align-center gap-x-6 gap-y-2 mt-4">
          <VSwitch
            v-model="form.extract_clean_pdf"
            label="Tự tách phôi bon trắng (xóa tem cũ nếu tải file đã bình)"
            color="primary"
            density="compact"
            hide-details
          />
          <VSwitch
            v-model="form.is_active"
            label="Đang kích hoạt"
            color="success"
            density="compact"
            hide-details
          />
          <VSwitch
            v-model="form.is_default"
            label="Đặt làm khổ mặc định"
            color="warning"
            density="compact"
            hide-details
          />
        </div>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 justify-end gap-2">
        <VBtn
          variant="tonal"
          color="secondary"
          @click="close"
        >
          Hủy
        </VBtn>
        <VBtn
          color="primary"
          :loading="saving"
          prepend-icon="tabler-device-floppy"
          @click="submit"
        >
          {{ isEdit ? 'Lưu & Phân tích lại' : 'Tạo phôi khổ giấy' }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
