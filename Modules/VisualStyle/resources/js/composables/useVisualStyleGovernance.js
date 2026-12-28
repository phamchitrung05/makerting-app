/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable điều phối dữ liệu cho Tab Vận hành & Tự chọn
 * (Giai đoạn 3 — Task 3.3 & 3.4): KPI vòng phản hồi, công tắc tự chọn
 * theo từng Agent và danh sách phiếu Đề xuất tách Biến thể Style mới.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { visualStyleV2Api } from '../services/visualStyleV2Api'

export function useVisualStyleGovernance() {
  const snackbar = useSnackbar()

  const loading = shallowRef(false)
  const savingAgentCode = shallowRef(null)
  const scanning = shallowRef(false)
  const reviewingId = shallowRef(null)

  const metrics = ref(null)
  const policies = ref([])
  const proposals = ref([])

  async function loadAll() {
    loading.value = true
    try {
      const [metricsRes, policiesRes, proposalsRes] = await Promise.all([
        visualStyleV2Api.getVisualMatchMetrics(),
        visualStyleV2Api.listAgentPolicies(),
        visualStyleV2Api.listVariantProposals(),
      ])

      metrics.value = metricsRes?.metrics || null
      policies.value = Array.isArray(policiesRes?.items) ? policiesRes.items : []
      proposals.value = Array.isArray(proposalsRes?.items) ? proposalsRes.items : []
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không tải được dữ liệu Vận hành & Tự chọn.')
    } finally {
      loading.value = false
    }
  }

  async function savePolicy(policy) {
    if (!policy?.agent_code)
      return

    savingAgentCode.value = policy.agent_code
    try {
      const updated = await visualStyleV2Api.upsertAgentPolicy(policy.agent_code, {
        agent_label: policy.agent_label || null,
        auto_select_enabled: Boolean(policy.auto_select_enabled),
        min_top1_score: Number(policy.min_top1_score ?? 0.75),
        min_score_gap: Number(policy.min_score_gap ?? 0.15),
        require_zero_conflicts: Boolean(policy.require_zero_conflicts ?? true),
        notes: policy.notes || null,
      })

      const idx = policies.value.findIndex(p => p.agent_code === policy.agent_code)
      if (idx >= 0)
        policies.value[idx] = updated
      else
        policies.value.push(updated)
      snackbar.success(`Đã cập nhật công tắc tự chọn cho Agent [${policy.agent_code}].`)
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không lưu được chính sách Agent.')
    } finally {
      savingAgentCode.value = null
    }
  }

  async function scanProposals(minDistinctCases = 3) {
    scanning.value = true
    try {
      const res = await visualStyleV2Api.scanVariantProposals(minDistinctCases)
      const count = Array.isArray(res?.created_or_updated) ? res.created_or_updated.length : 0

      snackbar.success(count > 0
        ? `Phát hiện ${count} đề xuất tách biến thể Style mới từ phản hồi tích lũy.`
        : 'Chưa đủ cụm phản hồi sai phong cách cùng chiều để tạo đề xuất mới.')
      await loadAll()
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Lỗi khi quét bằng chứng đề xuất biến thể.')
    } finally {
      scanning.value = false
    }
  }

  async function approveProposal(proposalId) {
    reviewingId.value = proposalId
    try {
      const res = await visualStyleV2Api.approveVariantProposal(proposalId)

      snackbar.success(`Đã tạo Style Nháp "${res?.created_style?.name || ''}" — chưa tự phát hành.`)
      await loadAll()

      return res?.created_style || null
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không duyệt được đề xuất biến thể.')

      return null
    } finally {
      reviewingId.value = null
    }
  }

  async function rejectProposal(proposalId) {
    reviewingId.value = proposalId
    try {
      await visualStyleV2Api.rejectVariantProposal(proposalId, 'Từ chối từ bảng quản trị vận hành.')
      snackbar.info('Đã từ chối phiếu đề xuất biến thể.')
      await loadAll()
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không từ chối được đề xuất biến thể.')
    } finally {
      reviewingId.value = null
    }
  }

  return {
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
  }
}
