<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối nội dung biểu mẫu 2 cột (8/4) dùng chung cho cả
  `VisualStyleCreate.vue` và `VisualStyleEdit.vue`.
  =====================================================================

  Gồm:
  - Thông báo lỗi validation đầu form.
  - Cột trái (8/12): Card 1 Thông tin hồ sơ (Tên, SlugField, Taxonomy + AI chips,
  Mô tả), Card 2 Ảnh tham chiếu & Giải mã DNA Vision AI, Card 3 `VisualStyleDna8EditorCard`.
  - Cột phải (4/12): `VisualDnaCard` xem trước trực tiếp + Card Tóm tắt DNA & Xuất bản.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - validate(): expose gọi `formRef.value?.validate()` cho view cha.
  - focusNameInput(): expose đưa focus vào ô tên khi validation fail.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `mode` ('create'|'edit'), `form`, `formErrors`, `flatValidationErrors`,
  `styleId`, `originalStatus`, `slugSuggesting`, `slugAvailable`, `slugTakenBy`,
  `analyzing`, `analyzeStatus`, `analyzeError`, `analysisMeta`, `hasNewAnalysis`,
  `dnaFields`, `preserveSuggestions`, `forbiddenSuggestions`, `previewCardItem`,
  `compiledPromptPreview`, `hasAnyCoreDna`, `saving`.
  - OUTPUT: emits `submit`, `clearErrors`, `nameBlur`, `slugInput`, `slugBlur`,
  `toggleSuggestedTaxonomy`, `referenceSelected`, `startAnalyze`.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import SlugField from '@modules/Core/resources/js/components/SlugField.vue'
import MediaSlotField from '@modules/Media/resources/js/components/MediaSlotField.vue'
import TaxonomyField from '@modules/Taxonomy/resources/js/components/TaxonomyField.vue'
import { confidenceToPercent } from '../utils/visualDna'
import VisualDnaCard from './VisualDnaCard.vue'
import VisualStyleDna8EditorCard from './v2/VisualStyleDna8EditorCard.vue'

defineProps({
  mode: {
    type: String,
    default: 'create',
  },
  form: {
    type: Object,
    required: true,
  },
  formErrors: {
    type: Object,
    default: () => ({}),
  },
  flatValidationErrors: {
    type: Array,
    default: () => [],
  },
  styleId: {
    type: Number,
    default: null,
  },
  originalStatus: {
    type: String,
    default: 'draft',
  },
  slugSuggesting: {
    type: Boolean,
    default: false,
  },
  slugAvailable: {
    type: Boolean,
    default: null,
  },
  slugTakenBy: {
    type: [String, null],
    default: null,
  },
  analyzing: {
    type: Boolean,
    default: false,
  },
  analyzeStatus: {
    type: String,
    default: '',
  },
  analyzeError: {
    type: String,
    default: '',
  },
  analysisMeta: {
    type: Object,
    default: null,
  },
  hasNewAnalysis: {
    type: Boolean,
    default: false,
  },
  dnaFields: {
    type: Object,
    default: () => ({}),
  },
  dnaFieldsV2: {
    type: Object,
    default: () => ({}),
  },
  designTypePresets: {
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
  previewCardItem: {
    type: Object,
    required: true,
  },
  compiledPromptPreview: {
    type: String,
    default: '',
  },
  hasAnyCoreDna: {
    type: Boolean,
    default: false,
  },
  saving: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits([
  'submit',
  'clearErrors',
  'updateForm',
  'nameBlur',
  'slugInput',
  'slugBlur',
  'toggleSuggestedTaxonomy',
  'referenceSelected',
  'startAnalyze',
  'toggleLock',
])

const innerFormRef = ref(null)
const innerNameInputRef = ref(null)

/**
 * CHỨC NĂNG: Ủy quyền gọi validate của `VForm` cho view cha.
 * INPUT: không. OUTPUT: Promise<Object>|undefined.
 */
function validate() {
  return innerFormRef.value?.validate()
}

/**
 * CHỨC NĂNG: Đưa focus vào ô Tên hồ sơ khi validation thất bại.
 * INPUT: không. OUTPUT: void.
 */
function focusNameInput() {
  const inputEl = innerNameInputRef.value?.$el?.querySelector('input')

  inputEl?.focus()
}

defineExpose({
  validate,
  focusNameInput,
})
</script>

<template>
  <div>
    <VAlert
      v-if="flatValidationErrors.length"
      type="error"
      variant="tonal"
      closable
      class="mb-6"
      @click:close="emit('clearErrors')"
    >
      <div class="font-weight-medium mb-1">
        {{ mode === 'edit' ? 'Vui lòng kiểm tra lại dữ liệu trước khi cập nhật:' : 'Vui lòng kiểm tra lại dữ liệu trước khi lưu:' }}
      </div>
      <ul class="ps-4 mb-0">
        <li
          v-for="(msg, idx) in flatValidationErrors"
          :key="idx"
        >
          {{ msg }}
        </li>
      </ul>
    </VAlert>

    <VForm
      ref="innerFormRef"
      @submit.prevent="emit('submit')"
    >
      <VRow>
        <!-- Cột trái: Thông tin, Nguồn ảnh & 5 Phân vùng DNA -->
        <VCol
          cols="12"
          lg="8"
        >
          <!-- Card 1: Thông tin hồ sơ -->
          <VCard class="mb-6">
            <VCardItem>
              <VCardTitle class="text-subtitle-1 font-weight-medium">
                Thông tin hồ sơ
              </VCardTitle>
              <VCardSubtitle class="text-body-2">
                Định danh tên, đường dẫn, danh mục/thẻ và mô tả tổng quan phong cách
              </VCardSubtitle>
            </VCardItem>

            <VCardText>
              <VRow>
                <VCol
                  cols="12"
                  md="6"
                >
                  <AppTextField
                    ref="innerNameInputRef"
                    :model-value="form.name"
                    label="Tên hồ sơ Visual Style *"
                    placeholder="Ví dụ: Cinematic Neo-Noir Tech"
                    :rules="[v => !!v?.trim() || 'Tên hồ sơ Visual Style bắt buộc nhập']"
                    :error-messages="formErrors.name"
                    required
                    @update:model-value="emit('updateForm', 'name', $event)"
                    @blur="emit('nameBlur')"
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <SlugField
                    :model-value="form.slug"
                    label="Slug định danh"
                    placeholder="cinematic-neo-noir-tech"
                    :hint="mode === 'edit'
                      ? 'Giữ nguyên slug hiện tại để không gãy liên kết; chỉnh trực tiếp nếu muốn đổi.'
                      : 'Bỏ trống để hệ thống tự sinh theo tên; chỉnh trực tiếp sẽ giữ nguyên slug bạn nhập.'"
                    persistent-hint
                    :suggesting="slugSuggesting"
                    :available="slugAvailable"
                    :taken-by="slugTakenBy"
                    sluggable-type="visual_style"
                    :sluggable-id="mode === 'edit' ? styleId : undefined"
                    @update:model-value="v => { emit('updateForm', 'slug', v); emit('slugInput', v) }"
                    @request-suggest="emit('slugBlur')"
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <TaxonomyField
                    :model-value="form.categoryIds"
                    type="category"
                    scope="visual_style"
                    label="Danh mục (Category)"
                    @update:model-value="emit('updateForm', 'categoryIds', $event)"
                  />

                  <div
                    v-if="form.dna.category_suggestions?.length"
                    class="mt-3"
                  >
                    <div class="text-caption text-medium-emphasis mb-1">
                      Gợi ý danh mục từ AI Vision (bấm để gắn kèm khi lưu):
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                      <VChip
                        v-for="cat in form.dna.category_suggestions"
                        :key="cat"
                        size="small"
                        :color="form.newCategories.includes(cat) ? 'primary' : 'info'"
                        :variant="form.newCategories.includes(cat) ? 'flat' : 'tonal'"
                        class="cursor-pointer"
                        @click="emit('toggleSuggestedTaxonomy', 'newCategories', cat)"
                      >
                        <VIcon
                          :icon="form.newCategories.includes(cat) ? 'tabler-check' : 'tabler-sparkles'"
                          size="14"
                          class="me-1"
                        />
                        {{ cat }}
                      </VChip>
                    </div>
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <TaxonomyField
                    :model-value="form.tagIds"
                    type="tag"
                    scope="visual_style"
                    label="Thẻ phân loại (Tag — gõ tên mới + Enter để tạo nhanh)"
                    allow-create
                    @update:model-value="emit('updateForm', 'tagIds', $event)"
                  />

                  <div
                    v-if="form.dna.tag_suggestions?.length"
                    class="mt-3"
                  >
                    <div class="text-caption text-medium-emphasis mb-1">
                      Gợi ý thẻ từ AI Vision (bấm để gắn kèm khi lưu):
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                      <VChip
                        v-for="tag in form.dna.tag_suggestions"
                        :key="tag"
                        size="small"
                        :color="form.newTags.includes(tag) ? 'primary' : 'info'"
                        :variant="form.newTags.includes(tag) ? 'flat' : 'tonal'"
                        class="cursor-pointer"
                        @click="emit('toggleSuggestedTaxonomy', 'newTags', tag)"
                      >
                        <VIcon
                          :icon="form.newTags.includes(tag) ? 'tabler-check' : 'tabler-sparkles'"
                          size="14"
                          class="me-1"
                        />
                        {{ tag }}
                      </VChip>
                    </div>
                  </div>
                </VCol>

                <VCol cols="12">
                  <AppTextarea
                    :model-value="form.description"
                    label="Mô tả tổng quan phong cách"
                    placeholder="Mô tả ngắn gọn tinh thần hình ảnh, bối cảnh phù hợp..."
                    rows="2"
                    @update:model-value="emit('updateForm', 'description', $event)"
                  />
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <!-- Card 2: Ảnh tham chiếu & Giải mã DNA -->
          <VCard class="mb-6">
            <VCardItem>
              <VCardTitle class="text-subtitle-1 font-weight-medium">
                {{ mode === 'edit' ? 'Ảnh tham chiếu & Giải mã DNA' : 'Ảnh tham chiếu & Nguồn DNA' }}
              </VCardTitle>
              <VCardSubtitle class="text-body-2">
                {{ mode === 'edit'
                  ? 'Giữ nguyên ảnh cũ hoặc chọn ảnh mới để Vision AI phân tích lại 8 nhóm DNA'
                  : 'Chọn ảnh từ Thư viện Media hoặc tải lên từ máy để Vision AI giải mã 8 nhóm DNA' }}
              </VCardSubtitle>
            </VCardItem>

            <VCardText>
              <VRow align="start">
                <VCol
                  cols="12"
                  md="5"
                >
                  <MediaSlotField
                    :model-value="form.referenceMediaId"
                    v-bind="{ slot: 'visual_style.reference' }"
                    label="Ảnh tham chiếu (chọn từ Thư viện hoặc Tải lên)"
                    :allowed-kinds="['image']"
                    :disabled="analyzing"
                    @update:model-value="emit('updateForm', 'referenceMediaId', $event)"
                    @select="asset => emit('referenceSelected', asset)"
                  />
                </VCol>

                <VCol
                  cols="12"
                  md="7"
                >
                  <div class="text-body-2 text-medium-emphasis mb-4">
                    <template v-if="mode === 'edit'">
                      Khi giải mã lại, kết quả sẽ nạp vào 8 nhóm DNA bên dưới để bạn rà soát — thay đổi chỉ được lưu khi bấm <strong>Cập nhật hồ sơ</strong>.
                    </template>
                    <template v-else>
                      Chọn hoặc tải ảnh lên ở khung bên trái rồi bấm nút bên dưới để Vision AI tự động mổ xẻ DNA — hoặc bỏ qua và thiết lập thủ công ngay ở 8 nhóm DNA bên dưới.
                    </template>
                  </div>

                  <div class="d-flex flex-wrap gap-3 mb-4">
                    <VBtn
                      color="primary"
                      prepend-icon="tabler-sparkles"
                      :loading="analyzing"
                      :disabled="!form.referenceMediaId"
                      @click="emit('startAnalyze')"
                    >
                      {{ analyzeStatus === 'analyzed' ? 'Giải mã lại ảnh này' : 'Giải mã DNA từ ảnh này' }}
                    </VBtn>
                  </div>

                  <VAlert
                    v-if="analyzing"
                    type="info"
                    variant="tonal"
                    class="mb-4"
                  >
                    <div class="d-flex align-center gap-3">
                      <VProgressCircular
                        indeterminate
                        size="20"
                        width="2"
                        color="info"
                      />
                      <div>
                        <div class="font-weight-medium">
                          Đang giải mã DNA ảnh trên hàng đợi nền…
                        </div>
                        <div class="text-caption">
                          <template v-if="mode === 'edit'">
                            Kết quả sẽ tự động cập nhật vào form bên dưới. Bấm <strong>Cập nhật hồ sơ</strong> để lưu thay đổi.
                          </template>
                          <template v-else>
                            Kết quả sẽ tự động đổ vào 8 nhóm DNA bên dưới. Hồ sơ chỉ được lưu khi bạn bấm <strong>Lưu hồ sơ</strong>.
                          </template>
                        </div>
                      </div>
                    </div>
                  </VAlert>

                  <VAlert
                    v-else-if="analyzeStatus === 'analyzed'"
                    type="success"
                    variant="tonal"
                    class="mb-4"
                  >
                    <div class="font-weight-medium">
                      {{ mode === 'edit'
                        ? (hasNewAnalysis ? 'Đã giải mã xong DNA mới từ ảnh tham chiếu' : 'Hồ sơ đã có thông số DNA giải mã')
                        : 'Đã giải mã xong DNA từ ảnh tham chiếu' }}
                    </div>
                    <div class="text-caption">
                      Độ tin cậy: <strong>{{ confidenceToPercent(form.dna.confidence) }}%</strong>
                      <span v-if="analysisMeta?.model"> • Model: {{ analysisMeta.model }}</span>
                      <span v-if="mode === 'create'"> — hãy rà soát 8 nhóm DNA bên dưới rồi bấm <strong>Lưu hồ sơ</strong> để lưu vào hệ thống.</span>
                    </div>
                  </VAlert>

                  <VAlert
                    v-else-if="analyzeStatus === 'failed' && analyzeError"
                    type="error"
                    variant="tonal"
                    class="mb-4"
                  >
                    {{ analyzeError }}
                  </VAlert>
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <!-- Card 3: 8 Nhóm DNA & Preset Loại thiết kế + Quy tắc chủ thể -->
          <VisualStyleDna8EditorCard
            :dna="form.dna"
            :design-type="form.designType"
            :field-locks="form.fieldLocks"
            :dna-fields-v2="Object.keys(dnaFieldsV2 || {}).length ? dnaFieldsV2 : dnaFields"
            :design-type-presets="designTypePresets"
            :preserve-suggestions="preserveSuggestions"
            :forbidden-suggestions="forbiddenSuggestions"
            @update:dna="emit('updateForm', 'dna', $event)"
            @update:design-type="emit('updateForm', 'designType', $event)"
            @toggle-lock="sec => emit('toggleLock', sec)"
          />
        </VCol>

        <!-- Cột phải: Thẻ xem trước trực tiếp & Xuất bản -->
        <VCol
          cols="12"
          lg="4"
        >
          <div class="text-subtitle-1 font-weight-medium mb-3">
            Xem trước thẻ hiển thị
          </div>

          <VisualDnaCard
            :style-item="previewCardItem"
            preview-only
          />

          <VCard class="mt-6">
            <VCardItem>
              <VCardTitle class="text-subtitle-1 font-weight-medium">
                Tóm tắt DNA &amp; Xuất bản
              </VCardTitle>
            </VCardItem>

            <VCardText>
              <div class="border rounded pa-3 mb-4">
                <div class="text-caption text-medium-emphasis mb-1">
                  Xem trước tóm tắt 8 nhóm DNA:
                </div>
                <div class="text-body-2">
                  {{ compiledPromptPreview }}
                </div>
              </div>

              <AppTextarea
                :model-value="form.negativePrompt"
                label="Negative Prompt mặc định"
                placeholder="Ví dụ: không watermark, không mờ nhòe, không biến dạng bàn tay, không dính chữ rác..."
                rows="3"
                class="mb-4"
                @update:model-value="emit('updateForm', 'negativePrompt', $event)"
              />

              <VSwitch
                :model-value="form.isActive"
                color="primary"
                label="Kích hoạt sẵn sàng sinh ảnh (Active)"
                :class="form.isActive && !hasAnyCoreDna ? 'mb-1' : 'mb-4'"
                @update:model-value="emit('updateForm', 'isActive', $event)"
              />
              <div
                v-if="form.isActive && !hasAnyCoreDna"
                class="text-caption text-warning mb-4"
              >
                Cần giải mã ảnh hoặc điền ít nhất một thông số trong 8 nhóm DNA để kích hoạt. Tắt công tắc này nếu bạn muốn lưu dạng nháp.
              </div>
              <div
                v-else-if="mode === 'edit' && originalStatus === 'archived' && !form.isActive"
                class="text-caption text-medium-emphasis mb-4"
              >
                Hồ sơ đang ở trạng thái Lưu trữ. Bật công tắc trên nếu muốn kích hoạt lại.
              </div>

              <VBtn
                color="primary"
                block
                prepend-icon="tabler-device-floppy"
                :loading="saving"
                :disabled="analyzing"
                @click="emit('submit')"
              >
                {{ mode === 'edit' ? 'Cập nhật hồ sơ Visual Style' : 'Lưu hồ sơ Visual Style' }}
              </VBtn>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
    </VForm>
  </div>
</template>
