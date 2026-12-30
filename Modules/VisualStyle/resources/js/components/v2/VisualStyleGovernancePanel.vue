<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Vận hành & Tự chọn Visual Style (Giai đoạn 3 —
  Task 3.3 & 3.4):
  1. Thống kê Vòng phản hồi (tách rõ lỗi Style vs sửa SĐT/chính tả).
  2. Công tắc Tự chọn Style độc lập theo từng Agent (mặc định tắt).
  3. Quét & Duyệt phiếu Đề xuất tách Biến thể Style mới (tạo Nháp, không tự publish).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase -- tên trường theo API backend */
import { onMounted, shallowRef } from 'vue'
import { useVisualStyleGovernance } from '../../composables/useVisualStyleGovernance'

const emit = defineEmits(['openStyle'])

const {
  loading,
  savingAgentCode,
  scanning,
  reviewingId,
  metrics,
  policies,
  proposals,
  loadAll,
  savePolicy,
  scanProposals,
  approveProposal,
  rejectProposal,
} = useVisualStyleGovernance()

const newAgentCode = shallowRef('')
const newAgentLabel = shallowRef('')

async function handleAddAgentPolicy() {
  const code = newAgentCode.value.trim()
  if (!code)
    return

  await savePolicy({
    agent_code: code,
    agent_label: newAgentLabel.value.trim() || code,
    auto_select_enabled: false,
    min_top1_score: 0.75,
    min_score_gap: 0.15,
    require_zero_conflicts: true,
  })
  newAgentCode.value = ''
  newAgentLabel.value = ''
}

async function handleApprove(proposalId) {
  const created = await approveProposal(proposalId)
  if (created?.id)
    emit('openStyle', created.id)
}

function proposalColor(status) {
  if (status === 'approved')
    return 'success'
  if (status === 'rejected')
    return 'secondary'

  return 'warning'
}

onMounted(() => {
  loadAll()
})
</script>

<template>
  <div class="d-flex flex-column gap-6">
    <!-- Phần 1: KPI Vòng phản hồi vận hành (Task 3.3) -->
    <VCard :loading="loading">
      <VCardItem>
        <VCardTitle>Thống kê Vòng Phản hồi Nhân viên (`visual_matches`)</VCardTitle>
        <VCardSubtitle>
          Chỉ <code>wrong_style</code> tính vào tỷ lệ từ chối phong cách — sửa SĐT / đổi ý không làm lệch Style chung.
        </VCardSubtitle>
        <template #append>
          <VBtn
            size="small"
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-refresh"
            :loading="loading"
            @click="loadAll"
          >
            Cập nhật
          </VBtn>
        </template>
      </VCardItem>

      <VCardText v-if="metrics">
        <VRow dense>
          <VCol
            cols="6"
            md="3"
          >
            <div class="pa-3 rounded border">
              <div class="text-caption text-medium-emphasis">
                Tổng lượt tìm Style
              </div>
              <div class="text-h5 font-weight-semibold">
                {{ metrics.total_matches }}
              </div>
            </div>
          </VCol>
          <VCol
            cols="6"
            md="3"
          >
            <div class="pa-3 rounded border">
              <div class="text-caption text-medium-emphasis">
                Tỷ lệ sai phong cách
              </div>
              <div class="text-h5 font-weight-semibold text-error">
                {{ metrics.style_rejection_rate }}% ({{ metrics.style_rejection_count }})
              </div>
            </div>
          </VCol>
          <VCol
            cols="6"
            md="3"
          >
            <div class="pa-3 rounded border">
              <div class="text-caption text-medium-emphasis">
                Phản hồi không phải lỗi Style
              </div>
              <div class="text-h5 font-weight-semibold text-info">
                {{ metrics.non_style_feedback_count }}
              </div>
            </div>
          </VCol>
          <VCol
            cols="6"
            md="3"
          >
            <div class="pa-3 rounded border">
              <div class="text-caption text-medium-emphasis">
                Tốc độ tìm trung bình
              </div>
              <div class="text-h5 font-weight-semibold">
                {{ metrics.avg_elapsed_ms }} ms
              </div>
            </div>
          </VCol>
        </VRow>

        <div
          v-if="metrics.by_reason?.length"
          class="d-flex flex-wrap gap-2 mt-4"
        >
          <VChip
            v-for="r in metrics.by_reason"
            :key="r.value"
            size="small"
            :color="r.counts_as_style_rejection ? 'error' : 'secondary'"
            variant="tonal"
          >
            {{ r.label }}: <strong class="ms-1">{{ r.count }}</strong>
          </VChip>
        </div>
      </VCardText>
    </VCard>

    <!-- Phần 2: Công tắc Tự chọn Style theo từng Agent (Task 3.4) -->
    <VCard>
      <VCardItem>
        <VCardTitle>Công tắc Tự chọn Style theo từng Agent</VCardTitle>
        <VCardSubtitle>
          Mặc định <strong>TẮT</strong>. Khi bật, các ca sát điểm hoặc dưới ngưỡng vẫn tự chuyển nhân viên duyệt tay.
        </VCardSubtitle>
      </VCardItem>

      <VCardText class="d-flex flex-column gap-4">
        <VCard
          v-for="policy in policies"
          :key="policy.agent_code"
          variant="outlined"
        >
          <VCardText class="d-flex flex-column gap-3">
            <div class="d-flex align-center justify-space-between gap-3 flex-wrap">
              <div>
                <div class="text-subtitle-1 font-weight-semibold">
                  {{ policy.agent_label || policy.agent_code }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  Mã Agent: <code>{{ policy.agent_code }}</code>
                </div>
              </div>

              <div class="d-flex align-center gap-3">
                <VSwitch
                  v-model="policy.auto_select_enabled"
                  color="success"
                  hide-details
                  density="compact"
                  :label="policy.auto_select_enabled ? 'Đang BẬT tự chọn' : 'Đang TẮT (duyệt tay)'"
                />
                <VBtn
                  size="small"
                  color="primary"
                  prepend-icon="tabler-device-floppy"
                  :loading="savingAgentCode === policy.agent_code"
                  @click="savePolicy(policy)"
                >
                  Lưu
                </VBtn>
              </div>
            </div>

            <VRow dense>
              <VCol
                cols="12"
                sm="4"
              >
                <VTextField
                  v-model.number="policy.min_top1_score"
                  type="number"
                  step="0.05"
                  min="0.3"
                  max="1"
                  density="compact"
                  hide-details
                  label="Ngưỡng Top-1 tối thiểu (0.3 – 1.0)"
                />
              </VCol>
              <VCol
                cols="12"
                sm="4"
              >
                <VTextField
                  v-model.number="policy.min_score_gap"
                  type="number"
                  step="0.05"
                  min="0"
                  max="0.8"
                  density="compact"
                  hide-details
                  label="Chênh lệch tối thiểu Top-1 vs Top-2"
                />
              </VCol>
              <VCol
                cols="12"
                sm="4"
                class="d-flex align-center"
              >
                <VCheckbox
                  v-model="policy.require_zero_conflicts"
                  density="compact"
                  hide-details
                  label="Chặn tự chọn khi brief có mâu thuẫn"
                />
              </VCol>
            </VRow>
          </VCardText>
        </VCard>

        <!-- Thêm cấu hình cho Agent khác -->
        <div class="d-flex gap-2 align-center flex-wrap">
          <VTextField
            v-model="newAgentCode"
            density="compact"
            hide-details
            placeholder="Mã agent mới (vd: omni_inbox.quick_demo)"
            style="max-inline-size: 280px;"
          />
          <VTextField
            v-model="newAgentLabel"
            density="compact"
            hide-details
            placeholder="Tên hiển thị (tùy chọn)"
            style="max-inline-size: 260px;"
          />
          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-plus"
            :disabled="!newAgentCode.trim()"
            @click="handleAddAgentPolicy"
          >
            Thêm Agent
          </VBtn>
        </div>
      </VCardText>
    </VCard>

    <!-- Phần 3: Phiếu Đề xuất tách Biến thể Style mới (Task 3.4) -->
    <VCard>
      <VCardItem>
        <VCardTitle>Đề xuất tách Biến thể Visual Style mới</VCardTitle>
        <VCardSubtitle>
          Tự gom bằng chứng từ ≥ 3 ca độc lập cùng báo sai phong cách. Khi duyệt sẽ tạo hồ sơ <strong>Nháp</strong>, không sửa Style gốc.
        </VCardSubtitle>
        <template #append>
          <VBtn
            size="small"
            color="primary"
            variant="tonal"
            prepend-icon="tabler-radar-2"
            :loading="scanning"
            @click="scanProposals(3)"
          >
            Quét bằng chứng
          </VBtn>
        </template>
      </VCardItem>

      <VCardText>
        <div
          v-if="!proposals.length"
          class="text-body-2 text-medium-emphasis py-4 text-center"
        >
          Chưa có phiếu đề xuất biến thể nào. Bấm <strong>Quét bằng chứng</strong> sau khi có phản hồi vận hành tích lũy.
        </div>

        <div
          v-else
          class="d-flex flex-column gap-3"
        >
          <VCard
            v-for="p in proposals"
            :key="p.id"
            variant="outlined"
          >
            <VCardText class="d-flex flex-column gap-2">
              <div class="d-flex align-center justify-space-between gap-2 flex-wrap">
                <div class="d-flex align-center gap-2 flex-wrap">
                  <VChip
                    size="x-small"
                    :color="proposalColor(p.status)"
                  >
                    {{ p.status_label }}
                  </VChip>
                  <span class="text-subtitle-1 font-weight-semibold">{{ p.proposed_name }}</span>
                  <VChip
                    size="x-small"
                    variant="tonal"
                    color="info"
                  >
                    {{ p.distinct_case_count }} ca độc lập • {{ p.evidence_count }} phản hồi
                  </VChip>
                </div>

                <div
                  v-if="p.status === 'pending'"
                  class="d-flex gap-2"
                >
                  <VBtn
                    size="small"
                    color="success"
                    prepend-icon="tabler-check"
                    :loading="reviewingId === p.id"
                    @click="handleApprove(p.id)"
                  >
                    Duyệt → Tạo Nháp
                  </VBtn>
                  <VBtn
                    size="small"
                    color="secondary"
                    variant="tonal"
                    prepend-icon="tabler-x"
                    :loading="reviewingId === p.id"
                    @click="rejectProposal(p.id)"
                  >
                    Từ chối
                  </VBtn>
                </div>
                <VBtn
                  v-else-if="p.created_style_id"
                  size="small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-external-link"
                  @click="emit('openStyle', p.created_style_id)"
                >
                  Mở Style Nháp #{{ p.created_style_id }}
                </VBtn>
              </div>

              <div class="text-body-2 text-medium-emphasis">
                Style gốc: <strong>{{ p.base_style_name || `#${p.base_style_id}` }}</strong>
                <span v-if="p.summary_note"> — {{ p.summary_note }}</span>
              </div>
            </VCardText>
          </VCard>
        </div>
      </VCardText>
    </VCard>
  </div>
</template>
