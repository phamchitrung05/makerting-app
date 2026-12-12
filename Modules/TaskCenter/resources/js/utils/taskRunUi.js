/*
 * =====================================================================
 * CHỨC NĂNG FILE: Từ điển tĩnh & helper dùng chung cho UI TaskCenter.
 * =====================================================================
 * - Tập trung 1 nơi các hằng số trạng thái, danh mục tab (AI / Thường),
 *   lựa chọn filter cho trang quản trị, và hàm format thời gian/JSON.
 * - Dùng chung cho SystemTaskQueueDialog, TaskRunDetailDialog và
 *   trang pages/tasks/index.vue (tránh trùng lặp dữ liệu tĩnh).
 * =====================================================================
 */

export const DEFAULT_TASK_POLL_MS = 4000

export const ACTIVE_TASK_STATUSES = ['queued', 'running']

export const TASK_STATUS_META_MAP = {
  queued: {
    value: 'queued',
    label: 'Đang chờ',
    color: 'secondary',
    icon: 'tabler-clock',
  },
  running: {
    value: 'running',
    label: 'Đang chạy',
    color: 'primary',
    icon: 'tabler-loader-2',
  },
  completed: {
    value: 'completed',
    label: 'Hoàn tất',
    color: 'success',
    icon: 'tabler-circle-check',
  },
  partial: {
    value: 'partial',
    label: 'Hoàn tất 1 phần',
    color: 'warning',
    icon: 'tabler-alert-triangle',
  },
  failed: {
    value: 'failed',
    label: 'Thất bại',
    color: 'error',
    icon: 'tabler-alert-circle',
  },
  cancelled: {
    value: 'cancelled',
    label: 'Đã hủy',
    color: 'secondary',
    icon: 'tabler-ban',
  },
}

export const TASK_STATUS_OPTIONS = Object.values(TASK_STATUS_META_MAP).map(item => ({
  title: item.label,
  value: item.value,
}))

export const TASK_CATEGORY_META_MAP = {
  ai: {
    value: 'ai',
    label: 'Tiến trình AI',
    color: 'primary',
    icon: 'tabler-sparkles',
  },
  'ai_learning': { // eslint-disable-line camelcase
    value: 'ai_learning',
    label: 'AI Tự Học',
    color: 'info',
    icon: 'tabler-brain',
  },
  normal: {
    value: 'normal',
    label: 'Tiến trình thường',
    color: 'secondary',
    icon: 'tabler-cpu',
  },
}

export const TASK_TAB_ITEMS = [
  {
    key: 'ai',
    label: 'Tiến trình AI',
    icon: 'tabler-sparkles',
    emptyText: 'Chưa có tiến trình AI nào trong hôm nay.',
  },
  {
    key: 'ai_learning',
    label: 'AI Tự Học',
    icon: 'tabler-brain',
    emptyText: 'Không có tiến trình AI Tự Học nào đang chạy hoặc cần thử lại.',
  },
  {
    key: 'normal',
    label: 'Tiến trình thường',
    icon: 'tabler-cpu',
    emptyText: 'Chưa có tiến trình thường nào trong hôm nay.',
  },
]

export function isActiveTaskStatus(status) {
  return ACTIVE_TASK_STATUSES.includes(status)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra một tiến trình có được phép bấm Hủy trên UI không.
 * =====================================================================
 * INPUT: task (Object|null). OUTPUT: Boolean. SIDE EFFECT: không.
 * =====================================================================
 */
export function canCancelTask(task) {
  return Boolean(task && isActiveTaskStatus(task.status) && task.ui?.cancellable !== false)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra một tiến trình thất bại có được phép bấm Thử lại không.
 * =====================================================================
 * INPUT: task (Object|null). OUTPUT: Boolean. SIDE EFFECT: không.
 * =====================================================================
 */
export function canRetryTask(task) {
  return Boolean(task && task.status === 'failed' && task.ui?.retryable === true)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Chuẩn hóa đích điều hướng detailRoute (hỗ trợ tên route,
 * đường dẫn tuyệt đối '/...' hoặc object {name, params, query}).
 * =====================================================================
 * INPUT: route (String|Object|null). OUTPUT: String|Object|null. SIDE EFFECT: không.
 * =====================================================================
 */
export function resolveDetailLocation(route) {
  if (!route)
    return null

  if (typeof route === 'object')
    return route

  if (typeof route === 'string')
    return route.startsWith('/') ? route : { name: route }

  return null
}

export function getTaskStatusMeta(status) {
  return TASK_STATUS_META_MAP[status] || {
    value: status || 'unknown',
    label: status || 'Không rõ',
    color: 'secondary',
    icon: 'tabler-info-circle',
  }
}

export function getTaskCategoryMeta(category) {
  return category === 'ai' ? TASK_CATEGORY_META_MAP.ai : TASK_CATEGORY_META_MAP.normal
}

export function formatTaskTime(iso) {
  if (!iso)
    return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime()))
    return iso

  return date.toLocaleString('vi-VN', {
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    day: '2-digit',
    month: '2-digit',
  })
}

export function formatTaskDuration(startIso, endIso) {
  if (!startIso)
    return '—'
  const start = new Date(startIso).getTime()
  const end = endIso ? new Date(endIso).getTime() : Date.now()
  if (Number.isNaN(start) || Number.isNaN(end) || end < start)
    return '—'

  const totalSec = Math.round((end - start) / 1000)
  if (totalSec < 60)
    return `${totalSec}s`

  const minutes = Math.floor(totalSec / 60)
  const seconds = totalSec % 60

  return `${minutes}p ${seconds}s`
}

export function formatTaskJson(obj) {
  if (!obj || (typeof obj === 'object' && Object.keys(obj).length === 0))
    return ''

  try {
    return JSON.stringify(obj, null, 2)
  } catch {
    return String(obj)
  }
}

export const TASK_GAUGE_TICKS = 28

export const TASK_LOG_SORT_OPTIONS = [
  { value: 'latest', label: 'Gần nhất' },
  { value: 'oldest', label: 'Cũ nhất' },
]

export const TASK_STEP_STATUS_META = {
  done: { label: 'Hoàn tất', color: 'success', icon: 'tabler-circle-check' },
  processing: { label: 'Đang xử lý', color: 'primary', icon: 'tabler-loader-2' },
  error: { label: 'Thất bại', color: 'error', icon: 'tabler-alert-circle' },
  warning: { label: 'Hoàn tất 1 phần', color: 'warning', icon: 'tabler-alert-triangle' },
  cancelled: { label: 'Đã hủy', color: 'secondary', icon: 'tabler-ban' },
  pending: { label: 'Chờ xử lý', color: 'secondary', icon: 'tabler-circle-dashed' },
}

/**
 * =====================================================================
 * CHỨC NĂNG: Chuẩn hóa danh sách các bước xử lý của tiến trình.
 * =====================================================================
 * INPUT: task (Object|null) - bản ghi tiến trình từ API TaskCenter.
 * OUTPUT: Array<Object> - danh sách bước có id, title, subtitle, status, time, icon.
 * SIDE EFFECT: không.
 * =====================================================================
 */
export function buildTaskLifecycleSteps(task) {
  if (!task)
    return []

  const customSteps = (Array.isArray(task.steps) && task.steps.length > 0)
    ? task.steps
    : task.meta?.steps

  if (Array.isArray(customSteps) && customSteps.length > 0) {
    return customSteps.map((step, index) => ({
      id: step.id ?? index + 1,
      title: step.title || `Bước ${index + 1}`,
      subtitle: step.subtitle || '',
      status: TASK_STEP_STATUS_META[step.status] ? step.status : 'pending',
      time: step.time || '—',
      icon: step.icon || 'tabler-point',
      children: Array.isArray(step.children)
        ? step.children.map((child, childIdx) => ({
          id: child.id ?? `${index + 1}-${childIdx + 1}`,
          title: child.title || `Nhánh ${childIdx + 1}`,
          value: child.value || child.subtitle || '',
          status: TASK_STEP_STATUS_META[child.status] ? child.status : 'pending',
          time: child.time || '',
        }))
        : [],
    }))
  }

  const status = task.status
  const isQueued = status === 'queued'
  const isRunning = status === 'running'
  const statusMeta = getTaskStatusMeta(status)
  const categoryMeta = getTaskCategoryMeta(task.category)

  let finishStepStatus = 'pending'
  let finishSubtitle = 'Chờ các bước xử lý hoàn tất.'

  if (status === 'completed') {
    finishStepStatus = 'done'
    finishSubtitle = 'Tác vụ đã hoàn tất 100%.'
  } else if (status === 'partial') {
    finishStepStatus = 'warning'
    finishSubtitle = task.error_message || 'Hoàn tất một phần dữ liệu.'
  } else if (status === 'failed') {
    finishStepStatus = 'error'
    finishSubtitle = task.error_message || 'Tác vụ gặp sự cố khi kết thúc.'
  } else if (status === 'cancelled') {
    finishStepStatus = 'cancelled'
    finishSubtitle = 'Tác vụ đã được hủy.'
  }

  const executeChildren = [
    {
      id: 'exec-progress',
      title: 'Tiến độ thực thi',
      value: `${task.progress ?? 0}%`,
      status: isRunning ? 'processing' : (isQueued ? 'pending' : 'done'),
      time: formatTaskTime(task.started_at),
    },
    {
      id: 'exec-message',
      title: 'Cập nhật mới nhất',
      value: task.meta?.last_message || (isQueued ? 'Đang chờ worker nhận việc' : 'Đang xử lý tác vụ'),
      status: isRunning ? 'processing' : (isQueued ? 'pending' : (status === 'failed' ? 'error' : 'done')),
      time: '',
    },
  ]

  if (task.ai_execution) {
    executeChildren.push({
      id: 'exec-ai',
      title: 'AI Agent & Model',
      value: task.ai_execution.usage
        ? `${task.ai_execution.agent_name || task.ai_execution.agent_code || 'Agent'} · ${task.ai_execution.usage.model}`
        : (task.ai_execution.agent_name || task.ai_execution.agent_code || 'AI Agent'),
      status: task.ai_execution.status === 'failed' ? 'error' : (isRunning ? 'processing' : 'done'),
      time: '',
    })
  }

  return [
    {
      id: 'queued',
      title: 'Khởi tạo & đưa vào hàng chờ',
      subtitle: `Module ${task.module || 'Hệ thống'} tiếp nhận yêu cầu.`,
      status: 'done',
      time: formatTaskTime(task.created_at),
      icon: 'tabler-inbox',
      children: [
        {
          id: 'queued-module',
          title: 'Module tiếp nhận',
          value: task.module || 'Hệ thống',
          status: 'done',
          time: formatTaskTime(task.created_at),
        },
        {
          id: 'queued-type',
          title: 'Loại tác vụ',
          value: task.ui?.label || task.task_type || 'Nền',
          status: 'done',
          time: '',
        },
      ],
    },
    {
      id: 'dispatch',
      title: 'Phân loại & điều phối worker',
      subtitle: `${categoryMeta.label} · ${task.ui?.label || task.task_type || 'Nền'}`,
      status: isQueued ? 'processing' : 'done',
      time: formatTaskTime(task.started_at || task.created_at),
      icon: 'tabler-route',
      children: [
        {
          id: 'dispatch-group',
          title: 'Nhóm xử lý',
          value: categoryMeta.label,
          status: isQueued ? 'processing' : 'done',
          time: '',
        },
      ],
    },
    {
      id: 'execute',
      title: 'Thực thi xử lý nền',
      subtitle: task.meta?.last_message || (isQueued ? 'Đang đợi worker tiếp nhận.' : `Đang xử lý (${task.progress ?? 0}%).`),
      status: isRunning ? 'processing' : (isQueued ? 'pending' : (status === 'failed' && !task.completed_at ? 'error' : 'done')),
      time: isRunning ? '' : (task.started_at ? formatTaskTime(task.started_at) : '—'),
      icon: task.ui?.icon || statusMeta.icon || 'tabler-cpu',
      children: executeChildren,
    },
    {
      id: 'finalize',
      title: 'Hoàn tất & lưu kết quả',
      subtitle: finishSubtitle,
      status: finishStepStatus,
      time: task.completed_at ? formatTaskTime(task.completed_at) : '—',
      icon: 'tabler-package',
      children: [
        {
          id: 'finalize-result',
          title: 'Kết quả',
          value: finishSubtitle,
          status: finishStepStatus,
          time: task.completed_at ? formatTaskTime(task.completed_at) : '—',
        },
      ],
    },
  ]
}

/**
 * =====================================================================
 * CHỨC NĂNG: Tạo 4 thẻ thông số tóm tắt (lưới 2x2) từ dữ liệu thật của task.
 * =====================================================================
 * INPUT: task (Object|null).
 * OUTPUT: Array<{label, value, icon, color}>.
 * SIDE EFFECT: không.
 * =====================================================================
 */
export function buildTaskStatCards(task) {
  if (!task)
    return []

  const statusMeta = getTaskStatusMeta(task.status)
  const categoryMeta = getTaskCategoryMeta(task.category)
  const steps = buildTaskLifecycleSteps(task)
  const doneSteps = steps.filter(s => s.status === 'done').length

  return [
    {
      label: 'Trạng thái',
      value: statusMeta.label,
      icon: statusMeta.icon,
      color: statusMeta.color,
    },
    {
      label: 'Bước hoàn tất',
      value: `${doneSteps} / ${steps.length}`,
      icon: 'tabler-checks',
      color: 'success',
    },
    {
      label: 'Phân nhóm',
      value: categoryMeta.label,
      icon: categoryMeta.icon,
      color: categoryMeta.color,
    },
    {
      label: 'Thời lượng',
      value: formatTaskDuration(task.started_at || task.created_at, task.completed_at),
      icon: 'tabler-hourglass',
      color: task.status === 'failed' ? 'error' : 'warning',
    },
  ]
}

/**
 * =====================================================================
 * CHỨC NĂNG: Trích xuất dòng nhật ký hệ thống từ meta.logs hoặc các mốc thời gian.
 * =====================================================================
 * INPUT: task (Object|null).
 * OUTPUT: Array<{message, time, color}> theo thứ tự thời gian tăng dần.
 * SIDE EFFECT: không.
 * =====================================================================
 */
export function buildTaskLogs(task) {
  if (!task)
    return []

  if (Array.isArray(task.meta?.logs) && task.meta.logs.length > 0) {
    return task.meta.logs.map(entry => ({
      message: entry.message || String(entry),
      time: entry.time || '—',
      color: TASK_STATUS_META_MAP[entry.level]?.color || entry.color || 'primary',
    }))
  }

  const logs = []

  if (task.created_at) {
    logs.push({
      message: `Tạo yêu cầu "${task.title || task.task_type}".`,
      time: formatTaskTime(task.created_at),
      color: 'primary',
    })
  }

  if (task.started_at) {
    logs.push({
      message: `Worker module ${task.module || 'Hệ thống'} bắt đầu xử lý.`,
      time: formatTaskTime(task.started_at),
      color: 'info',
    })
  }

  if (task.ai_execution?.usage) {
    logs.push({
      message: `Gọi model ${task.ai_execution.usage.provider}/${task.ai_execution.usage.model}.`,
      time: formatTaskTime(task.started_at || task.created_at),
      color: 'primary',
    })
  }

  if (task.meta?.last_message) {
    logs.push({
      message: task.meta.last_message,
      time: formatTaskTime(task.completed_at || task.started_at || task.created_at),
      color: task.status === 'failed' ? 'error' : 'info',
    })
  }

  if (task.error_message) {
    logs.push({
      message: task.error_message,
      time: formatTaskTime(task.completed_at || task.started_at || task.created_at),
      color: 'error',
    })
  } else if (task.completed_at) {
    logs.push({
      message: `Kết thúc với trạng thái: ${getTaskStatusMeta(task.status).label}.`,
      time: formatTaskTime(task.completed_at),
      color: getTaskStatusMeta(task.status).color,
    })
  }

  return logs
}
