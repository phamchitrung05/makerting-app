<script setup>
import { $api } from '@/utils/api'

const router = useRouter()
const notifications = ref([])

const loadAlerts = async () => {
  const token = useCookie('accessToken').value
  if (!token)
    return

  try {
    const res = await $api('/v1/admin/task-center/alerts', {
      params: { per_page: 10 },
    })

    const rows = Array.isArray(res?.items) ? res.items : (Array.isArray(res?.data) ? res.data : [])

    notifications.value = rows.map(item => ({
      id: item.id,
      icon: item.severity === 'critical' || item.severity === 'error' ? 'tabler-alert-triangle' : 'tabler-bell',
      color: item.severity === 'critical' || item.severity === 'error' ? 'error' : 'primary',
      title: item.title || 'Thông báo hệ thống',
      subtitle: item.message || '',
      time: item.created_at ? new Date(item.created_at).toLocaleString('vi-VN') : '',
      isSeen: Boolean(item.read_at),
    }))
  } catch {
    notifications.value = []
  }
}

const removeNotification = notificationId => {
  notifications.value = notifications.value.filter(item => item.id !== notificationId)
}

const markRead = async notificationIds => {
  for (const id of notificationIds) {
    const target = notifications.value.find(item => item.id === id)
    if (target)
      target.isSeen = true

    try {
      await $api(`/v1/admin/task-center/alerts/${id}/read`, { method: 'POST' })
    } catch {
      // Bỏ qua nếu không đủ quyền cập nhật cảnh báo.
    }
  }
}

const markUnRead = notificationIds => {
  notifications.value.forEach(item => {
    if (notificationIds.includes(item.id))
      item.isSeen = false
  })
}

const handleNotificationClick = async notification => {
  if (!notification.isSeen)
    await markRead([notification.id])

  router.push({ name: 'admin-task-center-alerts' })
}

onMounted(loadAlerts)
</script>

<template>
  <Notifications
    :notifications="notifications"
    @remove="removeNotification"
    @read="markRead"
    @unread="markUnRead"
    @click:notification="handleNotificationClick"
  />
</template>
