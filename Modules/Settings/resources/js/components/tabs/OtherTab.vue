<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Khác" trong trang Cài đặt chung.
  =====================================================================
  - Quản lý danh sách thẻ <meta> chèn vào <head> của website (Cách 2:
  từng cặp thuộc tính name/property + content, render escape an toàn
  tuyệt đối chống XSS trong application.blade.php).
  - Kết nối nhóm 'site' qua `useSettingsGroup('site')`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted } from 'vue'
import { useSettingsGroup } from '../../composables/useSettingsGroup'

const {
  form,
  loading,
  saving,
  conflict,
  errors,
  snack,
  load,
  save,
} = useSettingsGroup('site')

const presets = [
  { label: 'Zalo OA', attr: 'name', name: 'zalo-platform-site-verification', icon: 'tabler-message-circle' },
  { label: 'Google Search', attr: 'name', name: 'google-site-verification', icon: 'tabler-brand-google' },
  { label: 'Facebook Domain', attr: 'name', name: 'facebook-domain-verification', icon: 'tabler-brand-facebook' },
  { label: 'TikTok', attr: 'name', name: 'tiktok-developers-site-verification', icon: 'tabler-brand-tiktok' },
]

const attrOptions = [
  { title: 'name', value: 'name' },
  { title: 'property', value: 'property' },
]

const metaRows = computed({
  get: () => (Array.isArray(form.value.head_meta_tags) ? form.value.head_meta_tags : []),
  set: val => {
    form.value.head_meta_tags = val
  },
})

const previewLines = computed(() => {
  return metaRows.value
    .filter(item => item && item.enabled !== false && String(item.name || '').trim() && String(item.content || '').trim())
    .map(item => {
      const attr = item.attr === 'property' ? 'property' : 'name'
      const name = String(item.name).trim()
      const content = String(item.content).trim()

      return `<meta ${attr}="${name}" content="${content}" />`
    })
})

function addMetaRow(preset = null) {
  const current = [...metaRows.value]

  current.push({
    attr: preset?.attr || 'name',
    name: preset?.name || '',
    content: '',
    enabled: true,
  })
  metaRows.value = current
}

function removeMetaRow(index) {
  const current = [...metaRows.value]

  current.splice(index, 1)
  metaRows.value = current
}

const saveSettings = async () => {
  form.value.head_meta_tags = metaRows.value
    .filter(item => String(item?.name || '').trim() !== '' || String(item?.content || '').trim() !== '')
    .map(item => ({
      attr: item.attr === 'property' ? 'property' : 'name',
      name: String(item.name || '').trim(),
      content: String(item.content || '').trim(),
      enabled: item.enabled !== false,
    }))

  return await save()
}

onMounted(() => {
  load()
})

defineExpose({ saveSettings })
</script>

<template>
  <div class="d-flex flex-column gap-6">
    <VAlert
      v-if="conflict"
      type="warning"
      variant="tonal"
      closable
    >
      Cấu hình vừa được người khác cập nhật. Bấm tải lại để đồng bộ trước khi lưu.
      <template #append>
        <VBtn
          size="small"
          variant="tonal"
          @click="load"
        >
          Tải lại
        </VBtn>
      </template>
    </VAlert>

    <VCard
      title="Thẻ Meta xác minh trong Header (<head>)"
      subtitle="Thêm các cặp name/property và content để xác thực tên miền cho Zalo OA, Google Search Console, Facebook, TikTok..."
      :loading="loading"
    >
      <VCardText class="d-flex flex-column gap-5">
        <VAlert
          type="info"
          variant="tonal"
          icon="tabler-shield-check"
        >
          Mỗi thẻ được nhập tách riêng <b>name</b> và <b>content</b> rồi tự động escape khi xuất ra <code>&lt;head&gt;</code>, giúp an toàn tuyệt đối trước XSS.
        </VAlert>

        <div class="d-flex align-center flex-wrap gap-2">
          <span class="text-caption text-medium-emphasis me-1">Thêm nhanh mẫu:</span>
          <VBtn
            v-for="preset in presets"
            :key="preset.name"
            size="small"
            variant="tonal"
            color="secondary"
            :prepend-icon="preset.icon"
            @click="addMetaRow(preset)"
          >
            {{ preset.label }}
          </VBtn>
          <VSpacer />
          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-plus"
            @click="addMetaRow"
          >
            Thêm thẻ tùy chỉnh
          </VBtn>
        </div>

        <VAlert
          v-if="errors.head_meta_tags?.length"
          type="error"
          variant="tonal"
          density="compact"
        >
          {{ errors.head_meta_tags[0] }}
        </VAlert>

        <div
          v-if="metaRows.length === 0"
          class="pa-6 rounded border text-center text-body-2 text-medium-emphasis"
        >
          Chưa có thẻ meta xác minh nào. Bấm một nút mẫu bên trên (ví dụ <b>Zalo OA</b>) hoặc <b>Thêm thẻ tùy chỉnh</b> để bắt đầu.
        </div>

        <div
          v-else
          class="d-flex flex-column gap-3"
        >
          <div
            v-for="(row, index) in metaRows"
            :key="index"
            class="pa-3 rounded border"
          >
            <VRow align="center">
              <VCol
                cols="12"
                sm="2"
              >
                <AppSelect
                  v-model="row.attr"
                  :items="attrOptions"
                  label="Thuộc tính"
                  density="compact"
                />
              </VCol>
              <VCol
                cols="12"
                sm="4"
              >
                <AppTextField
                  v-model="row.name"
                  label="Tên thẻ *"
                  placeholder="zalo-platform-site-verification"
                  density="compact"
                />
              </VCol>
              <VCol
                cols="12"
                sm="4"
              >
                <AppTextField
                  v-model="row.content"
                  label="Giá trị (content) *"
                  placeholder="Dán mã xác thực tại đây..."
                  density="compact"
                />
              </VCol>
              <VCol
                cols="12"
                sm="2"
                class="d-flex align-center justify-end gap-2 pt-sm-5"
              >
                <VSwitch
                  v-model="row.enabled"
                  color="primary"
                  inset
                  hide-details
                  density="compact"
                  title="Bật/tắt thẻ này"
                />
                <VBtn
                  icon="tabler-trash"
                  size="small"
                  variant="text"
                  color="error"
                  title="Xóa thẻ"
                  @click="removeMetaRow(index)"
                />
              </VCol>
            </VRow>
          </div>
        </div>

        <div
          v-if="previewLines.length"
          class="pa-3 rounded bg-var-theme-background border"
        >
          <div class="text-caption font-weight-medium text-medium-emphasis mb-2">
            Xem trước HTML sẽ chèn vào <code>&lt;head&gt;</code>:
          </div>
          <pre class="text-caption mb-0 overflow-x-auto"><code>{{ previewLines.join('\n') }}</code></pre>
        </div>
      </VCardText>

      <VDivider />

      <VCardActions class="justify-end pa-4">
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="saving"
          :disabled="loading"
          @click="saveSettings"
        >
          Lưu thẻ meta
        </VBtn>
      </VCardActions>
    </VCard>

    <VSnackbar
      v-model="snack.show"
      :color="snack.color"
      location="bottom end"
      timeout="3000"
    >
      {{ snack.text }}
    </VSnackbar>
  </div>
</template>
