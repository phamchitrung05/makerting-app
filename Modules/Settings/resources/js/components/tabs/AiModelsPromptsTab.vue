<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab 4 "Mẫu Prompt" bên trong Cài đặt AI & Mô hình
  (hiển thị thư viện mẫu câu lệnh có biến động demo).
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (dữ liệu khởi tạo cục bộ từ `createDefaultPromptTemplates`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : không.
  - OUTPUT: UI danh sách thẻ Mẫu Prompt hệ thống.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import { createDefaultPromptTemplates } from '../../data/aiModelsStaticData'

const promptTemplates = ref(createDefaultPromptTemplates())
</script>

<template>
  <VCard
    title="Thư viện Mẫu Prompt Hệ thống"
    subtitle="Quản lý các mẫu câu lệnh chuẩn có chứa biến động để AI tự động sinh nội dung đồng nhất."
    border
  >
    <template #append>
      <VBtn
        prepend-icon="tabler-plus"
        size="small"
      >
        Tạo mẫu Prompt mới
      </VBtn>
    </template>

    <VCardText>
      <VRow>
        <VCol
          v-for="tpl in promptTemplates"
          :key="tpl.id"
          cols="12"
          md="6"
        >
          <VCard
            border
            class="pa-4 h-100 d-flex flex-column justify-space-between bg-grey-lighten-5"
          >
            <div>
              <div class="d-flex justify-space-between align-center mb-2">
                <VChip
                  size="small"
                  color="primary"
                  variant="tonal"
                >
                  {{ tpl.category }}
                </VChip>
                <span class="text-caption text-disabled">{{ tpl.uses }} lượt dùng</span>
              </div>
              <div class="text-body-1 font-weight-medium mb-2">
                {{ tpl.title }}
              </div>
              <div
                class="pa-3 rounded-lg bg-white border text-caption font-mono mb-3"
                style="line-height: 1.5;"
              >
                {{ tpl.template }}
              </div>
            </div>
            <div class="d-flex justify-space-between align-center">
              <div class="d-flex flex-wrap gap-1">
                <VChip
                  v-for="v in tpl.variables"
                  :key="v"
                  size="x-small"
                  variant="outlined"
                  color="primary"
                  class="font-mono"
                >
                  {{ v }}
                </VChip>
              </div>
              <IconBtn size="small">
                <VIcon icon="tabler-pencil" />
              </IconBtn>
            </div>
          </VCard>
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>

<style scoped>
.font-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}
</style>
