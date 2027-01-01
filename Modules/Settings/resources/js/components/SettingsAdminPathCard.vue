<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ đổi đường dẫn trang quản trị trong tab Thông tin chung.
  =====================================================================
  CÁC HÀM/METHOD TRONG FILE:
  - normalized: tên đã bỏ khoảng trắng, dấu `/` và chữ hoa.
  - changed, newUrl: có đổi hay không và địa chỉ sẽ dùng.
  - confirmChange(): hỏi xác nhận trước khi lưu, trả Promise cho tab cha.
  - close(), copyUrl(), goToNewPath(): đóng hộp hỏi, chép địa chỉ và mở trang ở địa chỉ mới.
  INPUT/OUTPUT CỦA CLASS (tổng thể):
  - INPUT: modelValue, errorMessage, disabled, loading.
  - OUTPUT: update:modelValue; expose changed, confirmChange, goToNewPath.
  =====================================================================
-->
<script setup>
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { currentAdminPath, INTERNAL_ADMIN_PATH, replaceAdminPrefix } from '@/plugins/1.router/adminPath'

const props = defineProps({
  modelValue: { type: String, default: '' },
  errorMessage: { type: String, default: '' },
  disabled: Boolean,
  loading: Boolean,
})

const emit = defineEmits(['update:modelValue'])

const route = useRoute()
const { origin, host } = window.location
const active = currentAdminPath()
const dialog = ref(false)
const copied = ref(false)
let answer = null

const normalized = computed(() => props.modelValue.trim().toLowerCase().replace(/\s+/g, '-').replace(/^\/+|\/+$/g, ''))
const changed = computed(() => normalized.value !== active)
const newUrl = computed(() => `${origin}/${normalized.value}`)

/* CHỨC NĂNG: Mở hộp xác nhận. INPUT: không. OUTPUT: Promise<boolean>, true khi đồng ý đổi. */
function confirmChange() {
  emit('update:modelValue', normalized.value)
  copied.value = false
  dialog.value = true

  return new Promise(resolve => {
    answer = resolve
  })
}

/* CHỨC NĂNG: Đóng hộp hỏi và trả lời cho tab cha đúng một lần. INPUT: boolean. OUTPUT: không. */
function close(accepted) {
  dialog.value = false
  answer?.(accepted)
  answer = null
}

/* CHỨC NĂNG: Chép địa chỉ mới. SIDE EFFECT: ghi clipboard; trình duyệt chặn thì người dùng tự bôi chép. */
async function copyUrl() {
  try {
    await navigator.clipboard.writeText(newUrl.value)
    copied.value = true
  }
  catch {
    copied.value = false
  }
}

/* CHỨC NĂNG: Tải lại trang hiện tại ở địa chỉ mới sau khi lưu. SIDE EFFECT: rời trang, không giữ địa chỉ cũ. */
function goToNewPath() {
  window.location.replace(replaceAdminPrefix(route.fullPath, INTERNAL_ADMIN_PATH, normalized.value))
}

defineExpose({ changed, confirmChange, goToNewPath })
</script>

<template>
  <VCard
    title="Đường dẫn quản trị"
    subtitle="Phần sau tên miền để mở trang quản trị."
    :loading="loading"
  >
    <VCardText>
      <VRow>
        <VCol
          cols="12"
          md="6"
        >
          <AppTextField
            :model-value="modelValue"
            label="Đường dẫn"
            placeholder="admin"
            maxlength="40"
            autocomplete="off"
            spellcheck="false"
            :prefix="`${host}/`"
            :disabled="disabled"
            :error-messages="errorMessage"
            @update:model-value="emit('update:modelValue', $event ?? '')"
          />
        </VCol>
      </VRow>
      <div class="text-body-2 text-medium-emphasis mt-2">
        Dùng chữ thường không dấu, số và dấu gạch ngang, ví dụ <strong>quan-ly-xuong</strong>. Sau khi đổi, địa chỉ cũ báo không tìm thấy trang.
      </div>
    </VCardText>
  </VCard>

  <VDialog
    :model-value="dialog"
    max-width="560"
    scrollable
    @update:model-value="!$event && close(false)"
  >
    <AppDialogLayout
      title="Đổi đường dẫn quản trị?"
      @close="close(false)"
    >
      <VCardText class="d-flex flex-column gap-4">
        <div>
          <div class="text-body-2 text-medium-emphasis mb-1">
            Địa chỉ mới
          </div>
          <div class="d-flex align-center flex-wrap gap-2">
            <strong class="text-body-1 text-break">{{ newUrl }}</strong>
            <VBtn
              size="small"
              variant="tonal"
              :prepend-icon="copied ? 'tabler-check' : 'tabler-copy'"
              @click="copyUrl"
            >
              {{ copied ? 'Đã chép' : 'Chép' }}
            </VBtn>
          </div>
        </div>
        <div class="text-body-1">
          Hãy lưu lại địa chỉ này và báo cho nhân viên. Địa chỉ <strong>{{ origin }}/{{ active }}</strong> sẽ ngừng hoạt động ngay, kể cả dấu trang đã lưu.
        </div>
        <div class="text-body-2 text-medium-emphasis">
          Nếu quên, người quản lý máy chủ chạy lệnh <code>php artisan settings:admin-path</code> để xem lại.
        </div>
      </VCardText>
      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="close(false)"
          >
            Hủy
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            @click="close(true)"
          >
            Lưu và đổi đường dẫn
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
