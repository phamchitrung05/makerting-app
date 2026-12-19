<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại cấu hình tham số chi tiết cho từng cờ chính
  sách OmniInbox (`OmniInboxFlagConfigDialog.vue`).
  =====================================================================

  Tuân thủ chuẩn Dialog 3 vùng `AppDialogLayout` (`VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` §4):
  - `scrollable` trên `VDialog` (header & footer cố định, chỉ body cuộn).
  - Liên kết `<VForm :id="formId">` với nút `<VBtn type="submit" :form="formId">` ở `#footer`.
  - Dọn draft tại `@after-leave` để không giật trống khi đóng dialog.
  - Dùng `<VCardActions class="justify-end">` trong `#footer` và `App*` form wrappers.

  Hỗ trợ cấu hình tham số phụ cho:
  - `rolling_summary_enabled`: `rolling_summary_recent_window`, `rolling_summary_batch_size`.
  - `reply_quote_enabled`    : `reply_quote_mode`, `reply_quote_instructions`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - watch(() => [isOpen.value, props.flagKey]): nạp giá trị hiện tại từ `props.values`.
  - requestClose()      : đóng dialog.
  - resetAfterLeave()   : reset draft sau khi animation đóng kết thúc.
  - seedSampleReplyQuote(): nạp nhanh hướng dẫn mẫu cho Reply Quote.
  - handleApply()       : validate VForm rồi emit `apply` (chưa gọi API; lưu chung ở nút Lưu cài đặt).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : v-model (Boolean), props `flagKey` (String), `values` (Object), `errors` (Object).
  - OUTPUT: emit `apply(patch)` chứa các trường tham số vừa cập nhật.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import {
  REPLY_QUOTE_MODE_ITEMS,
  SAMPLE_REPLY_QUOTE_INSTRUCTIONS,
} from '../../data/omniInboxFlagsStaticData'

const props = defineProps({
  flagKey: {
    type: String,
    default: '',
  },
  values: {
    type: Object,
    default: () => ({}),
  },
  errors: {
    type: Object,
    default: () => ({}),
  },
})

const emit = defineEmits(['apply'])

const isOpen = defineModel({ type: Boolean, default: false })

defineOptions({ name: 'OmniInboxFlagConfigDialog' })

const formId = useId()
const formRef = ref(null)

const replyQuoteModeItems = REPLY_QUOTE_MODE_ITEMS

function blankDraft() {
  return {
    rolling_summary_recent_window: 25,
    rolling_summary_batch_size: 15,
    reply_quote_mode: 'multi_topic',
    reply_quote_instructions: '',
  }
}

const draft = reactive(blankDraft())

const recentWindowRules = [
  v => (v !== '' && v !== null && Number.isFinite(Number(v))) || 'Nhập số tin nhắn hợp lệ',
  v => (Number(v) >= 10 && Number(v) <= 60) || 'Giá trị từ 10 đến 60 tin',
]

const batchSizeRules = [
  v => (v !== '' && v !== null && Number.isFinite(Number(v))) || 'Nhập số tin nhắn hợp lệ',
  v => (Number(v) >= 5 && Number(v) <= 50) || 'Giá trị từ 5 đến 50 tin',
]

const replyQuoteInstructionsRules = [
  v => String(v || '').length <= 2000 || 'Tối đa 2000 ký tự',
]

const dialogMeta = computed(() => {
  if (props.flagKey === 'rolling_summary_enabled') {
    return {
      title: 'Cấu hình Tóm tắt cuốn chiếu (Rolling Summary)',
      subtitle: 'Điều chỉnh số tin giữ nguyên văn và ngưỡng gom lô nén chạy nền.',
    }
  }

  if (props.flagKey === 'reply_quote_enabled') {
    return {
      title: 'Cấu hình Trích dẫn tin gốc (Reply Quote)',
      subtitle: 'Quy định phạm vi và lời chỉ dẫn cho AI khi trích dẫn tin nhắn khách.',
    }
  }

  return {
    title: 'Cấu hình cờ OmniInbox',
    subtitle: 'Điều chỉnh tham số đi kèm cờ chính sách.',
  }
})

watch(
  () => [isOpen.value, props.flagKey],
  ([open]) => {
    if (!open)
      return

    draft.rolling_summary_recent_window = Number(props.values.rolling_summary_recent_window ?? 25)
    draft.rolling_summary_batch_size = Number(props.values.rolling_summary_batch_size ?? 15)
    draft.reply_quote_mode = props.values.reply_quote_mode || 'multi_topic'
    draft.reply_quote_instructions = props.values.reply_quote_instructions || ''
  },
  { immediate: true },
)

/**
 * CHỨC NĂNG: Đóng hộp thoại cấu hình cờ.
 * INPUT: không. OUTPUT: void.
 */
function requestClose() {
  isOpen.value = false
}

/**
 * CHỨC NĂNG: Reset bản nháp và trạng thái validation sau khi animation đóng kết thúc.
 * INPUT: không. OUTPUT: void.
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  Object.assign(draft, blankDraft())
  formRef.value?.resetValidation?.()
}

/**
 * CHỨC NĂNG: Điền nhanh hướng dẫn mẫu chuẩn cho Reply Quote.
 * INPUT: không. OUTPUT: void.
 */
function seedSampleReplyQuote() {
  draft.reply_quote_instructions = SAMPLE_REPLY_QUOTE_INSTRUCTIONS
}

/**
 * CHỨC NĂNG: Kiểm tra validation của form rồi emit patch cập nhật vào `form` chung.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleApply() {
  const validation = await formRef.value?.validate?.()
  if (validation && validation.valid === false)
    return

  if (props.flagKey === 'rolling_summary_enabled') {
    emit('apply', {
      rolling_summary_recent_window: Math.min(60, Math.max(10, Number(draft.rolling_summary_recent_window) || 25)),
      rolling_summary_batch_size: Math.min(50, Math.max(5, Number(draft.rolling_summary_batch_size) || 15)),
    })
  } else if (props.flagKey === 'reply_quote_enabled') {
    emit('apply', {
      reply_quote_mode: draft.reply_quote_mode || 'multi_topic',
      reply_quote_instructions: draft.reply_quote_instructions || null,
    })
  }

  isOpen.value = false
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="680"
    scrollable
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :title="dialogMeta.title"
      :subtitle="dialogMeta.subtitle"
      close-label="Đóng cấu hình cờ"
      @close="requestClose"
    >
      <VCardText>
        <VForm
          :id="formId"
          ref="formRef"
          @submit.prevent="handleApply"
        >
          <VRow v-if="props.flagKey === 'rolling_summary_enabled'">
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model.number="draft.rolling_summary_recent_window"
                label="Cửa sổ tin nhắn tươi giữ nguyên văn"
                type="number"
                min="10"
                max="60"
                :rules="recentWindowRules"
                :error-messages="props.errors.rolling_summary_recent_window"
                hint="10–60 tin gần nhất luôn giữ nguyên văn (mặc định 25 tin)."
                persistent-hint
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model.number="draft.rolling_summary_batch_size"
                label="Kích thước mỗi lô nén (tin)"
                type="number"
                min="5"
                max="50"
                :rules="batchSizeRules"
                :error-messages="props.errors.rolling_summary_batch_size"
                hint="5–50 tin trôi ra ngoài cửa sổ mới kích hoạt nén 1 lần (mặc định 15 tin)."
                persistent-hint
              />
            </VCol>
          </VRow>

          <VRow v-else-if="props.flagKey === 'reply_quote_enabled'">
            <VCol cols="12">
              <AppSelect
                v-model="draft.reply_quote_mode"
                label="Phạm vi áp dụng Reply Quote"
                :items="replyQuoteModeItems"
                item-title="title"
                item-value="value"
                :error-messages="props.errors.reply_quote_mode"
                hint="Tầng Ai/Rules/ReplyQuoteRule tự lọc theo loại hội thoại 1-1 hay Nhóm."
                persistent-hint
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="draft.reply_quote_instructions"
                label="Lời chỉ dẫn chi tiết cho AI khi dùng Reply Quote"
                placeholder="Ví dụ: Chỉ dùng Reply Quote khi khách hỏi nhiều ý liên tiếp hoặc trong nhóm đông người; không quote dư thừa khi chat 1-1 liền mạch..."
                rows="4"
                auto-grow
                counter="2000"
                :rules="replyQuoteInstructionsRules"
                :error-messages="props.errors.reply_quote_instructions"
                hint="Nội dung này được biên dịch vào khối quy tắc box chat trước khi gửi cho AI Agent."
                persistent-hint
              />

              <div
                v-if="!draft.reply_quote_instructions"
                class="mt-2"
              >
                <VBtn
                  size="small"
                  variant="tonal"
                  color="secondary"
                  prepend-icon="tabler-sparkles"
                  @click="seedSampleReplyQuote"
                >
                  Nạp chỉ dẫn mẫu
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            variant="flat"
            color="primary"
          >
            Áp dụng
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
