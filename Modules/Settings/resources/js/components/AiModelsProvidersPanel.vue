<!--
  =====================================================================
  CHỨC NĂNG FILE: Cụm 2 panel song song "Nhà cung cấp đang sử dụng" (trái)
  và "Kết nối nhà cung cấp & danh sách mô hình" (phải) nối `useAiConfigStore`.
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - statusColorClass(p) / statusDotColor(p): xác định màu chữ và chấm trạng thái kết nối.
  - selectProvider(prov)                   : chọn provider đang xem qua `ai.selectProvider`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `useAiConfigStore` (`providersForUI`, `selectedProviderDetail`,
  `selectedProviderId`, `loadingProviders`, `loadingModels`, `capabilityMeta`)
  + prop `syncingAll`.
  - OUTPUT: emits `openAddProvider`, `configureProvider`, `testPing`,
  `syncProviderModels`, `syncAllProviders`, `openCapabilities`, `testModelPing`.
  =====================================================================
-->
<script setup>
import { useAiConfigStore } from '@modules/CoreAi/resources/js/stores/aiConfig'

defineProps({
  syncingAll: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits([
  'openAddProvider',
  'configureProvider',
  'testPing',
  'syncProviderModels',
  'syncAllProviders',
  'openCapabilities',
  'testModelPing',
])

const ai = useAiConfigStore()

/**
 * CHỨC NĂNG: Trả class màu chữ trạng thái kết nối provider theo `test_status`.
 * INPUT: p (Object). OUTPUT: string.
 */
function statusColorClass(p) {
  const s = p?.test_status ?? p?._raw?.test_status

  return s === 'failed' ? 'text-error' : (s === 'ok' ? 'text-success' : 'text-warning')
}

/**
 * CHỨC NĂNG: Trả màu CSS cho chấm tròn trạng thái kết nối provider.
 * INPUT: p (Object). OUTPUT: string.
 */
function statusDotColor(p) {
  const s = p?.test_status ?? p?._raw?.test_status

  return s === 'failed'
    ? 'rgb(var(--v-theme-error))'
    : (s === 'ok' ? 'rgb(var(--v-theme-success))' : 'rgb(var(--v-theme-warning))')
}

/**
 * CHỨC NĂNG: Chọn provider ở panel trái để hiển thị danh sách model tương ứng bên phải.
 * INPUT: prov (Object). OUTPUT: void.
 */
function selectProvider(prov) {
  ai.selectProvider(prov.id)
}
</script>

<template>
  <VRow
    dense
    align="stretch"
  >
    <!-- Panel trái: Danh sách nhà cung cấp -->
    <VCol
      cols="12"
      lg="7"
    >
      <VCard
        title="Nhà cung cấp đang sử dụng"
        subtitle="Quản lý kết nối và trạng thái các nhà cung cấp AI."
        border
        class="h-100 d-flex flex-column"
      >
        <template #append>
          <VBtn
            size="small"
            prepend-icon="tabler-plus"
            @click="emit('openAddProvider')"
          >
            Thêm nhà cung cấp
          </VBtn>
        </template>
        <VCardText class="pa-0 flex-grow-1 overflow-y-auto provider-list-scroll panel-fixed-h">
          <AppCardLoader
            :loading="ai.loadingProviders"
            :has-data="ai.providersForUI.length > 0"
          >
            <div class="d-flex flex-column">
              <div
                v-for="(prov, idx) in ai.providersForUI"
                :key="prov.id"
                class="provider-item d-flex align-center justify-space-between pa-4"
                :class="{
                  'border-b': idx < ai.providersForUI.length - 1,
                  'provider-item--selected': ai.selectedProviderId === prov.id,
                }"
                @click="selectProvider(prov)"
              >
                <div
                  class="d-flex align-center"
                  style="min-width: 195px;"
                >
                  <VAvatar
                    :color="prov.bg"
                    size="36"
                    rounded="lg"
                    class="me-3 font-weight-bold"
                  >
                    <VIcon
                      v-if="prov.icon"
                      :color="prov.color"
                      size="20"
                      :icon="prov.icon"
                    />
                    <span
                      v-else
                      :style="{ color: prov.color, fontSize: '13px' }"
                    >{{ prov.shortText }}</span>
                  </VAvatar>
                  <div>
                    <div class="text-body-1 font-weight-medium">
                      {{ prov.name }}
                    </div>
                    <div class="d-flex align-center gap-1">
                      <span
                        class="status-dot"
                        :style="{ backgroundColor: statusDotColor(prov) }"
                      />
                      <span
                        class="text-caption"
                        :class="statusColorClass(prov)"
                      >
                        {{ prov.statusText }}
                      </span>
                    </div>
                  </div>
                </div>
                <div class="d-none d-sm-block text-left">
                  <div class="text-body-2 font-weight-medium">
                    {{ prov.modelCount }}
                  </div>
                  <div class="text-caption text-disabled">
                    {{ prov.pricing }}
                  </div>
                </div>
                <div
                  class="d-flex align-center gap-1"
                  @click.stop
                >
                  <IconBtn
                    size="small"
                    color="primary"
                    :loading="prov.pinging"
                    :title="`Test ping ${prov.name}`"
                    @click="emit('testPing', prov)"
                  >
                    <VIcon icon="tabler-plug-connected" />
                  </IconBtn>
                  <IconBtn
                    size="small"
                    color="info"
                    :loading="prov.syncing"
                    :title="`Sync model ${prov.name}`"
                    @click="emit('syncProviderModels', prov)"
                  >
                    <VIcon icon="tabler-refresh" />
                  </IconBtn>
                  <VBtn
                    variant="tonal"
                    size="small"
                    @click="emit('configureProvider', prov)"
                  >
                    Cấu hình
                  </VBtn>
                  <IconBtn size="small">
                    <VIcon icon="tabler-dots-vertical" />
                  </IconBtn>
                </div>
              </div>
            </div>
          </AppCardLoader>
        </VCardText>
      </VCard>
    </VCol>

    <!-- Panel phải: Kết nối & danh sách model của provider đang chọn -->
    <VCol
      cols="12"
      lg="5"
    >
      <VCard
        title="Kết nối nhà cung cấp"
        :subtitle="`Test ping, đồng bộ và xem model của ${ai.selectedProviderDetail.name}.`"
        border
        class="h-100 d-flex flex-column"
      >
        <template #append>
          <VBtn
            size="small"
            variant="tonal"
            prepend-icon="tabler-refresh"
            :loading="syncingAll"
            @click="emit('syncAllProviders')"
          >
            Đồng bộ tất cả
          </VBtn>
        </template>
        <VCardText class="flex-grow-1 overflow-y-auto panel-fixed-h">
          <AppCardLoader
            :loading="ai.loadingModels"
            :has-data="(ai.selectedProviderDetail.models?.length ?? 0) > 0"
          >
            <div class="d-flex align-center justify-space-between">
              <div class="d-flex align-center">
                <VAvatar
                  :color="ai.selectedProviderDetail.bg"
                  size="40"
                  rounded="lg"
                  class="me-3 font-weight-bold"
                >
                  <VIcon
                    v-if="ai.selectedProviderDetail.icon"
                    :color="ai.selectedProviderDetail.color"
                    size="22"
                    :icon="ai.selectedProviderDetail.icon"
                  />
                  <span
                    v-else
                    :style="{ color: ai.selectedProviderDetail.color, fontSize: '13px' }"
                  >{{ ai.selectedProviderDetail.shortText }}</span>
                </VAvatar>
                <div>
                  <div class="text-body-1 font-weight-medium">
                    {{ ai.selectedProviderDetail.name }}
                  </div>
                  <div class="d-flex align-center gap-1">
                    <span
                      class="status-dot"
                      :style="{ backgroundColor: statusDotColor(ai.selectedProviderDetail) }"
                    />
                    <span
                      class="text-caption"
                      :class="statusColorClass(ai.selectedProviderDetail)"
                    >
                      {{ ai.selectedProviderDetail.statusText }}
                    </span>
                  </div>
                </div>
              </div>
              <div class="text-end">
                <div
                  class="text-caption"
                  :class="ai.selectedProviderDetail._syncError ? 'text-error font-weight-medium' : 'text-disabled'"
                >
                  {{ ai.selectedProviderDetail._syncError ?? ai.selectedProviderDetail.modelCount }}
                </div>
                <div class="text-caption text-disabled font-mono">
                  {{ ai.selectedProviderDetail.latencyText }}
                </div>
              </div>
            </div>

            <div class="d-flex gap-2 mt-4">
              <VBtn
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-plug-connected"
                :loading="ai.selectedProviderDetail.pinging"
                class="flex-grow-1"
                @click="emit('testPing', ai.selectedProviderDetail)"
              >
                Test ping
              </VBtn>
              <VBtn
                size="small"
                variant="tonal"
                color="info"
                prepend-icon="tabler-refresh"
                :loading="ai.selectedProviderDetail.syncing"
                class="flex-grow-1"
                @click="emit('syncProviderModels', ai.selectedProviderDetail)"
              >
                Sync models
              </VBtn>
            </div>

            <div class="mt-4">
              <div class="text-caption text-disabled mb-2">
                {{ ai.selectedProviderDetail.models.length }} mô hình của {{ ai.selectedProviderDetail.name }}
              </div>
              <div
                class="d-flex flex-column model-list-scroll"
                style="overflow-y: auto;"
              >
                <div
                  v-for="(m, i) in ai.selectedProviderDetail.models"
                  :key="m.id ?? m.name"
                  class="d-flex align-center justify-space-between py-2"
                  :class="{ 'border-b': i < ai.selectedProviderDetail.models.length - 1 }"
                >
                  <div class="d-flex align-center">
                    <VAvatar
                      size="28"
                      rounded="lg"
                      color="primary"
                      variant="tonal"
                      class="me-3"
                    >
                      <VIcon
                        size="15"
                        color="primary"
                        icon="tabler-cpu"
                      />
                    </VAvatar>
                    <div>
                      <div class="text-body-2 font-weight-medium">
                        {{ m.name }}
                      </div>
                      <div class="d-flex align-center gap-1">
                        <template v-if="m.capabilities?.length">
                          <VTooltip
                            v-for="cap in m.capabilities"
                            :key="cap"
                            :text="ai.capabilityMeta(cap)?.label ?? cap"
                            location="top"
                          >
                            <template #activator="{ props: tooltipProps }">
                              <VIcon
                                v-bind="tooltipProps"
                                :icon="ai.capabilityMeta(cap)?.icon ?? 'tabler-cpu'"
                                :color="ai.capabilityMeta(cap)?.color ?? 'primary'"
                                size="15"
                              />
                            </template>
                          </VTooltip>
                        </template>
                        <span
                          v-else
                          class="text-caption text-disabled"
                        >Chưa có capabilities</span>
                        <span
                          v-if="m.latencyText !== '—'"
                          class="text-caption font-mono ms-1"
                          :class="m.ok === false ? 'text-error' : 'text-success'"
                        >
                          {{ m.latencyText }}
                        </span>
                      </div>
                    </div>
                  </div>
                  <div class="d-flex align-center gap-1">
                    <IconBtn
                      size="small"
                      color="primary"
                      title="Chỉnh capabilities"
                      @click="emit('openCapabilities', m)"
                    >
                      <VIcon
                        size="16"
                        icon="tabler-adjustments"
                      />
                    </IconBtn>
                    <VBtn
                      size="x-small"
                      variant="tonal"
                      color="primary"
                      prepend-icon="tabler-plug-connected"
                      :loading="m.pinging"
                      @click="emit('testModelPing', m)"
                    >
                      Test ping
                    </VBtn>
                  </div>
                </div>
              </div>
            </div>
          </AppCardLoader>
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>

<style scoped>
.status-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  display: inline-block;
}

.provider-item {
  cursor: pointer;
  transition: background-color 0.15s ease;
}

.provider-item:hover {
  background-color: rgba(var(--v-theme-primary), 0.05);
}

.provider-item--selected {
  background-color: rgba(var(--v-theme-primary), 0.09);
  box-shadow: inset 3px 0 0 rgb(var(--v-theme-primary));
}

.font-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.panel-fixed-h {
  height: 420px;
  min-height: 420px;
}

.model-list-scroll,
.provider-list-scroll {
  scrollbar-width: thin;
  scrollbar-color: rgba(var(--v-theme-primary), 0.14) transparent;
}

.model-list-scroll::-webkit-scrollbar,
.provider-list-scroll::-webkit-scrollbar {
  width: 3px;
}

.model-list-scroll::-webkit-scrollbar-thumb,
.provider-list-scroll::-webkit-scrollbar-thumb {
  background: rgba(var(--v-theme-primary), 0.14);
  border-radius: 2px;
}

.model-list-scroll::-webkit-scrollbar-track,
.provider-list-scroll::-webkit-scrollbar-track {
  background: transparent;
}
</style>
