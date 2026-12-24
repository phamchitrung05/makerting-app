/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable kiểm định cấu trúc đồ thị trực tiếp trên
 * Canvas qua endpoint `POST /v1/admin/ai-workflow/workflows/validate-graph`
 * (`useAiWorkflowGraphValidation`).
 * =====================================================================
 */
import { firstErrorMessage } from '@/utils/api'
import { aiWorkflowApi } from '../services/aiWorkflowApi'
import { useAiWorkflowCanvasStore } from '../stores/aiWorkflowCanvas'

export function useAiWorkflowGraphValidation() {
  const canvasStore = useAiWorkflowCanvasStore()

  /**
   * CHỨC NĂNG: Gửi đồ thị hiện tại lên `WorkflowGraphValidator` để kiểm tra lỗi
   * (thiếu Trigger, node cô lập, vòng lặp vô hạn, biểu thức sai cú pháp, thiếu cấu hình).
   */
  async function runGraphValidation(currentViewport = null) {
    canvasStore.validating = true
    try {
      const graphPayload = canvasStore.serializeGraph(currentViewport)
      const res = await aiWorkflowApi.validateGraph(graphPayload)
      const errors = Array.isArray(res?.errors) ? res.errors : []

      canvasStore.setValidationErrors(errors)

      return {
        ok: true,
        valid: Boolean(res?.valid) && errors.length === 0,
        errors,
      }
    } catch (error) {
      return {
        ok: false,
        valid: false,
        errors: [],
        message: firstErrorMessage(error),
      }
    } finally {
      canvasStore.validating = false
    }
  }

  return {
    runGraphValidation,
  }
}
