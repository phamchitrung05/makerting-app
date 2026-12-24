/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo mục menu Sidebar cho module AiWorkflow.
 * =====================================================================
 *
 * Đặt `order = 64.1` và `position = 'top'` để nằm ngay dưới các mục của
 * nhóm `'AI AGENT'` (`AiAgentStudio` ở `order = 64`) và trước nhóm
 * `'KHÁCH HÀNG'` (`order = 64.7`), không tạo thêm heading trùng lặp.
 * =====================================================================
 */
export const order = 64.1

export const position = 'top'

export default [
  {
    title: 'Quy trình Workflow',
    icon: { icon: 'tabler-binary-tree-2' },
    to: 'admin-ai-workflow-workflows',
  },
]
