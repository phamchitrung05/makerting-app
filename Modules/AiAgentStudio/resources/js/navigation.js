/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nhóm header và mục menu Sidebar cho AiAgentStudio.
 * =====================================================================
 * Đặt tiêu đề phân nhóm 'AI AGENT' ở order = 64 (ngay sau nhóm 'MODULE' của
 * WritingStyle/VisualStyle và trước nhóm 'SYSTEM' ở order = 65), kèm mục
 * menu 'Agent' trỏ tới route `admin-ai-agent-studio-agents-list` khớp với
 * `StudioAgentTaskCenterAdapter::detailRoute()`.
 *
 * CÁC HÀM/METHOD TRONG FILE: export order, position và default mảng nav item.
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Mảng nav item cho VerticalNav/HorizontalNav.
 * =====================================================================
 */
export const order = 64

// Ghim lên đầu sidebar (cùng nhóm top với Blog/MODULE/SYSTEM/Media).
export const position = 'top'

export default [
  { heading: 'AI AGENT' },
  {
    title: 'Agent',
    icon: { icon: 'tabler-robot' },
    to: 'admin-ai-agent-studio-agents-list',
  },
  {
    title: 'Kho Tri thức',
    icon: { icon: 'tabler-book-2' },
    to: 'admin-ai-agent-studio-knowledge',
  },
  {
    title: 'Skill',
    icon: { icon: 'tabler-sparkles' },
    to: 'admin-ai-agent-studio-skills',
  },
  {
    title: 'Tool',
    icon: { icon: 'tabler-tools' },
    to: 'admin-ai-agent-studio-tools',
  },
  {
    title: 'Nguồn dữ liệu',
    icon: { icon: 'tabler-database-search' },
    to: 'admin-ai-agent-studio-resources',
  },
  {
    title: 'Sandbox Test',
    icon: { icon: 'tabler-flask' },
    to: 'admin-ai-agent-studio-sandbox',
  },
]
