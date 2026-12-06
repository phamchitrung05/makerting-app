<!--
  =====================================================================
  CHỨC NĂNG FILE: View chỉnh sửa Writing Profile theo tham số route `:id`.
  =====================================================================

  Tách biệt khỏi luồng tạo mới (`WritingProfileCreate.vue`), đọc `route.params.id`
  từ route `/admin/writing-style/writing-profiles/edit/:id` và nạp giao diện
  biểu mẫu qua `WritingProfileEditor` ở chế độ chỉnh sửa.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - profileId(): Parse và kiểm tra ID số nguyên dương từ `route.params.id`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `route.params.id`.
  - OUTPUT: Render `WritingProfileEditor` với `:profile-id` hoặc thẻ cảnh báo nếu ID không hợp lệ.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import WritingProfileEditor from '../components/WritingProfileEditor.vue'

const route = useRoute()

/*
 * CHỨC NĂNG: Parse ID số hợp lệ của Writing Profile từ route param `:id`.
 * INPUT: route.params.id.
 * OUTPUT: number | null.
 */
const profileId = computed(() => {
  const raw = route.params.id

  return raw && /^\d+$/.test(String(raw)) ? Number(raw) : null
})
</script>

<template>
  <WritingProfileEditor
    v-if="profileId"
    :profile-id="profileId"
  />

  <VCard v-else>
    <VCardText class="text-center py-12">
      <VAvatar
        color="warning"
        variant="tonal"
        size="56"
        rounded
        class="mb-4"
      >
        <VIcon
          icon="tabler-alert-triangle"
          size="28"
        />
      </VAvatar>

      <div class="text-subtitle-1 font-weight-medium mb-2">
        ID Writing Profile không hợp lệ
      </div>
      <div class="text-body-2 text-medium-emphasis mb-6">
        Không thể xác định hồ sơ cần chỉnh sửa từ đường dẫn hiện tại.
      </div>

      <VBtn
        color="primary"
        prepend-icon="tabler-arrow-left"
        :to="{ name: 'admin-writing-style-writing-profiles-list' }"
      >
        Quay lại danh sách
      </VBtn>
    </VCardText>
  </VCard>
</template>
