<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab 2 "Nhà cung cấp" bên trong Cài đặt AI & Mô hình
  (hiển thị danh sách cấu hình API Key, Endpoint và hạn mức tháng demo).
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (khởi tạo dữ liệu demo cục bộ từ `createDefaultProviderDetails`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : không.
  - OUTPUT: emit `openAddProvider` khi bấm nút Thêm nhà cung cấp.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import { createDefaultProviderDetails } from '../../data/aiModelsStaticData'

const emit = defineEmits(['openAddProvider'])

const providerDetails = ref(createDefaultProviderDetails())
</script>

<template>
  <VCard
    title="Cấu hình Nhà cung cấp AI (API Keys &amp; Endpoints)"
    subtitle="Thiết lập khóa xác thực API, kiểm tra độ trễ phản hồi và giới hạn ngân sách cho từng nhà cung cấp."
    border
  >
    <template #append>
      <div class="d-flex align-center gap-2">
        <VBtn
          prepend-icon="tabler-plug-connected"
          size="small"
        >
          Kiểm tra tất cả kết nối
        </VBtn>
        <VBtn
          prepend-icon="tabler-plus"
          size="small"
          @click="emit('openAddProvider')"
        >
          Thêm nhà cung cấp
        </VBtn>
      </div>
    </template>

    <VCardText>
      <VRow>
        <VCol
          v-for="prov in providerDetails"
          :key="prov.name"
          cols="12"
          md="6"
        >
          <VCard
            border
            class="pa-4 h-100 d-flex flex-column justify-space-between"
          >
            <div>
              <div class="d-flex justify-space-between align-start mb-4">
                <div class="d-flex align-center">
                  <VAvatar
                    :color="prov.bg"
                    size="40"
                    rounded="lg"
                    class="me-3 font-weight-bold"
                  >
                    <VIcon
                      :color="prov.color"
                      size="20"
                      :icon="prov.icon"
                    />
                  </VAvatar>
                  <div>
                    <div class="text-body-1 font-weight-medium">
                      {{ prov.name }}
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      Độ trễ TB: <strong>{{ prov.latency }}</strong> • {{ prov.modelsCount }} mô hình
                    </div>
                  </div>
                </div>
                <VSwitch
                  v-model="prov.enabled"
                  color="primary"
                  hide-details
                  inset
                />
              </div>

              <div class="mb-4">
                <div class="text-body-2 font-weight-medium mb-2">
                  API Secret Key
                </div>
                <AppTextField
                  v-model="prov.apiKey"
                  :type="prov.showKey ? 'text' : 'password'"
                  :append-inner-icon="prov.showKey ? 'tabler-eye-off' : 'tabler-eye'"
                  hide-details
                  @click:append-inner="prov.showKey = !prov.showKey"
                />
              </div>

              <VRow
                dense
                class="mb-4"
              >
                <VCol cols="7">
                  <div class="text-body-2 font-weight-medium mb-2">
                    Base URL / Endpoint
                  </div>
                  <AppTextField
                    v-model="prov.endpoint"
                    hide-details
                  />
                </VCol>
                <VCol cols="5">
                  <div class="text-body-2 font-weight-medium mb-2">
                    Hạn mức tháng ($)
                  </div>
                  <AppTextField
                    v-model="prov.monthlyCap"
                    prefix="$"
                    hide-details
                  />
                </VCol>
              </VRow>
            </div>

            <div class="d-flex justify-space-between align-center pt-3 border-t">
              <VChip
                size="small"
                :color="prov.enabled ? 'success' : 'warning'"
                variant="tonal"
              >
                {{ prov.enabled ? 'Đã xác thực API' : 'Chưa kích hoạt' }}
              </VChip>
              <VBtn
                variant="text"
                size="small"
                prepend-icon="tabler-plug-connected"
              >
                Ping thử
              </VBtn>
            </div>
          </VCard>
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
