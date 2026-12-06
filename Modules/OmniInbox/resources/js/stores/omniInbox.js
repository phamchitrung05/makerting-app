/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state Kênh kết nối & Hội thoại Live Chat.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref } from 'vue'
import { omniInboxApi } from '../services/omniInboxApi'

export const useOmniInboxStore = defineStore('omniInbox', () => {
  const options = ref(null)
  const channels = ref([])
  const channelsLoading = ref(false)
  const channelSaving = ref(false)

  const conversations = ref([])

  const conversationsMeta = ref({
    current_page: 1,
    last_page: 1,
    per_page: 25,
    total: 0,
  })

  const conversationStats = ref({
    unread_total: 0,
    attention_total: 0,
  })

  const conversationsLoading = ref(false)
  const activeConversation = ref(null)
  const activeLoading = ref(false)
  const sending = ref(false)
  const aiGenerating = ref(false)

  async function fetchOptions(force = false) {
    if (options.value && !force)
      return options.value

    options.value = await omniInboxApi.options()

    return options.value
  }

  async function fetchChannels(params = {}, opts = {}) {
    channelsLoading.value = true
    try {
      const data = await omniInboxApi.listChannels(params, opts)

      channels.value = Array.isArray(data?.items) ? data.items : []

      return channels.value
    } finally {
      channelsLoading.value = false
    }
  }

  async function createChannel(payload) {
    channelSaving.value = true
    try {
      const created = await omniInboxApi.createChannel(payload)
      if (created?.id)
        channels.value = [created, ...channels.value.filter(c => c.id !== created.id)]

      return created
    } finally {
      channelSaving.value = false
    }
  }

  async function updateChannel(id, payload) {
    channelSaving.value = true
    try {
      const updated = await omniInboxApi.updateChannel(id, payload)
      if (updated?.id) {
        const idx = channels.value.findIndex(c => c.id === updated.id)
        if (idx !== -1)
          channels.value.splice(idx, 1, updated)
      }

      return updated
    } finally {
      channelSaving.value = false
    }
  }

  async function deleteChannel(id) {
    await omniInboxApi.deleteChannel(id)
    channels.value = channels.value.filter(c => c.id !== Number(id))
  }

  async function testChannel(id) {
    const res = await omniInboxApi.testChannel(id)
    if (res?.channel?.id) {
      const idx = channels.value.findIndex(c => c.id === res.channel.id)
      if (idx !== -1)
        channels.value.splice(idx, 1, res.channel)
    }

    return res
  }

  async function fetchConversations(params = {}, opts = {}) {
    if (!opts.silent)
      conversationsLoading.value = true
    try {
      const data = await omniInboxApi.listConversations(params, { signal: opts.signal })

      conversations.value = Array.isArray(data?.items) ? data.items : []
      if (data?.meta)
        conversationsMeta.value = data.meta
      if (data?.stats)
        conversationStats.value = data.stats

      return conversations.value
    } finally {
      if (!opts.silent)
        conversationsLoading.value = false
    }
  }

  async function fetchConversation(id, opts = {}) {
    if (!opts.silent)
      activeLoading.value = true
    try {
      const detail = await omniInboxApi.showConversation(id, { signal: opts.signal })

      activeConversation.value = detail
      if (detail?.id) {
        const idx = conversations.value.findIndex(c => c.id === detail.id)
        if (idx !== -1)
          conversations.value.splice(idx, 1, { ...conversations.value[idx], ...detail })
      }

      return detail
    } finally {
      if (!opts.silent)
        activeLoading.value = false
    }
  }

  async function updateConversation(id, payload) {
    const updated = await omniInboxApi.updateConversation(id, payload)
    if (activeConversation.value?.id === id)
      activeConversation.value = updated
    if (updated?.id) {
      const idx = conversations.value.findIndex(c => c.id === updated.id)
      if (idx !== -1)
        conversations.value.splice(idx, 1, { ...conversations.value[idx], ...updated })
    }

    return updated
  }

  async function sendMessage(conversationId, payload) {
    sending.value = true
    try {
      const msg = await omniInboxApi.sendMessage(conversationId, payload)
      if (activeConversation.value?.id === conversationId) {
        const currentMsgs = Array.isArray(activeConversation.value.messages)
          ? activeConversation.value.messages
          : []

        activeConversation.value = {
          ...activeConversation.value,
          unread_count: 0,
          last_message_preview: msg?.content || '[Đã gửi hình ảnh]',
          last_message_at: msg?.sent_at || new Date().toISOString(),
          messages: [...currentMsgs, msg],
        }
      }

      return msg
    } finally {
      sending.value = false
    }
  }

  async function retryMessage(conversationId, messageId) {
    const msg = await omniInboxApi.retryMessage(conversationId, messageId)
    if (activeConversation.value?.id === conversationId && Array.isArray(activeConversation.value.messages)) {
      const idx = activeConversation.value.messages.findIndex(m => m.id === messageId)
      if (idx !== -1)
        activeConversation.value.messages.splice(idx, 1, msg)
    }

    return msg
  }

  function syncUpdatedConversation(updated) {
    if (!updated?.id)
      return

    if (activeConversation.value?.id === updated.id)
      activeConversation.value = updated

    const idx = conversations.value.findIndex(c => c.id === updated.id)
    if (idx !== -1)
      conversations.value.splice(idx, 1, { ...conversations.value[idx], ...updated })
  }

  async function generateAiDraft(conversationId) {
    aiGenerating.value = true
    try {
      const res = await omniInboxApi.generateAiDraft(conversationId)
      if (res?.conversation)
        syncUpdatedConversation(res.conversation)

      return res
    } finally {
      aiGenerating.value = false
    }
  }

  async function approveAiDraft(conversationId, content = null) {
    sending.value = true
    try {
      const res = await omniInboxApi.approveAiDraft(conversationId, content)
      if (res?.conversation)
        syncUpdatedConversation(res.conversation)

      return res
    } finally {
      sending.value = false
    }
  }

  async function discardAiDraft(conversationId) {
    const updated = await omniInboxApi.discardAiDraft(conversationId)
    syncUpdatedConversation(updated)

    return updated
  }

  return {
    options,
    channels,
    channelsLoading,
    channelSaving,
    conversations,
    conversationsMeta,
    conversationStats,
    conversationsLoading,
    activeConversation,
    activeLoading,
    sending,
    aiGenerating,
    fetchOptions,
    fetchChannels,
    createChannel,
    updateChannel,
    deleteChannel,
    testChannel,
    fetchConversations,
    fetchConversation,
    updateConversation,
    sendMessage,
    retryMessage,
    generateAiDraft,
    approveAiDraft,
    discardAiDraft,
  }
})
