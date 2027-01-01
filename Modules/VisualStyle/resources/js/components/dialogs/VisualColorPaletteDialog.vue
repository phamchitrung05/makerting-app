<!--
  =====================================================================
  CHỨC NĂNG FILE: Tạo bảng màu từ mã, ảnh hoặc chất liệu và chỉnh sửa bảng đã lưu.
  =====================================================================
  CÁC HÀM/METHOD TRONG FILE:
  - heading: tiêu đề theo nguồn. close(): chặn đóng khi đang gửi.
  - useVisualColorPaletteForm(): nạp bản nháp, đo màu, phối màu, thử lại và lưu.
  INPUT/OUTPUT CỦA CLASS (tổng thể):
  - INPUT: modelValue, ingredient. OUTPUT: update:modelValue và saved kèm kết quả API.
  =====================================================================
-->
<script setup>
import { computed, useId, useTemplateRef } from 'vue'
import { useVisualColorPaletteForm } from '../../composables/useVisualColorPaletteForm'
import { VISUAL_PALETTE_MOODS } from '../../utils/visualColorPalette'
import VisualPaletteHarmonySelect from '../ingredients/VisualPaletteHarmonySelect.vue'
import VisualPaletteRoleEditor from '../ingredients/VisualPaletteRoleEditor.vue'

const props = defineProps({
  modelValue: Boolean,
  ingredient: { type: Object, default: null },
})

const emit = defineEmits(['update:modelValue', 'saved'])
const formId = useId()
const imageInput = useTemplateRef('imageInput')

const modes = [
  { value: 'text', label: 'Dán mã màu', icon: 'tabler-clipboard' },
  { value: 'image', label: 'Từ ảnh', icon: 'tabler-photo' },
]

const {
  draft, harmony, editing, busy, saving, measuring, file, error, changeSource, selectImage, preview, save,
} = useVisualColorPaletteForm(props, emit)

const heading = computed(() => editing.value ? 'Sửa bảng màu' : props.ingredient ? 'Lấy bảng màu' : 'Tạo bảng màu')

/** CHỨC NĂNG: Đóng khi rảnh. INPUT: Trạng thái gửi. OUTPUT: Phát update:modelValue. */
function close() {
  if (!busy.value)
    emit('update:modelValue', false)
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    :max-width="draft.colors.length ? 1040 : 760"
    scrollable
    :persistent="busy"
    @update:model-value="!$event && close()"
  >
    <AppDialogLayout
      :title="heading"
      :subtitle="ingredient ? ingredient.title || `Chất liệu #${ingredient.id}` : ''"
      :close-disabled="busy"
      @close="close"
    >
      <VCardText>
        <VForm
          :id="formId"
          class="d-flex flex-column gap-4"
          @submit.prevent="save"
        >
          <template v-if="!ingredient && !draft.colors.length">
            <div class="d-flex flex-wrap align-self-start border rounded pa-1 gap-1">
              <VBtn
                v-for="mode in modes"
                :key="mode.value"
                type="button"
                :prepend-icon="mode.icon"
                :variant="draft.mode === mode.value ? 'flat' : 'text'"
                :color="draft.mode === mode.value ? 'primary' : 'secondary'"
                :aria-pressed="draft.mode === mode.value"
                :disabled="busy"
                @click="draft.mode !== mode.value && changeSource(mode.value)"
              >
                {{ mode.label }}
              </VBtn>
            </div>

            <template v-if="draft.mode === 'text'">
              <AppTextarea
                v-model="draft.text"
                label="Mã màu hoặc liên kết"
                placeholder="Mã màu cách nhau bằng dấu phẩy, hoặc liên kết Color Hunt"
                :rows="3"
                :maxlength="1000"
                :disabled="busy"
              />
              <VBtn
                type="button"
                class="align-self-start"
                prepend-icon="tabler-palette"
                :disabled="busy || !draft.text.trim()"
                @click="preview"
              >
                Đọc màu
              </VBtn>
            </template>
            <template v-else>
              <input
                ref="imageInput"
                class="d-none"
                type="file"
                accept="image/*"
                :disabled="busy"
                @change="selectImage($event.target.files); $event.target.value = ''"
              >
              <button
                type="button"
                class="palette-drop rounded pa-6 d-flex flex-column align-center gap-2"
                :disabled="busy"
                @dragover.prevent
                @drop.prevent="selectImage($event.dataTransfer.files)"
                @click="imageInput?.click()"
              >
                <VIcon
                  icon="tabler-cloud-upload"
                  color="primary"
                  size="32"
                />
                Chọn hoặc kéo thả một ảnh vào đây
                <span
                  v-if="file"
                  class="text-caption text-break"
                >{{ file.name }}</span>
              </button>
            </template>
          </template>

          <div
            v-if="measuring"
            role="status"
            class="d-flex align-center gap-2"
          >
            <VProgressCircular
              indeterminate
              size="20"
              color="primary"
            />
            {{ file ? 'Đang tải ảnh và đo màu…' : 'Đang đọc màu…' }}
          </div>

          <template v-if="draft.colors.length">
            <VRow>
              <VCol
                cols="12"
                md="7"
              >
                <VisualPaletteHarmonySelect
                  :harmony="harmony.state"
                  :has-image="Boolean(file || ingredient?.media_asset_id || ingredient?.media?.id)"
                  :disabled="busy"
                  @select="harmony.select"
                  @change-main="harmony.changeMain"
                  @retry="harmony.retry"
                />
              </VCol>
              <VCol
                cols="12"
                md="5"
              >
                <VisualPaletteRoleEditor
                  :model-value="draft.colors"
                  :lock-mains="Boolean(harmony.state.key)"
                  :disabled="busy || harmony.state.changing"
                  @update:model-value="harmony.edit"
                />
              </VCol>
            </VRow>
            <VDivider />
            <VRow>
              <VCol
                cols="12"
                sm="5"
              >
                <AppSelect
                  v-model="draft.mood"
                  label="Cảm xúc"
                  placeholder="Không bắt buộc"
                  :items="VISUAL_PALETTE_MOODS"
                  clearable
                  :disabled="busy"
                />
              </VCol>
              <VCol
                cols="12"
                sm="7"
              >
                <AppTextField
                  v-model="draft.title"
                  label="Tên gợi nhớ"
                  :maxlength="180"
                  :disabled="busy"
                  clearable
                />
              </VCol>
            </VRow>
          </template>

          <VAlert
            v-if="error"
            type="error"
            variant="tonal"
            class="text-break"
          >
            {{ error }}
            <VBtn
              v-if="!draft.colors.length && (ingredient || file)"
              type="button"
              variant="text"
              :disabled="busy"
              @click="preview"
            >
              Thử lại
            </VBtn>
          </VAlert>
        </VForm>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            v-if="!ingredient && draft.colors.length"
            type="button"
            variant="text"
            class="me-auto"
            :disabled="busy"
            @click="changeSource(draft.mode)"
          >
            Đổi nguồn
          </VBtn>
          <VBtn
            type="button"
            color="secondary"
            variant="tonal"
            :disabled="busy"
            @click="close"
          >
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            variant="flat"
            :loading="saving"
            :disabled="busy || harmony.state.changing || !draft.colors.length"
          >
            Lưu bảng màu
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.palette-drop {
  border: 1px dashed rgba(var(--v-theme-primary), 0.55);
  background-color: rgba(var(--v-theme-primary), 0.04);
}
</style>
