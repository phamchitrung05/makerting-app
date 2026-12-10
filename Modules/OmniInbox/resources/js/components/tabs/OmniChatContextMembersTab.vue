<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Thành viên" bên trong cột ngữ cảnh
  `OmniChatContextSidebar.vue` khi hội thoại là Group Chat (`thread_type === 'group'`).
  =====================================================================

  Hiển thị danh sách đầy đủ các thành viên trong nhóm chat kèm avatar,
  tên hiển thị, UID Zalo (bấm copy nhanh) và vai trò (`Trợ lý AI`,
  `Chủ shop`, `Trưởng nhóm`, `Phó nhóm`, `Khách hàng`), có nút Làm mới.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `groupMembers` ({ group, members, total, source }), `loading`.
  - OUTPUT: Emit `refresh`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, nextTick, ref } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'

const props = defineProps({
  groupMembers: {
    type: Object,
    default: () => ({ group: null, members: [], total: 0, source: 'idle' }),
  },
  loading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['refresh'])

const membersScrollRef = ref(null)
const copiedUid = ref('')

const members = computed(() => (
  Array.isArray(props.groupMembers?.members) ? props.groupMembers.members : []
))

const totalMembers = computed(() => (
  Number(props.groupMembers?.total ?? props.groupMembers?.group?.total_member ?? members.value.length)
))

function resolveRoleChip(member) {
  if (member?.is_assistant)
    return { label: 'Trợ lý AI', color: 'success', icon: 'tabler-robot' }

  if (member?.is_owner)
    return { label: 'Chủ shop', color: 'primary', icon: 'tabler-crown' }

  if (member?.group_role === 'creator')
    return { label: 'Trưởng nhóm', color: 'warning', icon: 'tabler-shield-check' }

  if (member?.group_role === 'admin')
    return { label: 'Phó nhóm', color: 'info', icon: 'tabler-shield' }

  return { label: 'Khách hàng', color: 'secondary', icon: 'tabler-user' }
}

async function copyUid(uid) {
  if (!uid || typeof navigator === 'undefined' || !navigator.clipboard)
    return

  try {
    await navigator.clipboard.writeText(String(uid))
    copiedUid.value = String(uid)
    window.setTimeout(() => {
      if (copiedUid.value === String(uid))
        copiedUid.value = ''
    }, 1500)
  } catch {
    // Bỏ qua nếu trình duyệt chặn clipboard
  }
}

async function updateScroll() {
  await nextTick()
  membersScrollRef.value?.ps?.update()
}

defineExpose({ updateScroll })
</script>

<template>
  <div class="omni-members-tab-root d-flex flex-column">
    <div class="px-4 py-3 border-b flex-shrink-0 d-flex align-center justify-space-between gap-2">
      <div class="d-flex align-center gap-2 min-w-0">
        <VIcon
          icon="tabler-users-group"
          size="18"
          color="primary"
        />
        <span class="text-subtitle-2 font-weight-semibold text-truncate">
          Thành viên nhóm ({{ totalMembers }})
        </span>
        <VChip
          v-if="groupMembers?.source === 'history_fallback'"
          size="x-small"
          color="warning"
          variant="tonal"
          label
        >
          Từ lịch sử chat
        </VChip>
      </div>

      <IconBtn
        size="small"
        color="secondary"
        aria-label="Làm mới danh sách thành viên"
        :loading="loading"
        @click="emit('refresh')"
      >
        <VIcon
          icon="tabler-refresh"
          size="18"
        />
      </IconBtn>
    </div>

    <PerfectScrollbar
      ref="membersScrollRef"
      :options="{ wheelPropagation: false, suppressScrollX: true }"
      class="omni-chat-scroll-full pa-4"
    >
      <div
        v-if="loading && !members.length"
        class="d-flex flex-column align-center justify-center py-10"
      >
        <VProgressCircular
          indeterminate
          color="primary"
        />
        <div class="text-body-2 text-medium-emphasis mt-3">
          Đang tải danh sách thành viên nhóm...
        </div>
      </div>

      <div
        v-else-if="!members.length"
        class="d-flex flex-column align-center justify-center text-center py-10 px-4"
      >
        <VAvatar
          size="48"
          color="secondary"
          variant="tonal"
          class="mb-3"
        >
          <VIcon
            icon="tabler-users-group"
            size="24"
          />
        </VAvatar>
        <div class="text-body-1 font-weight-medium mb-1">
          Chưa lấy được thành viên nhóm
        </div>
        <div class="text-body-2 text-medium-emphasis mb-4">
          Nhấn Làm mới để đồng bộ trực tiếp từ phiên Zalo Cá nhân.
        </div>
        <VBtn
          size="small"
          variant="tonal"
          prepend-icon="tabler-refresh"
          @click="emit('refresh')"
        >
          Tải lại
        </VBtn>
      </div>

      <div
        v-else
        class="d-flex flex-column gap-2"
      >
        <VCard
          v-for="member in members"
          :key="member.uid"
          flat
          border
          class="pa-3"
        >
          <div class="d-flex align-center gap-3">
            <VAvatar
              size="40"
              color="primary"
              variant="tonal"
              class="border flex-shrink-0"
            >
              <VImg
                v-if="member.avatar_url"
                :src="member.avatar_url"
                :alt="member.display_name"
                cover
              />
              <VIcon
                v-else
                icon="tabler-user"
                size="20"
              />
            </VAvatar>

            <div class="flex-grow-1 min-w-0">
              <div class="d-flex align-center justify-space-between gap-2">
                <span class="text-body-2 font-weight-semibold text-high-emphasis text-truncate">
                  {{ member.display_name }}
                </span>
                <VChip
                  size="x-small"
                  :color="resolveRoleChip(member).color"
                  variant="tonal"
                  label
                  :prepend-icon="resolveRoleChip(member).icon"
                  class="flex-shrink-0"
                >
                  {{ resolveRoleChip(member).label }}
                </VChip>
              </div>

              <div class="d-flex align-center gap-1 mt-1">
                <span class="text-caption text-medium-emphasis font-monospace text-truncate">
                  UID: {{ member.uid }}
                </span>
                <IconBtn
                  size="x-small"
                  variant="text"
                  :color="copiedUid === String(member.uid) ? 'success' : 'secondary'"
                  aria-label="Sao chép Zalo UID"
                  @click="copyUid(member.uid)"
                >
                  <VIcon
                    :icon="copiedUid === String(member.uid) ? 'tabler-check' : 'tabler-copy'"
                    size="14"
                  />
                </IconBtn>
              </div>
            </div>
          </div>
        </VCard>
      </div>
    </PerfectScrollbar>
  </div>
</template>

<style scoped>
.omni-members-tab-root {
  flex: 1 1 0%;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
