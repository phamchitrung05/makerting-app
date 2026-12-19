<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Cài đặt Omni Inbox tách riêng nằm dưới mục
  "Cài đặt -> Omni Inbox" (/admin/settings/omni-inbox).
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import OmniInboxTab from '../../components/tabs/OmniInboxTab.vue'

definePage({
  meta: {
    layout: 'default',
    contentWidth: 'fluid',
  },
})

const tabRef = ref(null)
const isSaving = ref(false)

async function onSave() {
  if (!tabRef.value?.saveSettings)
    return

  isSaving.value = true
  try {
    await tabRef.value.saveSettings()
  } finally {
    isSaving.value = false
  }
}
</script>

<template>
  <div>
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Cài đặt Omni Inbox
        </h4>
        <div class="text-body-1">
          Chọn Writing Style, Visual Style mặc định và các thông số điều phối AI cho hộp thư đa kênh
        </div>
      </div>

      <div class="d-flex gap-3 align-center">
        <VBtn
          :loading="isSaving"
          prepend-icon="tabler-device-floppy"
          @click="onSave"
        >
          Lưu thay đổi
        </VBtn>
      </div>
    </div>

    <OmniInboxTab
      ref="tabRef"
      :show-save-button="false"
    />
  </div>
</template>
