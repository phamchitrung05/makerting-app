<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel hiển thị kết quả Playground Visual Style V2 —
  Top 3 Style đề xuất (RRF + lý do + mục cần chỉnh), trạng thái
  `no_match` / `needs_clarification` và dải màu bản phối DNA 3 lớp cùng 4 khối:
  Giữ lại / Ghi đè / Loại trừ / Cảnh báo kỹ thuật & OCR tiếng Việt.
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: decisionMeta, disabledChannelEntries,
  promptPayloadFormatted, warningColor phân loại cảnh báo theo mức độ.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): Kết quả và lịch sử → lời cảnh báo, chọn phối, khóa, phản hồi.
  =====================================================================
-->
<script setup>
import { computed, shallowRef } from 'vue'
import VisualPaletteDots from '../VisualPaletteDots.vue'
import VisualStyleMatchFeedbackCard from './VisualStyleMatchFeedbackCard.vue'

const props = defineProps({
  matchResult: { type: Object, default: null },
  mixResult: { type: Object, default: null },
  mixHistory: { type: Array, default: () => [] },
  selectedStyleId: { type: Number, default: null },
  resolvingMix: { type: Boolean, default: false },
  lockingMix: { type: Boolean, default: false },
  submittingFeedback: { type: Boolean, default: false },
  savedFeedback: { type: Object, default: null },
})

const emit = defineEmits(['selectAndMix', 'lockMix', 'submitFeedback'])

const showPayloadJson = shallowRef(false)

const decisionMeta = computed(() => {
  const decision = props.matchResult?.decision
  if (decision === 'matched')
    return { color: 'success', icon: 'tabler-circle-check', title: 'Tìm thấy Style phù hợp (Top 3 RRF)' }
  if (decision === 'needs_clarification')
    return { color: 'warning', icon: 'tabler-alert-triangle', title: 'Phát hiện mâu thuẫn — Cần hỏi làm rõ trước khi tạo ảnh' }
  if (decision === 'no_match')
    return { color: 'secondary', icon: 'tabler-search-off', title: 'Từ chối an toàn (no_match) — Chưa có Style đạt ngưỡng' }

  return null
})

const disabledChannelEntries = computed(() => Object.entries(props.matchResult?.disabled_channels || {}))

const promptPayloadFormatted = computed(() => (
  props.mixResult?.prompt_payload
    ? JSON.stringify(props.mixResult.prompt_payload, null, 2)
    : ''
))

function warningColor(severity) {
  if (severity === 'error')
    return 'error'
  if (severity === 'warning')
    return 'warning'

  return 'info'
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <!-- Trạng thái trống ban đầu -->
    <VCard v-if="!matchResult && !mixResult">
      <VCardText class="py-12 text-center">
        <VAvatar
          size="56"
          color="primary"
          variant="tonal"
          class="mb-3"
        >
          <VIcon
            icon="tabler-sparkles"
            size="28"
          />
        </VAvatar>
        <div class="text-h6 mb-1">
          Sẵn sàng thử nghiệm (0đ tạo ảnh)
        </div>
        <div class="text-body-2 text-medium-emphasis">
          Nhập brief hoặc bấm <strong>Nạp ca mẫu CHÚT</strong> ở cột trái rồi chọn <strong>Tìm Top 3 Style</strong> để xem kết quả xếp hạng RRF &amp; bản phối DNA 3 lớp.
        </div>
      </VCardText>
    </VCard>

    <!-- Khối 1: Kết quả Tìm kiếm 3 kiểu & Top 3 Style -->
    <VCard v-if="matchResult">
      <VCardItem>
        <VCardTitle class="d-flex align-center gap-2 flex-wrap">
          <span>Kết quả tìm kiếm ({{ matchResult.query_mode }})</span>
          <VChip
            size="x-small"
            variant="tonal"
            color="primary"
          >
            {{ matchResult.elapsed_ms }} ms
          </VChip>
        </VCardTitle>
        <VCardSubtitle v-if="matchResult.match_id">
          Audit #{{ matchResult.match_id }} • Kênh bật: {{ (matchResult.active_channels || []).join(', ') || 'không có' }}
        </VCardSubtitle>
      </VCardItem>

      <VCardText class="d-flex flex-column gap-3">
        <VAlert
          v-if="decisionMeta"
          :color="decisionMeta.color"
          variant="tonal"
          :icon="decisionMeta.icon"
        >
          <div class="font-weight-semibold">
            {{ decisionMeta.title }}
          </div>
          <ul
            v-if="matchResult.clarification_questions?.length"
            class="mt-2 ps-5 mb-0"
          >
            <li
              v-for="(q, idx) in matchResult.clarification_questions"
              :key="`q-${idx}`"
            >
              {{ q }}
            </li>
          </ul>
        </VAlert>

        <!-- Các kênh đã tự động vô hiệu -->
        <div
          v-if="disabledChannelEntries.length"
          class="d-flex flex-column gap-1"
        >
          <div
            v-for="[channel, reason] in disabledChannelEntries"
            :key="channel"
            class="text-caption text-medium-emphasis d-flex align-center gap-2"
          >
            <VChip
              size="x-small"
              color="secondary"
              variant="outlined"
            >
              Tắt {{ channel }}
            </VChip>
            <span>{{ reason }}</span>
          </div>
        </div>

        <!-- Danh sách Top 3 ứng viên -->
        <div
          v-if="matchResult.candidates?.length"
          class="d-flex flex-column gap-3"
        >
          <VCard
            v-for="(cand, idx) in matchResult.candidates"
            :key="cand.style_id"
            variant="outlined"
            :class="{ 'pg-cand-selected': cand.style_id === selectedStyleId }"
          >
            <VCardText class="d-flex flex-column gap-2">
              <div class="d-flex align-center justify-space-between gap-2 flex-wrap">
                <div class="d-flex align-center gap-2">
                  <VChip
                    size="small"
                    :color="idx === 0 ? 'success' : 'primary'"
                  >
                    #{{ idx + 1 }}
                  </VChip>
                  <span class="text-subtitle-1 font-weight-semibold">
                    {{ cand.style_name }}
                  </span>
                  <VChip
                    size="x-small"
                    variant="tonal"
                  >
                    v{{ cand.style_version }} • {{ cand.design_type }}
                  </VChip>
                </div>

                <div class="d-flex align-center gap-2">
                  <VChip
                    size="small"
                    color="info"
                    variant="tonal"
                  >
                    RRF {{ Math.round((cand.normalized_score || 0) * 100) }}%
                  </VChip>
                  <VBtn
                    size="small"
                    color="primary"
                    prepend-icon="tabler-layers-intersect"
                    :loading="resolvingMix && cand.style_id === selectedStyleId"
                    @click="emit('selectAndMix', cand.style_id)"
                  >
                    Chọn &amp; Phối 3 lớp
                  </VBtn>
                </div>
              </div>

              <div
                v-if="cand.reasons?.length"
                class="d-flex flex-wrap gap-1"
              >
                <VChip
                  v-for="(r, rIdx) in cand.reasons"
                  :key="`r-${rIdx}`"
                  size="x-small"
                  color="success"
                  variant="tonal"
                >
                  {{ r }}
                </VChip>
              </div>

              <div
                v-if="cand.adjustments_needed?.length"
                class="text-caption text-medium-emphasis"
              >
                <strong>Cần chỉnh theo brief:</strong> {{ cand.adjustments_needed.join(' • ') }}
              </div>
            </VCardText>
          </VCard>
        </div>
      </VCardText>
    </VCard>

    <!-- Khối 1.5: Vòng phản hồi nhân viên (Task 3.3) -->
    <VisualStyleMatchFeedbackCard
      v-if="matchResult?.match_id"
      :match-id="Number(matchResult.match_id)"
      :selected-style-id="selectedStyleId"
      :submitting="submittingFeedback"
      :saved-feedback="savedFeedback"
      @submit-feedback="emit('submitFeedback', $event)"
    />

    <!-- Khối 2: Bản phối DNA 3 lớp (Giữ lại / Ghi đè / Loại trừ / Cảnh báo) -->
    <VCard v-if="mixResult">
      <VCardItem>
        <VCardTitle class="d-flex align-center gap-2 flex-wrap">
          <span>Bản phối DNA 3 lớp — v{{ mixResult.brief_version }}</span>
          <VChip
            size="x-small"
            :color="mixResult.locked_by_user ? 'warning' : 'success'"
            variant="tonal"
          >
            {{ mixResult.locked_by_user ? 'Đã khóa cố định' : mixResult.status }}
          </VChip>
          <VChip
            v-if="mixResult.preserved_previous_layout"
            size="x-small"
            color="info"
            variant="tonal"
          >
            Giữ nguyên bố cục cũ
          </VChip>
        </VCardTitle>
        <VCardSubtitle>
          Case <code>{{ mixResult.case_id }}</code>
          <span v-if="mixResult.style_name"> • Style nền: {{ mixResult.style_name }} (v{{ mixResult.style_version }})</span>
        </VCardSubtitle>
        <template #append>
          <div class="d-flex gap-2">
            <VBtn
              v-if="mixResult.mix_id && !mixResult.locked_by_user"
              size="small"
              color="warning"
              variant="tonal"
              prepend-icon="tabler-lock"
              :loading="lockingMix"
              @click="emit('lockMix')"
            >
              Khóa bản phối
            </VBtn>
            <VBtn
              size="small"
              variant="text"
              color="secondary"
              @click="showPayloadJson = !showPayloadJson"
            >
              {{ showPayloadJson ? 'Ẩn JSON Agent' : 'Xem JSON Agent' }}
            </VBtn>
          </div>
        </template>
      </VCardItem>

      <VDivider />

      <VCardText class="d-flex flex-column gap-4">
        <VisualPaletteDots :hexes="mixResult.resolved_dna?.color_mood?.palette_hex" />
        <VRow dense>
          <VCol
            cols="12"
            md="4"
          >
            <div class="pg-summary-box pa-3 rounded border h-100">
              <div class="text-caption font-weight-bold text-success text-uppercase mb-2">
                Giữ lại (Style / Nguồn ảnh)
              </div>
              <ul
                v-if="mixResult.kept_summary?.length"
                class="ps-4 mb-0 text-body-2"
              >
                <li
                  v-for="(item, idx) in mixResult.kept_summary"
                  :key="`k-${idx}`"
                >
                  {{ item }}
                </li>
              </ul>
              <div
                v-else
                class="text-caption text-medium-emphasis"
              >
                Không có mục giữ lại từ Style nền.
              </div>
            </div>
          </VCol>

          <VCol
            cols="12"
            md="4"
          >
            <div class="pg-summary-box pa-3 rounded border h-100">
              <div class="text-caption font-weight-bold text-primary text-uppercase mb-2">
                Ghi đè (Brief mới nhất)
              </div>
              <ul
                v-if="mixResult.overridden_summary?.length"
                class="ps-4 mb-0 text-body-2"
              >
                <li
                  v-for="(item, idx) in mixResult.overridden_summary"
                  :key="`o-${idx}`"
                >
                  {{ item }}
                </li>
              </ul>
              <div
                v-else
                class="text-caption text-medium-emphasis"
              >
                Chưa có ghi đè trường nào.
              </div>
            </div>
          </VCol>

          <VCol
            cols="12"
            md="4"
          >
            <div class="pg-summary-box pa-3 rounded border h-100">
              <div class="text-caption font-weight-bold text-error text-uppercase mb-2">
                Loại trừ (An toàn &amp; 2D)
              </div>
              <ul
                v-if="mixResult.excluded_summary?.length"
                class="ps-4 mb-0 text-body-2"
              >
                <li
                  v-for="(item, idx) in mixResult.excluded_summary"
                  :key="`e-${idx}`"
                >
                  {{ item }}
                </li>
              </ul>
              <div
                v-else
                class="text-caption text-medium-emphasis"
              >
                Không có trường nào bị loại trừ.
              </div>
            </div>
          </VCol>
        </VRow>

        <!-- Cảnh báo xung đột / kỹ thuật / OCR tiếng Việt -->
        <div
          v-if="mixResult.warnings?.length"
          class="d-flex flex-column gap-2"
        >
          <div class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
            Cảnh báo xung đột / Kỹ thuật in / OCR tiếng Việt
          </div>
          <VAlert
            v-for="(w, wIdx) in mixResult.warnings"
            :key="`w-${wIdx}`"
            :color="warningColor(w.severity)"
            variant="tonal"
            density="compact"
          >
            {{ w.message }}
          </VAlert>
        </div>

        <!-- Payload JSON sạch gửi Agent -->
        <pre
          v-if="showPayloadJson"
          class="pg-json-pre pa-3 rounded border text-caption mb-0"
        >{{ promptPayloadFormatted }}</pre>

        <!-- Lịch sử phiên bản của Case -->
        <div
          v-if="mixHistory.length"
          class="d-flex align-center gap-2 flex-wrap pt-1"
        >
          <span class="text-caption text-medium-emphasis">Lịch sử Case:</span>
          <VChip
            v-for="item in mixHistory"
            :key="item.id"
            size="x-small"
            :color="item.brief_version === mixResult.brief_version ? 'primary' : 'secondary'"
            variant="tonal"
          >
            v{{ item.brief_version }} ({{ item.status }})
          </VChip>
        </div>
      </VCardText>
    </VCard>
  </div>
</template>

<style lang="scss" scoped>
.pg-cand-selected {
  border-color: rgb(var(--v-theme-primary)) !important;
}

.pg-summary-box {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.pg-json-pre {
  overflow-x: auto;
  max-block-size: 320px;
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgba(var(--v-theme-on-surface), 0.04);
  white-space: pre-wrap;
  word-break: break-word;
}
</style>
