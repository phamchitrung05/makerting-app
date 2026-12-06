/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi REST API module OmniInbox.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/omni-inbox'

export const omniInboxApi = {
  options() {
    return $api(`${BASE}/options`)
  },

  listChannels(params = {}, opts = {}) {
    return $api(`${BASE}/channels`, {
      params,
      signal: opts.signal,
    })
  },

  createChannel(payload) {
    return $api(`${BASE}/channels`, {
      method: 'POST',
      body: payload,
    })
  },

  updateChannel(id, payload) {
    return $api(`${BASE}/channels/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  deleteChannel(id) {
    return $api(`${BASE}/channels/${id}`, {
      method: 'DELETE',
    })
  },

  testChannel(id) {
    return $api(`${BASE}/channels/${id}/test`, {
      method: 'POST',
    })
  },

  listConversations(params = {}, opts = {}) {
    return $api(`${BASE}/conversations`, {
      params,
      signal: opts.signal,
    })
  },

  showConversation(id, opts = {}) {
    return $api(`${BASE}/conversations/${id}`, {
      signal: opts.signal,
    })
  },

  updateConversation(id, payload) {
    return $api(`${BASE}/conversations/${id}`, {
      method: 'PATCH',
      body: payload,
    })
  },

  sendMessage(conversationId, payload) {
    return $api(`${BASE}/conversations/${conversationId}/messages`, {
      method: 'POST',
      body: payload,
    })
  },

  retryMessage(conversationId, messageId) {
    return $api(`${BASE}/conversations/${conversationId}/messages/${messageId}/retry`, {
      method: 'POST',
    })
  },

  generateAiDraft(conversationId) {
    return $api(`${BASE}/conversations/${conversationId}/ai-draft/generate`, {
      method: 'POST',
    })
  },

  approveAiDraft(conversationId, content = null) {
    return $api(`${BASE}/conversations/${conversationId}/ai-draft/approve`, {
      method: 'POST',
      body: content !== null ? { content } : {},
    })
  },

  discardAiDraft(conversationId) {
    return $api(`${BASE}/conversations/${conversationId}/ai-draft`, {
      method: 'DELETE',
    })
  },
}
