<script setup>
const shortcuts = [
  {
    icon: 'tabler-messages',
    title: 'Inbox Chat',
    subtitle: 'Trò chuyện đa kênh',
    to: { name: 'admin-omni-inbox-chat' },
  },
  {
    icon: 'tabler-plug-connected',
    title: 'Kênh kết nối',
    subtitle: 'Facebook / Zalo OA',
    to: { name: 'admin-omni-inbox-channels' },
  },
  {
    icon: 'tabler-robot',
    title: 'AI Agents',
    subtitle: 'Trợ lý & Kỹ năng',
    to: { name: 'admin-ai-agent-studio-agents-list' },
  },
  {
    icon: 'tabler-article',
    title: 'Bài viết Blog',
    subtitle: 'Quản lý nội dung',
    to: { name: 'admin-blog-posts' },
  },
  {
    icon: 'tabler-photo',
    title: 'Thư viện Media',
    subtitle: 'Ảnh & Tài nguyên',
    to: { name: 'admin-media' },
  },
  {
    icon: 'tabler-settings',
    title: 'Cài đặt',
    subtitle: 'Cấu hình hệ thống',
    to: { name: 'admin-settings-general' },
  },
]
</script>

<template>
  <Shortcuts :shortcuts="shortcuts" />
</template>
