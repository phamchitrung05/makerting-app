<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab 3 "Mô hình AI" bên trong Cài đặt AI & Mô hình
  (hiển thị danh mục mô hình demo kèm bộ lọc loại và nút mở AddAiModelDialog).
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (lọc loại cục bộ `modelTypeFilter`, phát sự kiện `openAddModel`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `models` (Array<Object>).
  - OUTPUT: emit `openAddModel`.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'

defineProps({
  models: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['openAddModel'])

const modelTypeFilter = ref('Tất cả loại')
</script>

<template>
  <VCard
    title="Danh mục Mô hình AI"
    subtitle="Bật/tắt các mô hình được phép sử dụng trong hệ thống tạo nội dung, hình ảnh và video."
    border
  >
    <template #append>
      <div class="d-flex align-center gap-2">
        <AppSelect
          v-model="modelTypeFilter"
          :items="['Tất cả loại', 'Văn bản (LLM)', 'Hình ảnh', 'Video']"
          hide-details
          style="min-width: 160px;"
        />
        <VBtn
          prepend-icon="tabler-plus"
          size="small"
          @click="emit('openAddModel')"
        >
          Thêm Model
        </VBtn>
      </div>
    </template>

    <VCardText class="pa-0">
      <VTable
        density="comfortable"
        class="border-t"
      >
        <thead>
          <tr class="bg-grey-lighten-5">
            <th>Mô hình</th>
            <th>Nhà cung cấp</th>
            <th>Phân loại</th>
            <th>Context / Độ phân giải</th>
            <th>Chi phí</th>
            <th>Tốc độ</th>
            <th>Kích hoạt</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="m in models"
            :key="m.id"
          >
            <td class="font-weight-medium">
              {{ m.name }}
              <VChip
                v-if="m.isDefault"
                size="x-small"
                color="primary"
                variant="tonal"
                class="ms-2"
              >
                Mặc định
              </VChip>
            </td>
            <td>{{ m.provider }}</td>
            <td>
              <VChip
                size="small"
                :color="m.typeColor"
                variant="tonal"
              >
                {{ m.type }}
              </VChip>
            </td>
            <td class="font-mono">
              {{ m.context }}
            </td>
            <td class="font-weight-medium">
              {{ m.cost }}
            </td>
            <td>
              <VChip
                size="small"
                color="success"
                variant="outlined"
              >
                {{ m.speed }}
              </VChip>
            </td>
            <td>
              <VSwitch
                v-model="m.active"
                color="primary"
                hide-details
                inset
              />
            </td>
          </tr>
        </tbody>
      </VTable>
    </VCardText>
  </VCard>
</template>

<style scoped>
.font-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}
</style>
