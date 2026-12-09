<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Thêm / Cấu hình Nhà cung cấp AI (dual-mode create/edit)
  sử dụng `AppDialogLayout` 3 vùng và kết nối trực tiếp `useAiConfigStore`.
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - mode (computed)         : xác định chế độ 'edit' hoặc 'create' theo `editingProvider`.
  - hydrateForm()           : đổ dữ liệu provider cần sửa hoặc form trống khi mở dialog.
  - onPresetChange(value)   : tự điền driver, endpoint và gợi ý key/name theo preset.
  - requestClose()          : đóng dialog khi không đang lưu.
  - resetAfterLeave()       : dọn dữ liệu form sau khi animation đóng kết thúc.
  - saveProvider()          : gửi POST (create) hoặc PUT partial (edit) qua `useAiConfigStore`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `modelValue` (Boolean), `editingProvider` (Object|null).
  - OUTPUT: emits `update:modelValue`, `saved(provider)`.
  =====================================================================
-->
<script setup>
import { computed, ref, useId, watch } from 'vue'
import { useAiConfigStore } from '@modules/CoreAi/resources/js/stores/aiConfig'
import { AI_PROVIDER_PRESETS } from '../../data/aiModelsStaticData'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  editingProvider: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const ai = useAiConfigStore()
const formId = useId()

const saving = ref(false)
const errorMessage = ref('')

const blankForm = () => ({
  preset: 'openai',
  key: '',
  name: '',
  driver: 'openai',
  apiKey: '',
  showKey: false,
  endpoint: '',
  extraKeysText: '',
  enabled: true,
})

const form = ref(blankForm())

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const mode = computed(() => (props.editingProvider?.id ? 'edit' : 'create'))

/**
 * CHỨC NĂNG: Nạp dữ liệu vào form khi mở dialog (để trống apiKey/extraKeys ở chế độ sửa).
 * INPUT: không. OUTPUT: void.
 */
function hydrateForm() {
  errorMessage.value = ''

  const p = props.editingProvider
  if (p?.id) {
    form.value = {
      preset: p.driver ?? 'openai',
      key: p.key ?? '',
      name: p.name ?? '',
      driver: p.driver ?? 'openai',
      apiKey: '',
      showKey: false,
      endpoint: p.base_url ?? '',
      extraKeysText: '',
      enabled: p.is_active !== false,
    }

    return
  }

  form.value = blankForm()
}

watch(
  () => props.modelValue,
  open => {
    if (open)
      hydrateForm()
  },
  { immediate: true },
)

/**
 * CHỨC NĂNG: Điền sẵn driver, endpoint và gợi ý key/name khi đổi preset nhà cung cấp.
 * INPUT: presetValue (string). OUTPUT: void.
 */
function onPresetChange(presetValue) {
  const preset = AI_PROVIDER_PRESETS.find(p => p.value === presetValue)
  if (!preset)
    return

  form.value.driver = preset.driver
  if (preset.endpoint)
    form.value.endpoint = preset.endpoint

  if (!form.value.key)
    form.value.key = preset.value.replace(/[^a-z0-9-]/g, '-')
  if (!form.value.name)
    form.value.name = preset.title.replace(/\s*\(Custom\)/, '')
}

/**
 * CHỨC NĂNG: Đóng dialog nếu không đang trong tiến trình lưu API.
 * INPUT: không. OUTPUT: void.
 */
function requestClose() {
  if (!saving.value)
    isOpen.value = false
}

/**
 * CHỨC NĂNG: Dọn dữ liệu form sau khi animation đóng dialog hoàn tất (tránh giật UI).
 * INPUT: không. OUTPUT: void.
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  form.value = blankForm()
  errorMessage.value = ''
}

/**
 * =====================================================================
 * CHỨC NĂNG: Lưu cấu hình nhà cung cấp AI (create mới hoặc update partial).
 * =====================================================================
 * INPUT: không (đọc từ `form`).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: gọi `ai.addProvider` hoặc `ai.updateProvider`, đóng dialog và emit `saved`.
 * =====================================================================
 */
async function saveProvider() {
  saving.value = true
  errorMessage.value = ''
  try {
    const f = form.value

    const extraKeys = (f.extraKeysText || '')
      .split(/\r?\n|,/)
      .map(s => s.trim())
      .filter(Boolean)

    let saved = null
    if (mode.value === 'edit' && props.editingProvider?.id) {
      const payload = {
        key: f.key.trim(),
        name: f.name.trim(),
        kind: props.editingProvider.kind ?? 'official',
        driver: f.driver,
        base_url: f.endpoint.trim(), // eslint-disable-line camelcase
        is_active: f.enabled, // eslint-disable-line camelcase
      }

      if ((f.apiKey || '').trim() !== '')
        payload.api_key = f.apiKey.trim() // eslint-disable-line camelcase
      if ((f.extraKeysText || '').trim() !== '')
        payload.extra_keys = extraKeys // eslint-disable-line camelcase

      saved = await ai.updateProvider(props.editingProvider.id, payload)
    } else {
      saved = await ai.addProvider({
        key: f.key.trim(),
        name: f.name.trim(),
        kind: 'official',
        driver: f.driver,
        base_url: f.endpoint.trim(), // eslint-disable-line camelcase
        api_key: f.apiKey, // eslint-disable-line camelcase
        extra_keys: extraKeys, // eslint-disable-line camelcase
        is_active: f.enabled, // eslint-disable-line camelcase
      })
    }

    isOpen.value = false
    emit('saved', saved)
  } catch (e) {
    const errs = e?.data?.errors ?? e?.errors

    errorMessage.value = errs
      ? Object.values(errs).flat()[0]
      : (e?.data?.message ?? e?.message ?? 'Không lưu được nhà cung cấp')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="620"
    scrollable
    :persistent="saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :title="mode === 'edit' ? 'Cấu hình nhà cung cấp AI' : 'Thêm nhà cung cấp AI'"
      :subtitle="mode === 'edit'
        ? `Chỉnh sửa kết nối ${editingProvider?.name ?? ''} — để trống ô key nếu giữ nguyên.`
        : 'Kết nối nhà cung cấp mới bằng API key và endpoint.'"
      :close-disabled="saving"
      @close="requestClose"
    >
      <VCardText>
        <VAlert
          v-if="errorMessage"
          color="error"
          variant="tonal"
          class="mb-4"
          closable
          @click:close="errorMessage = ''"
        >
          {{ errorMessage }}
        </VAlert>

        <VForm
          :id="formId"
          @submit.prevent="saveProvider"
        >
          <VRow>
            <VCol cols="12">
              <AppSelect
                v-model="form.preset"
                :items="AI_PROVIDER_PRESETS"
                item-title="title"
                item-value="value"
                label="Nhà cung cấp"
                placeholder="Chọn loại provider"
                prepend-inner-icon="tabler-server"
                :hint="mode === 'edit' ? 'Đổi loại provider sẽ đổi driver xử lý request' : ''"
                @update:model-value="onPresetChange"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.key"
                label="Key định danh (unique)"
                placeholder="openai, gemini, azure-custom..."
                prepend-inner-icon="tabler-hash"
                hint="Chữ thường, số, dấu gạch — duy nhất toàn hệ thống"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.name"
                label="Tên hiển thị"
                placeholder="VD: OpenAI chính, Azure OpenAI..."
                prepend-inner-icon="tabler-pencil"
                autocomplete="off"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="form.apiKey"
                :label="mode === 'edit' ? 'API Secret Key (để trống = giữ key hiện tại)' : 'API Secret Key'"
                :placeholder="mode === 'edit' ? 'Nhập key mới nếu muốn thay' : 'sk-...'"
                :type="form.showKey ? 'text' : 'password'"
                prepend-inner-icon="tabler-key"
                :append-inner-icon="form.showKey ? 'tabler-eye-off' : 'tabler-eye'"
                autocomplete="new-password"
                @click:append-inner="form.showKey = !form.showKey"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="form.endpoint"
                label="Base URL / Endpoint"
                placeholder="https://api.example.com/v1"
                prepend-inner-icon="tabler-link"
              />
            </VCol>
            <VCol cols="12">
              <AppTextarea
                v-model="form.extraKeysText"
                :label="mode === 'edit'
                  ? `API key phụ (xoay vòng) — đã lưu ${editingProvider?.extra_keys_count ?? 0} key; nhập để THAY TOÀN BỘ`
                  : 'API key phụ (xoay vòng) — mỗi dòng 1 key'"
                placeholder="sk-phụ-1&#10;sk-phụ-2"
                rows="2"
                prepend-inner-icon="tabler-key"
              />
            </VCol>
            <VCol cols="12">
              <VSwitch
                v-model="form.enabled"
                :label="mode === 'edit' ? 'Đang kích hoạt' : 'Kích hoạt ngay sau khi thêm'"
                color="primary"
                hide-details
                inset
              />
            </VCol>
          </VRow>
        </VForm>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="saving"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            variant="flat"
            color="primary"
            :loading="saving"
          >
            {{ mode === 'edit' ? 'Lưu cấu hình' : 'Thêm nhà cung cấp' }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
