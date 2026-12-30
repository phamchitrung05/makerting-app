<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Nạp Mẫu Thiết Kế Khách Đã Chốt vào Kho Chất
  liệu & Nuôi xương sống Visual Styles nội bộ (`VisualApprovedOrderIngestDialog`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { reactive, ref, shallowRef } from 'vue'
import MediaPickerDialog from '@modules/Media/resources/js/components/dialogs/MediaPickerDialog.vue'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { visualIngredientApi } from '../../services/visualIngredientApi'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'ingested'])

const snackbar = useSnackbar()
const taskCenterStore = useTaskCenterStore()
const mediaPickerRef = ref(null)
const submitting = shallowRef(false)
const lastResult = ref(null)

const form = reactive({
  media_asset_id: null,
  media_preview: '',
  media_title: '',
  order_id: '',
  title: '',
  design_type: 'print_label',
  analyze_sync: true,
  auto_create_draft_style: false,
  auto_attach_matched_style: true,
  draft_style_name: '',
})

const designTypeItems = [
  { title: 'Tem nhãn 2D (print_label)', value: 'print_label' },
  { title: 'Logo / Biểu tượng (logo)', value: 'logo' },
  { title: 'In lụa ly (cup_screen_print)', value: 'cup_screen_print' },
  { title: 'Minh họa / Tạo hình (illustration)', value: 'illustration' },
  { title: 'Bao bì / Menu (packaging_menu)', value: 'packaging_menu' },
]

function pickDesignFile() {
  mediaPickerRef.value?.open?.()
}

function onMediaSelected(selected) {
  const asset = Array.isArray(selected) ? selected[0] : selected
  if (!asset?.id)
    return

  form.media_asset_id = Number(asset.id)
  form.media_preview = asset.url || asset.thumb_url || ''
  form.media_title = asset.title || `Media #${asset.id}`
  if (!form.title)
    form.title = asset.title || ''
}

async function handleSubmit() {
  if (!form.media_asset_id) {
    snackbar.warning('Hãy chọn file thiết kế 2D khách đã chốt từ thư viện Media.')

    return
  }

  submitting.value = true
  lastResult.value = null
  try {
    const res = await visualIngredientApi.ingestApprovedOrder({
      media_asset_id: form.media_asset_id,
      order_id: form.order_id ? Number(form.order_id) : null,
      title: form.title.trim() || null,
      design_type: form.design_type,
      analyze_sync: form.analyze_sync,
      auto_create_draft_style: form.auto_create_draft_style,
      auto_attach_matched_style: form.auto_attach_matched_style,
      draft_style_name: form.draft_style_name.trim() || null,
    })

    lastResult.value = res
    if (res?.status === 'duplicate_skipped') {
      snackbar.warning(`Mẫu này trùng/gần trùng với mẫu #${res.duplicate_of_id} đã có trong kho (đã tự chặn nạp lặp).`)
    }
    else {
      if (res?.task_run_id)
        taskCenterStore.startPolling(4000, false)
      snackbar.success('Đã nạp mẫu khách chốt an toàn (khóa riêng tư & gột sạch thương hiệu khách cũ).')
      emit('ingested', res)
    }
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e) || 'Không thể nạp mẫu thiết kế đã chốt.')
  }
  finally {
    submitting.value = false
  }
}

function closeDialog() {
  lastResult.value = null
  emit('update:modelValue', false)
}
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="640"
    :persistent="submitting"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <AppDialogLayout
      title="Nạp Mẫu Thiết Kế Khách Đã Chốt (Nuôi Visual Styles)"
      :close-disabled="submitting"
      @close="closeDialog"
    >
      <VCardText class="d-flex flex-column gap-4">
        <VAlert
          type="info"
          variant="tonal"
          density="compact"
        >
          Hệ thống tự động khóa <code>allow_image_gen_ref = false</code>, lọc trùng <code>pHash</code> và gột sạch 100% tên quán, logo, SĐT khách cũ qua <code>content_exclusions</code>.
        </VAlert>

        <div class="d-flex align-center justify-space-between gap-3 pa-3 rounded border">
          <div class="d-flex align-center gap-3">
            <VImg
              v-if="form.media_preview"
              :src="form.media_preview"
              width="64"
              height="64"
              cover
              class="rounded border flex-shrink-0"
            />
            <VAvatar
              v-else
              color="secondary"
              variant="tonal"
              size="56"
              rounded
            >
              <VIcon icon="tabler-photo-check" />
            </VAvatar>
            <div>
              <div class="text-body-2 font-weight-medium">
                {{ form.media_asset_id ? form.media_title : 'Chưa chọn file thiết kế 2D' }}
              </div>
              <div class="text-caption text-medium-emphasis">
                Chọn file artwork 2D phẳng nhân viên đã xuất in (không chọn ảnh chụp ly/chai 3D).
              </div>
            </div>
          </div>

          <VBtn
            type="button"
            size="small"
            color="primary"
            variant="tonal"
            prepend-icon="tabler-folder"
            @click="pickDesignFile"
          >
            {{ form.media_asset_id ? 'Đổi file' : 'Chọn từ Media' }}
          </VBtn>
        </div>

        <VRow dense>
          <VCol
            cols="12"
            sm="8"
          >
            <AppTextField
              v-model="form.title"
              label="Tên gợi nhớ phong cách (không ghi SĐT khách)"
              placeholder="VD: Tem trà thảo mộc nền kem viền đôi xanh rêu"
            />
          </VCol>
          <VCol
            cols="12"
            sm="4"
          >
            <AppTextField
              v-model="form.order_id"
              type="number"
              min="1"
              label="Mã ID Đơn hàng (tùy chọn)"
              placeholder="VD: 1024"
            />
          </VCol>
          <VCol cols="12">
            <AppSelect
              v-model="form.design_type"
              :items="designTypeItems"
              label="Loại thiết kế (Preset 8 DNA)"
            />
          </VCol>
        </VRow>

        <div class="d-flex flex-column gap-2">
          <VSwitch
            v-model="form.analyze_sync"
            color="primary"
            inset
            hide-details
            label="Giải mã ngay 8 DNA V2 & đối chiếu kho Visual Styles hiện có"
          />
          <VSwitch
            v-model="form.auto_attach_matched_style"
            color="success"
            inset
            hide-details
            :disabled="!form.analyze_sync"
            label="Tự gắn làm mẫu tham chiếu nếu khớp >= 82% với Style đã có"
          />
          <VSwitch
            v-model="form.auto_create_draft_style"
            color="info"
            inset
            hide-details
            :disabled="!form.analyze_sync"
            label="Tự tạo Visual Style Nháp (draft) nếu là phong cách mới hoàn toàn"
          />
        </div>

        <AppTextField
          v-if="form.analyze_sync && form.auto_create_draft_style"
          v-model="form.draft_style_name"
          label="Tên Visual Style Nháp dự kiến (tùy chọn)"
          placeholder="Để trống hệ thống sẽ tự đặt tên sạch theo phong cách"
        />

        <VAlert
          v-if="lastResult"
          :type="lastResult.status === 'duplicate_skipped' ? 'warning' : 'success'"
          variant="tonal"
          density="compact"
        >
          <div v-if="lastResult.status === 'duplicate_skipped'">
            Đã chặn nạp trùng với mẫu <b>#{{ lastResult.duplicate_of_id }}</b> ({{ lastResult.duplicate_type }}).
          </div>
          <div v-else>
            <div>Đã lưu vào ngăn <b>Mẫu khách đã chốt</b> (#{{ lastResult.reference?.id }}).</div>
            <div v-if="lastResult.recommendation?.action === 'attach_existing_style'">
              Gợi ý khớp cao ({{ Math.round((lastResult.recommendation.top_score || 0) * 100) }}%) với Style
              <b>{{ lastResult.recommendation.recommended_style_name }}</b>.
            </div>
            <div v-if="lastResult.created_draft_style">
              Đã tạo Visual Style Nháp: <b>{{ lastResult.created_draft_style.name }}</b> (#{{ lastResult.created_draft_style.id }}).
            </div>
          </div>
        </VAlert>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            type="button"
            variant="tonal"
            color="secondary"
            @click="closeDialog"
          >
            Đóng
          </VBtn>
          <VBtn
            type="button"
            color="primary"
            prepend-icon="tabler-shield-check"
            :loading="submitting"
            @click="handleSubmit"
          >
            Nạp Mẫu Chốt An Toàn
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>

    <MediaPickerDialog
      ref="mediaPickerRef"
      :allowed-kinds="['image']"
      title="Chọn file thiết kế 2D khách đã chốt"
      @select="onMediaSelected"
    />
  </VDialog>
</template>
