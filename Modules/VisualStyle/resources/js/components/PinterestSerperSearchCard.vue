<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ cấu hình nhanh Serper.dev API Key (Web/Image Search
  & Google Lens tìm ảnh tương tự cho Pin Pinterest) thuộc nhóm 'ai'.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref, shallowRef } from 'vue'
import { settingsApi } from '@modules/Settings/resources/js/services/settingsApi'
import { firstErrorMessage } from '@/utils/api'

const emit = defineEmits(['saved', 'error'])

const available = shallowRef(false)
const loading = shallowRef(false)
const saving = shallowRef(false)
const showKey = shallowRef(false)
const version = shallowRef(1)
const keyConfigured = shallowRef(false)

const form = ref({
  serper_api_key: '',
  serper_base_url: 'https://google.serper.dev',
})

const keyPlaceholder = computed(() => (
  keyConfigured.value
    ? 'Đã lưu (được mã hóa) — để trống để giữ nguyên hoặc nhập key mới'
    : 'Nhập API Key từ serper.dev (2.500 lượt tìm miễn phí)'
))

async function loadAiSearchKey() {
  loading.value = true
  try {
    const res = await settingsApi.get('ai')
    const values = res?.values || {}

    version.value = res?.version ?? 1
    keyConfigured.value = Boolean(values.serper_api_key_configured)
    form.value = {
      serper_api_key: '',
      serper_base_url: values.serper_base_url || 'https://google.serper.dev',
    }
    available.value = true
  }
  catch {
    // Ẩn thẻ nếu người dùng hiện tại không có quyền `settings.ai.view`
    available.value = false
  }
  finally {
    loading.value = false
  }
}

async function saveSearchKey() {
  saving.value = true
  try {
    const payload = {
      serper_base_url: (form.value.serper_base_url || '').trim() || 'https://google.serper.dev',
    }

    if ((form.value.serper_api_key || '').trim() !== '')
      payload.serper_api_key = form.value.serper_api_key.trim()

    await settingsApi.update('ai', payload, version.value)
    await loadAiSearchKey()
    emit('saved', 'Đã lưu cấu hình Serper Image & Google Lens API Key.')
  }
  catch (e) {
    emit('error', firstErrorMessage(e) || 'Lưu Serper API Key thất bại.')
  }
  finally {
    saving.value = false
  }
}

onMounted(() => {
  loadAiSearchKey()
})
</script>

<template>
  <VCard
    v-if="available"
    :loading="loading"
  >
    <VCardItem>
      <template #prepend>
        <VAvatar
          color="primary"
          variant="tonal"
          rounded
        >
          <VIcon
            icon="tabler-photo-search"
            size="22"
          />
        </VAvatar>
      </template>

      <VCardTitle class="d-flex align-center flex-wrap gap-2">
        <span>Tìm Chủ đề &amp; Ảnh tương tự Google Lens (Serper API)</span>
        <VChip
          size="x-small"
          :color="keyConfigured ? 'success' : 'warning'"
          variant="tonal"
        >
          {{ keyConfigured ? 'Đã cấu hình (mã hóa)' : 'Chưa cấu hình' }}
        </VChip>
      </VCardTitle>
      <VCardSubtitle>
        Bổ trợ cho Pinterest cá nhân: tìm chất liệu theo chủ đề tiếng Việt và bấm "✨ Tìm ảnh tương tự" từ bất kỳ tấm Pin nào qua Google Lens.
      </VCardSubtitle>
    </VCardItem>

    <VDivider />

    <VCardText>
      <VRow>
        <VCol
          cols="12"
          md="7"
        >
          <AppTextField
            v-model="form.serper_api_key"
            name="serper_api_key"
            label="Serper.dev API Key"
            :type="showKey ? 'text' : 'password'"
            :placeholder="keyPlaceholder"
            autocomplete="off"
            autocorrect="off"
            autocapitalize="none"
            spellcheck="false"
            :append-inner-icon="showKey ? 'tabler-eye-off' : 'tabler-eye'"
            @click:append-inner="showKey = !showKey"
          />
        </VCol>
        <VCol
          cols="12"
          md="5"
        >
          <AppTextField
            v-model="form.serper_base_url"
            name="serper_base_url"
            label="Serper Endpoint URL"
            placeholder="https://google.serper.dev"
            autocorrect="off"
            autocapitalize="none"
            spellcheck="false"
          />
        </VCol>
      </VRow>
    </VCardText>

    <VDivider />

    <VCardActions class="justify-end pa-4">
      <VBtn
        type="button"
        color="primary"
        variant="tonal"
        prepend-icon="tabler-device-floppy"
        :loading="saving"
        @click="saveSearchKey"
      >
        Lưu Serper API Key
      </VBtn>
    </VCardActions>
  </VCard>
</template>
