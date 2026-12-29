/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia store quản lý tiến trình trong ngày cho Dialog.
 * =====================================================================
 * - items      : danh sách task trong ngày hôm nay (từ /tasks/active).
 * - dayKey     : ngày hiện tại theo server (Asia/Ho_Chi_Minh), qua ngày mới tự reset.
 * - activeCount: chỉ đếm các task đang queued/running cho badge.
 * - aiTasks / aiLearningTasks / normalTasks: tách riêng 3 tab Tiến trình AI, AI Tự Học và Tiến trình thường.
 * =====================================================================
 */
import { defineStore } from 'pinia'
import { taskCenterApi } from '../services/taskCenterApi'
import { DEFAULT_TASK_POLL_MS, isActiveTaskStatus } from '../utils/taskRunUi'

export const useTaskCenterStore = defineStore('taskCenter', {
  state: () => ({
    items: [],
    dayKey: '',
    unread: 0,
    loading: false,
    preferences: {
      notifyOnComplete: true,
      autoCloseOnDone: false,
    },
    _timer: null,
  }),

  getters: {
    runningCount: state => state.items.filter(i => i.status === 'running').length,
    activeCount: state => state.items.filter(i => isActiveTaskStatus(i.status)).length,
    todayCount: state => state.items.length,
    aiTasks: state => state.items.filter(i => i.category === 'ai'),
    aiLearningTasks: state => state.items.filter(i => i.category === 'ai_learning'),
    aiLearningFailedCount: state => state.items.filter(i => i.category === 'ai_learning' && i.status === 'failed').length,
    normalTasks: state => state.items.filter(i => i.category !== 'ai' && i.category !== 'ai_learning'),
  },

  actions: {
    async refresh() {
      this.loading = true
      try {
        const res = await taskCenterApi.activeTasks()

        this.items = Array.isArray(res?.items) ? res.items : []
        this.dayKey = res?.day_key || ''

        if (this.activeCount > 0) {
          this.ensurePolling(DEFAULT_TASK_POLL_MS)
        }
        else if (!this._keepPolling) {
          this.stopPolling()
        }
      } catch (e) {
        // im lặng — polling nền không nên spam lỗi.
      } finally {
        this.loading = false
      }
    },

    async fetchTaskDetail(id) {
      return taskCenterApi.taskDetail(id)
    },

    syncTaskItem(detail) {
      if (!detail?.id)
        return

      const idx = this.items.findIndex(item => item.id === detail.id)
      if (idx !== -1) {
        const current = this.items[idx]
        const nextItems = [...this.items]

        nextItems[idx] = {
          ...current,
          status: detail.status ?? current.status,
          progress: detail.progress ?? current.progress,
          meta: detail.meta ?? current.meta,
          error_code: detail.error_code ?? current.error_code,
          error_message: detail.error_message ?? current.error_message,
          started_at: detail.started_at ?? current.started_at,
          completed_at: detail.completed_at ?? current.completed_at,
          ui: detail.ui ?? current.ui,
        }
        this.items = nextItems
      }

      if (this.activeCount > 0) {
        this.ensurePolling(DEFAULT_TASK_POLL_MS)
      }
      else if (!this._keepPolling) {
        this.stopPolling()
      }
    },

    async refreshUnread() {
      try {
        const res = await taskCenterApi.unreadCount()

        this.unread = res.count || 0
      } catch (e) {
        // bỏ qua
      }
    },

    ensurePolling(interval = DEFAULT_TASK_POLL_MS) {
      if (this._timer)
        return

      this._timer = setInterval(() => this.refresh(), interval)
    },

    startPolling(interval = DEFAULT_TASK_POLL_MS, keepWhenIdle = true) {
      this.stopPolling()
      this._keepPolling = keepWhenIdle
      this.refresh()
      this._timer = setInterval(() => this.refresh(), interval)
    },

    stopPolling() {
      this._keepPolling = false
      if (this._timer) {
        clearInterval(this._timer)
        this._timer = null
      }
    },

    async cancelTask(id) {
      await taskCenterApi.cancelTask(id)
      await this.refresh()
    },

    async retryTask(id) {
      const res = await taskCenterApi.retryTask(id)

      await this.refresh()
      if (this.activeCount > 0)
        this.startPolling(DEFAULT_TASK_POLL_MS, false)

      return res
    },
  },
})
