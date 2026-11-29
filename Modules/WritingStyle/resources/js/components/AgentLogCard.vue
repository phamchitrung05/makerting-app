<!--
  =====================================================================
  CHỨC NĂNG FILE: Card hiển thị Nhật ký xử lý của AI Agent (dữ liệu tĩnh).
  =====================================================================

  Hiển thị danh sách bước thực thi của hệ thống Agent phân tích văn phong:
  - 4 chip lọc trạng thái (Tất cả / Thành công / Cảnh báo / Lỗi) kèm số đếm động.
  - Bảng VTable chuẩn Vuexy (thời gian, bước/agent kèm avatar tonal, mô tả,
    chip trạng thái semantic).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - filterCounts(): Đếm số bản ghi nhật ký theo từng trạng thái.
  - filteredLogs(): Lọc mảng logs theo chip trạng thái đang chọn.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `logs` (Array danh sách log thực thi tĩnh).
  - OUTPUT: Render Card nhật ký Agent chuẩn Vuexy.
  =====================================================================
-->
<script setup>
const props = defineProps({
  logs: {
    type: Array,
    required: true,
  },
})

const logFilter = ref('all')

/*
 * CHỨC NĂNG: Đếm số lượng bản ghi nhật ký theo từng nhóm trạng thái.
 * INPUT: props.logs.
 * OUTPUT: Object { all, success, warning, error }.
 */
const filterCounts = computed(() => ({
  all: props.logs.length,
  success: props.logs.filter(item => item.status === 'success').length,
  warning: props.logs.filter(item => item.status === 'warning').length,
  error: props.logs.filter(item => item.status === 'error').length,
}))

const filterOptions = computed(() => [
  { value: 'all', label: 'Tất cả', count: filterCounts.value.all, color: 'primary', icon: 'tabler-wand' },
  { value: 'success', label: 'Thành công', count: filterCounts.value.success, color: 'success', icon: 'tabler-check' },
  { value: 'warning', label: 'Cảnh báo', count: filterCounts.value.warning, color: 'warning', icon: 'tabler-alert-triangle' },
  { value: 'error', label: 'Lỗi', count: filterCounts.value.error, color: 'error', icon: 'tabler-circle-x' },
])

/*
 * CHỨC NĂNG: Lọc danh sách nhật ký theo trạng thái chip đang chọn.
 * INPUT: props.logs, logFilter.value.
 * OUTPUT: Array nhật ký phù hợp.
 */
const filteredLogs = computed(() => {
  if (logFilter.value === 'all')
    return props.logs

  return props.logs.filter(item => item.status === logFilter.value)
})
</script>

<template>
  <VCard class="flex-grow-1">
    <VCardItem>
      <template #prepend>
        <VAvatar
          color="primary"
          variant="tonal"
          rounded
          size="38"
        >
          <VIcon
            icon="tabler-clock"
            size="20"
          />
        </VAvatar>
      </template>

      <VCardTitle class="text-subtitle-1 font-weight-medium">
        Nhật ký xử lý của Agent
      </VCardTitle>
      <VCardSubtitle class="text-body-2">
        Theo dõi chi tiết các bước phân tích, công cụ và kết quả mà agent thực hiện.
      </VCardSubtitle>
    </VCardItem>

    <VCardText>
      <!-- 4 Chip lọc trạng thái -->
      <div class="d-flex align-center flex-wrap gap-2 mb-4">
        <VChip
          v-for="opt in filterOptions"
          :key="opt.value"
          size="small"
          :color="logFilter === opt.value ? opt.color : 'secondary'"
          :variant="logFilter === opt.value ? 'flat' : 'tonal'"
          :prepend-icon="opt.icon"
          class="cursor-pointer"
          @click="logFilter = opt.value"
        >
          {{ opt.label }} ({{ opt.count }})
        </VChip>
      </div>

      <!-- Bảng nhật ký thực thi -->
      <div class="border rounded overflow-x-auto">
        <VTable>
          <thead>
            <tr>
              <th class="text-caption text-medium-emphasis">
                Thời gian
              </th>
              <th class="text-caption text-medium-emphasis">
                Agent / Bước
              </th>
              <th class="text-caption text-medium-emphasis">
                Mô tả
              </th>
              <th class="text-end text-caption text-medium-emphasis">
                Trạng thái
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="log in filteredLogs"
              :key="`${log.time}-${log.agent}`"
            >
              <td class="text-caption text-medium-emphasis text-no-wrap">
                {{ log.time }}
              </td>

              <td class="text-no-wrap">
                <div class="d-flex align-center">
                  <VAvatar
                    :color="log.color"
                    variant="tonal"
                    size="26"
                    rounded
                    class="me-2 flex-shrink-0"
                  >
                    <VIcon
                      :icon="log.icon"
                      size="15"
                    />
                  </VAvatar>
                  <span class="text-body-2 font-weight-medium">
                    {{ log.agent }}
                  </span>
                </div>
              </td>

              <td class="text-body-2 text-medium-emphasis">
                {{ log.desc }}
              </td>

              <td class="text-end text-no-wrap">
                <VChip
                  size="x-small"
                  :color="log.statusColor"
                  variant="tonal"
                  :prepend-icon="log.statusIcon"
                >
                  {{ log.statusLabel }}
                </VChip>
              </td>
            </tr>
          </tbody>
        </VTable>
      </div>
    </VCardText>
  </VCard>
</template>
