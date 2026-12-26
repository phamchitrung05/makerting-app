<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "API & Tích hợp" trong trang Cài đặt hệ thống.
  =====================================================================
  - Hiển thị trạng thái hạ tầng Python Engine dùng chung toàn hệ thống
    (`GET /api/v1/admin/core/python-engine/health` từ `Modules/Core`).
  - Liệt kê các feature Python đang đăng ký (`imposition`, ...), trạng
    thái xác thực `X-Internal-Token` và vùng lưu trữ path-jail.
  =====================================================================
-->
<script setup>
import { computed, onMounted, ref, shallowRef } from 'vue'
import { $api } from '@/utils/api'

const pythonHealth = ref(null)
const checkingPython = shallowRef(false)

const engineOnline = computed(() =>
  Boolean(pythonHealth.value?.reachable || pythonHealth.value?.ok || pythonHealth.value?.status === 'ok'),
)

const activeFeatures = computed(() => {
  const list = pythonHealth.value?.features

  return Array.isArray(list) ? list : []
})

async function refreshPythonHealth() {
  checkingPython.value = true
  try {
    pythonHealth.value = await $api('/v1/admin/core/python-engine/health', { method: 'GET' })
  } catch (e) {
    pythonHealth.value = {
      reachable: false,
      status: 'unreachable',
      error: e?.message || 'Không kết nối được Python Engine nội bộ.',
    }
  } finally {
    checkingPython.value = false
  }
}

onMounted(() => {
  refreshPythonHealth()
})
</script>

<template>
  <div class="d-flex flex-column gap-5">
    <!-- Trạng thái Python Engine dùng chung (`services/python-engine`) -->
    <VCard>
      <VCardText class="d-flex flex-wrap align-center justify-space-between gap-4">
        <div class="d-flex align-center gap-3">
          <VAvatar
            :color="engineOnline ? 'success' : 'error'"
            variant="tonal"
            size="44"
            rounded
          >
            <VIcon
              :icon="engineOnline ? 'tabler-cpu' : 'tabler-cpu-off'"
              size="24"
            />
          </VAvatar>
          <div>
            <div class="d-flex flex-wrap align-center gap-2">
              <span class="text-subtitle-1 font-weight-semibold">
                Python Engine nội bộ (services/python-engine)
              </span>
              <VChip
                :color="engineOnline ? 'success' : 'error'"
                size="x-small"
                variant="tonal"
              >
                {{ engineOnline ? 'Đang hoạt động' : 'Chưa kết nối' }}
              </VChip>
            </div>
            <div class="text-body-2 text-medium-emphasis mt-1">
              <template v-if="engineOnline">
                Phiên bản {{ pythonHealth?.version || '0.2.0' }}
                <template v-if="pythonHealth?.python_version">
                  · Python {{ pythonHealth.python_version }}
                </template>
                · Token: {{ pythonHealth?.token_configured ? 'Đã cấu hình' : 'Chưa cấu hình' }}
                · Lưu trữ: {{ pythonHealth?.storage_ready ? 'Sẵn sàng' : 'Chưa sẵn sàng' }}
              </template>
              <template v-else>
                {{ pythonHealth?.error || 'Hãy khởi động services/python-engine tại 127.0.0.1:8001 (run-dev.ps1).' }}
              </template>
            </div>
            <div
              v-if="engineOnline && activeFeatures.length > 0"
              class="d-flex flex-wrap align-center gap-1 mt-2"
            >
              <span class="text-caption text-medium-emphasis me-1">Tính năng đã nạp:</span>
              <VChip
                v-for="feat in activeFeatures"
                :key="feat"
                size="x-small"
                color="primary"
                variant="tonal"
              >
                {{ feat }}
              </VChip>
            </div>
          </div>
        </div>

        <VBtn
          variant="tonal"
          color="secondary"
          size="small"
          prepend-icon="tabler-refresh"
          :loading="checkingPython"
          @click="refreshPythonHealth"
        >
          Kiểm tra lại
        </VBtn>
      </VCardText>
    </VCard>

    <VCard
      title="API & Webhooks"
      subtitle="Quản lý khóa API và tích hợp dịch vụ bên ngoài"
    >
      <VCardText>
        <VAlert
          color="info"
          variant="tonal"
          icon="tabler-info-circle"
        >
          Các mục cấu hình Webhook & API khóa ngoài sẽ được bổ sung tại đây.
        </VAlert>
      </VCardText>
    </VCard>
  </div>
</template>
