<!--
  =====================================================================
  CHỨC NĂNG FILE: Card cấu hình 5 phân vùng DNA thị giác & Quy tắc chủ thể
  dùng chung cho màn hình Tạo mới và Chỉnh sửa Visual Style.
  =====================================================================

  Tách từ VisualStyleCreate để tránh lặp lại biểu mẫu 6 tab (5 phân vùng DNA
  + Quy tắc chủ thể + Bảng màu hex), đồng thời giữ immutable updates chuẩn
  Vue (`update:modelValue`) không mutate props trực tiếp.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Object dna), dnaFields, preserveSuggestions, forbiddenSuggestions.
  - OUTPUT: Emit `update:modelValue(nextDna)` mỗi khi người dùng chỉnh trường DNA.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import {
  dnaFieldLabel,
  dnaFieldOptions,
  dnaSectionLabel,
} from '../utils/visualDna'

const props = defineProps({
  modelValue: {
    type: Object,
    required: true,
  },
  dnaFields: {
    type: Object,
    default: () => ({}),
  },
  preserveSuggestions: {
    type: Array,
    default: () => [],
  },
  forbiddenSuggestions: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:modelValue'])

const snackbar = useSnackbar()
const dnaSectionTab = ref('composition')
const newHexInput = ref('')

const sectionLabel = (section, fallback) => dnaSectionLabel(props.dnaFields, section, fallback)
const fieldLabel = (section, field, fallback) => dnaFieldLabel(props.dnaFields, section, field, fallback)

const compositionAngleOptions = computed(() => dnaFieldOptions(props.dnaFields, 'composition', 'camera_angle'))
const compositionFramingOptions = computed(() => dnaFieldOptions(props.dnaFields, 'composition', 'framing_rule'))
const compositionDofOptions = computed(() => dnaFieldOptions(props.dnaFields, 'composition', 'depth_of_field'))
const compositionNegativeSpaceOptions = computed(() => dnaFieldOptions(props.dnaFields, 'composition', 'negative_space'))

const cameraLensOptions = computed(() => dnaFieldOptions(props.dnaFields, 'camera', 'lens_type'))
const cameraMediumOptions = computed(() => dnaFieldOptions(props.dnaFields, 'camera', 'shot_medium'))
const cameraPhotographyStyleOptions = computed(() => dnaFieldOptions(props.dnaFields, 'camera', 'photography_style'))
const cameraPerspectiveOptions = computed(() => dnaFieldOptions(props.dnaFields, 'camera', 'perspective'))

const lightingToneOptions = computed(() => dnaFieldOptions(props.dnaFields, 'lighting', 'tone'))
const lightingKeyLightOptions = computed(() => dnaFieldOptions(props.dnaFields, 'lighting', 'key_light'))
const lightingShadowStyleOptions = computed(() => dnaFieldOptions(props.dnaFields, 'lighting', 'shadow_style'))

const environmentSettingOptions = computed(() => dnaFieldOptions(props.dnaFields, 'environment', 'setting'))
const environmentAtmosphereOptions = computed(() => dnaFieldOptions(props.dnaFields, 'environment', 'atmosphere'))

const colorTemperatureOptions = computed(() => dnaFieldOptions(props.dnaFields, 'color_mood', 'temperature'))
const colorContrastOptions = computed(() => dnaFieldOptions(props.dnaFields, 'color_mood', 'contrast'))
const colorGradeOptions = computed(() => dnaFieldOptions(props.dnaFields, 'color_mood', 'grade'))
const colorAestheticOptions = computed(() => dnaFieldOptions(props.dnaFields, 'color_mood', 'color_aesthetic'))

const paletteHexList = computed(() => {
  const list = props.modelValue?.color_mood?.palette_hex

  return Array.isArray(list) ? list : []
})

/*
 * CHỨC NĂNG: Cập nhật bất biến một trường trong phân vùng DNA.
 * INPUT: section (string), field (string), value (any).
 * OUTPUT: void (emit update:modelValue).
 */
function updateSectionField(section, field, value) {
  const current = props.modelValue || {}
  const currentSection = current[section] && typeof current[section] === 'object' ? current[section] : {}

  emit('update:modelValue', {
    ...current,
    [section]: {
      ...currentSection,
      [field]: value,
    },
  })
}

/*
 * CHỨC NĂNG: Cập nhật bất biến một trường cấp gốc của object DNA (`style_constraints`, ...).
 * INPUT: field (string), value (any).
 * OUTPUT: void (emit update:modelValue).
 */
function updateRootField(field, value) {
  emit('update:modelValue', {
    ...(props.modelValue || {}),
    [field]: value,
  })
}

/*
 * CHỨC NĂNG: Thêm mã màu hex hợp lệ vào `color_mood.palette_hex` (tối đa 6 màu).
 * INPUT: hexCandidate (string tùy chọn).
 * OUTPUT: void.
 */
function addPaletteHex(hexCandidate) {
  const source = typeof hexCandidate === 'string' ? hexCandidate : newHexInput.value
  const raw = String(source || '').trim().toUpperCase()
  const formatted = raw.startsWith('#') ? raw : `#${raw}`

  if (!/^#[0-9A-F]{6}$/.test(formatted))
    return snackbar.warning('Mã màu cần đúng định dạng #RRGGBB (ví dụ: #38BDF8).')

  const current = paletteHexList.value
  if (current.includes(formatted))
    return snackbar.info(`Mã màu ${formatted} đã có trong bảng màu.`)

  if (current.length >= 6)
    return snackbar.warning('Bảng màu DNA hỗ trợ tối đa 6 màu.')

  updateSectionField('color_mood', 'palette_hex', [...current, formatted])
  newHexInput.value = ''
}

/*
 * CHỨC NĂNG: Gỡ một mã màu khỏi bảng màu DNA.
 * INPUT: hex (string).
 * OUTPUT: void.
 */
function removePaletteHex(hex) {
  updateSectionField(
    'color_mood',
    'palette_hex',
    paletteHexList.value.filter(item => item !== hex),
  )
}
</script>

<template>
  <VCard>
    <VCardItem>
      <VCardTitle class="text-subtitle-1 font-weight-medium">
        Cấu hình 5 Phân vùng DNA thị giác
      </VCardTitle>
      <VCardSubtitle class="text-body-2">
        Thiết lập chi tiết 5 phân vùng thị giác và quy tắc chủ thể dùng để sinh ảnh
      </VCardSubtitle>
    </VCardItem>

    <VCardText>
      <VTabs
        v-model="dnaSectionTab"
        show-arrows
      >
        <VTab value="composition">
          1. {{ sectionLabel('composition', 'Bố cục mặc định') }}
        </VTab>
        <VTab value="camera">
          2. {{ sectionLabel('camera', 'Ống kính & Chất ảnh') }}
        </VTab>
        <VTab value="lighting">
          3. {{ sectionLabel('lighting', 'Ánh sáng') }}
        </VTab>
        <VTab value="environment">
          4. {{ sectionLabel('environment', 'Bối cảnh') }}
        </VTab>
        <VTab value="color_mood">
          5. {{ sectionLabel('color_mood', 'Màu sắc & Hơi hướng ảnh') }}
        </VTab>
        <VTab value="rules">
          6. Quy tắc chủ thể
        </VTab>
      </VTabs>

      <VDivider class="my-4" />

      <VWindow v-model="dnaSectionTab">
        <!-- 1. Composition -->
        <VWindowItem value="composition">
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.composition?.framing_rule ?? null"
                :label="fieldLabel('composition', 'framing_rule', 'Quy tắc khung hình')"
                :items="compositionFramingOptions"
                clearable
                placeholder="Chọn quy tắc khung hình"
                @update:model-value="val => updateSectionField('composition', 'framing_rule', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.composition?.depth_of_field ?? null"
                :label="fieldLabel('composition', 'depth_of_field', 'Độ sâu trường ảnh')"
                :items="compositionDofOptions"
                clearable
                placeholder="Chọn độ sâu trường ảnh"
                @update:model-value="val => updateSectionField('composition', 'depth_of_field', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.composition?.camera_angle ?? null"
                :label="fieldLabel('composition', 'camera_angle', 'Góc máy mặc định')"
                :items="compositionAngleOptions"
                clearable
                placeholder="Chọn góc máy mặc định"
                @update:model-value="val => updateSectionField('composition', 'camera_angle', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.composition?.negative_space ?? null"
                :label="fieldLabel('composition', 'negative_space', 'Khoảng trống bố cục')"
                :items="compositionNegativeSpaceOptions"
                clearable
                placeholder="Chọn khoảng trống bố cục"
                @update:model-value="val => updateSectionField('composition', 'negative_space', val)"
              />
            </VCol>
          </VRow>

          <div class="text-caption text-medium-emphasis mt-3">
            Các thông số bố cục này là mặc định của DNA — có thể bỏ trống để đổi tự do hoặc ghi đè khi tạo ảnh mới.
          </div>
        </VWindowItem>

        <!-- 2. Camera -->
        <VWindowItem value="camera">
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.camera?.photography_style ?? null"
                :label="fieldLabel('camera', 'photography_style', 'Thể loại nhiếp ảnh')"
                :items="cameraPhotographyStyleOptions"
                clearable
                placeholder="Du lịch di sản / Đường phố / Sản phẩm"
                @update:model-value="val => updateSectionField('camera', 'photography_style', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.camera?.shot_medium ?? null"
                :label="fieldLabel('camera', 'shot_medium', 'Chất liệu ảnh')"
                :items="cameraMediumOptions"
                clearable
                placeholder="Ảnh thật / Phim analog / Tạp chí"
                @update:model-value="val => updateSectionField('camera', 'shot_medium', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.camera?.lens_type ?? null"
                :label="fieldLabel('camera', 'lens_type', 'Ống kính / Tiêu cự')"
                :items="cameraLensOptions"
                clearable
                placeholder="Chọn ống kính"
                @update:model-value="val => updateSectionField('camera', 'lens_type', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.camera?.perspective ?? null"
                :label="fieldLabel('camera', 'perspective', 'Khoảng cách chụp mặc định')"
                :items="cameraPerspectiveOptions"
                clearable
                placeholder="Chọn khoảng cách chụp"
                @update:model-value="val => updateSectionField('camera', 'perspective', val)"
              />
            </VCol>
          </VRow>

          <div class="text-caption text-medium-emphasis mt-3">
            Thể loại, ống kính và khoảng cách chụp là mặc định của DNA — có thể bỏ trống hoặc chọn ghi đè khi tạo ảnh mới.
          </div>
        </VWindowItem>

        <!-- 3. Lighting -->
        <VWindowItem value="lighting">
          <VRow>
            <VCol
              cols="12"
              md="4"
            >
              <AppSelect
                :model-value="modelValue.lighting?.tone ?? null"
                :label="fieldLabel('lighting', 'tone', 'Tông ánh sáng')"
                :items="lightingToneOptions"
                clearable
                placeholder="Chọn tông ánh sáng"
                @update:model-value="val => updateSectionField('lighting', 'tone', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="4"
            >
              <AppSelect
                :model-value="modelValue.lighting?.key_light ?? null"
                :label="fieldLabel('lighting', 'key_light', 'Nguồn sáng chính')"
                :items="lightingKeyLightOptions"
                clearable
                placeholder="Chọn nguồn sáng"
                @update:model-value="val => updateSectionField('lighting', 'key_light', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="4"
            >
              <AppSelect
                :model-value="modelValue.lighting?.shadow_style ?? null"
                :label="fieldLabel('lighting', 'shadow_style', 'Kiểu bóng đổ')"
                :items="lightingShadowStyleOptions"
                clearable
                placeholder="Chọn kiểu bóng đổ"
                @update:model-value="val => updateSectionField('lighting', 'shadow_style', val)"
              />
            </VCol>
          </VRow>
        </VWindowItem>

        <!-- 4. Environment -->
        <VWindowItem value="environment">
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.environment?.setting ?? null"
                :label="fieldLabel('environment', 'setting', 'Môi trường bối cảnh')"
                :items="environmentSettingOptions"
                clearable
                placeholder="Chọn môi trường"
                @update:model-value="val => updateSectionField('environment', 'setting', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.environment?.atmosphere ?? null"
                :label="fieldLabel('environment', 'atmosphere', 'Bầu không khí')"
                :items="environmentAtmosphereOptions"
                clearable
                placeholder="Chọn không khí"
                @update:model-value="val => updateSectionField('environment', 'atmosphere', val)"
              />
            </VCol>
            <VCol cols="12">
              <AppTextarea
                :model-value="modelValue.environment?.backdrop ?? ''"
                :label="fieldLabel('environment', 'backdrop', 'Mô tả hậu cảnh')"
                placeholder="Ví dụ: Nền studio xám đậm bề mặt lì, có ánh phản chiếu xanh dịu phía sau..."
                rows="2"
                @update:model-value="val => updateSectionField('environment', 'backdrop', val)"
              />
            </VCol>
          </VRow>
        </VWindowItem>

        <!-- 5. Color & Mood -->
        <VWindowItem value="color_mood">
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.color_mood?.color_aesthetic ?? null"
                :label="fieldLabel('color_mood', 'color_aesthetic', 'Hơi hướng màu ảnh')"
                :items="colorAestheticOptions"
                clearable
                placeholder="Cổ kính hoài niệm / Phim cổ điển / Hiện đại"
                @update:model-value="val => updateSectionField('color_mood', 'color_aesthetic', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.color_mood?.temperature ?? null"
                :label="fieldLabel('color_mood', 'temperature', 'Nhiệt độ màu')"
                :items="colorTemperatureOptions"
                clearable
                placeholder="Chọn nhiệt độ"
                @update:model-value="val => updateSectionField('color_mood', 'temperature', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.color_mood?.contrast ?? null"
                :label="fieldLabel('color_mood', 'contrast', 'Độ tương phản')"
                :items="colorContrastOptions"
                clearable
                placeholder="Chọn tương phản"
                @update:model-value="val => updateSectionField('color_mood', 'contrast', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="modelValue.color_mood?.grade ?? null"
                :label="fieldLabel('color_mood', 'grade', 'Grade màu')"
                :items="colorGradeOptions"
                clearable
                placeholder="Chọn color grade"
                @update:model-value="val => updateSectionField('color_mood', 'grade', val)"
              />
            </VCol>

            <VCol cols="12">
              <div class="d-flex align-end gap-3 mb-3">
                <AppTextField
                  v-model="newHexInput"
                  :label="`Thêm mã màu ${fieldLabel('color_mood', 'palette_hex', 'Bảng màu')} (#RRGGBB)`"
                  placeholder="#38BDF8"
                  class="flex-grow-1"
                  @keyup.enter="addPaletteHex"
                />
                <VBtn
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-plus"
                  @click="addPaletteHex"
                >
                  Thêm
                </VBtn>
              </div>

              <div class="text-caption text-medium-emphasis mb-2">
                Bảng màu hiện tại ({{ paletteHexList.length }}/6 — bấm × để gỡ):
              </div>
              <div class="d-flex flex-wrap gap-2">
                <VChip
                  v-for="hex in paletteHexList"
                  :key="hex"
                  size="small"
                  variant="tonal"
                  color="secondary"
                  closable
                  @click:close="removePaletteHex(hex)"
                >
                  <span
                    class="hex-dot me-2"
                    :style="{ backgroundColor: hex }"
                  />
                  {{ hex }}
                </VChip>
                <span
                  v-if="!paletteHexList.length"
                  class="text-caption text-disabled"
                >
                  Chưa chọn mã màu nào
                </span>
              </div>
            </VCol>
          </VRow>
        </VWindowItem>

        <!-- 6. Subject rules & Style constraints -->
        <VWindowItem value="rules">
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppCombobox
                :model-value="modelValue.subject_rules?.preserve ?? []"
                label="Yếu tố cần bảo toàn"
                :items="preserveSuggestions"
                multiple
                chips
                closable-chips
                placeholder="Chọn hoặc gõ tiếng Việt rồi Enter"
                @update:model-value="val => updateSectionField('subject_rules', 'preserve', val)"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppCombobox
                :model-value="modelValue.subject_rules?.forbidden ?? []"
                label="Yếu tố cấm xuất hiện"
                :items="forbiddenSuggestions"
                multiple
                chips
                closable-chips
                placeholder="Chọn hoặc gõ tiếng Việt rồi Enter"
                @update:model-value="val => updateSectionField('subject_rules', 'forbidden', val)"
              />
            </VCol>
            <VCol cols="12">
              <AppTextarea
                :model-value="modelValue.style_constraints ?? ''"
                label="Ràng buộc chất ảnh tổng thể"
                placeholder="Mô tả 2–3 câu tiếng Việt về chất liệu bề mặt, cách xử lý sáng tối, độ chi tiết và sắc thái tổng thể cần giữ nhất quán..."
                rows="2"
                @update:model-value="val => updateRootField('style_constraints', val)"
              />
            </VCol>
          </VRow>
        </VWindowItem>
      </VWindow>
    </VCardText>
  </VCard>
</template>

<style scoped>
.hex-dot {
  display: inline-block;
  inline-size: 12px;
  block-size: 12px;
  border-radius: 50%;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
