<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel Tổng hợp bản nháp 8 DNA, xem **Diff từng trường**
  (kèm ảnh chứng minh & trạng thái khóa) và **Phát hành phiên bản mới**.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase -- tên trường theo API backend */
import { ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { visualStyleV2Api } from '../../services/visualStyleV2Api'

const props = defineProps({
  styleId: {
    type: Number,
    required: true,
  },
  hasDraft: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['published', 'aggregated'])

const snackbar = useSnackbar()
const aggregating = shallowRef(false)
const publishing = shallowRef(false)
const changeNote = ref('')
const diffRows = ref([])
const meta = ref(null)

function formatVal(val) {
  if (val === null || val === undefined || val === '')
    return '—'
  if (Array.isArray(val))
    return val.join(', ')
  if (typeof val === 'object')
    return JSON.stringify(val)

  return String(val)
}

async function handleAggregate() {
  aggregating.value = true
  try {
    const res = await visualStyleV2Api.aggregateDraft(props.styleId)

    diffRows.value = Array.isArray(res?.diff) ? res.diff : []
    meta.value = res?.meta ?? null
    snackbar.success('Đã tổng hợp bản nháp 8 DNA (chưa ảnh hưởng bản đang phát hành).')
    emit('aggregated', res)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    aggregating.value = false
  }
}

async function handlePublish() {
  publishing.value = true
  try {
    const res = await visualStyleV2Api.publish(props.styleId, {
      change_note: changeNote.value.trim() || null,
    })

    changeNote.value = ''
    diffRows.value = []
    snackbar.success(`Đã phát hành phiên bản v${res?.version?.version_number}.`)
    emit('published', res)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    publishing.value = false
  }
}
</script>

<template>
  <VCard>
    <VCardItem>
      <VCardTitle>Tổng hợp 8 DNA Nháp &amp; Duyệt phát hành</VCardTitle>
      <VCardSubtitle>
        Bản nháp luôn tách khỏi phiên bản đang dùng — chỉ cập nhật khi bạn bấm <strong>Phát hành phiên bản mới</strong>.
      </VCardSubtitle>
      <template #append>
        <VBtn
          color="info"
          variant="tonal"
          prepend-icon="tabler-git-compare"
          :loading="aggregating"
          @click="handleAggregate"
        >
          Tổng hợp bản nháp &amp; Xem Diff
        </VBtn>
      </template>
    </VCardItem>

    <VCardText>
      <div
        v-if="meta"
        class="d-flex flex-wrap gap-2 mb-4"
      >
        <VChip
          size="small"
          color="primary"
          variant="tonal"
        >
          Số họ ảnh độc lập: {{ meta.distinct_family_count ?? 0 }}
        </VChip>
        <VChip
          v-if="meta.single_source"
          size="small"
          color="warning"
          variant="flat"
        >
          1 nguồn — chưa suy diễn quy luật chung
        </VChip>
        <VChip
          size="small"
          color="success"
          variant="tonal"
        >
          Ảnh tích cực: {{ meta.positive_reference_count ?? 0 }}
        </VChip>
        <VChip
          v-if="meta.negative_reference_ids?.length"
          size="small"
          color="error"
          variant="tonal"
        >
          Đã loại {{ meta.negative_reference_ids.length }} phản ví dụ
        </VChip>
      </div>

      <VTable
        v-if="diffRows.length"
        density="compact"
        class="mb-4"
      >
        <thead>
          <tr>
            <th>Trường DNA</th>
            <th>Giá trị hiện tại</th>
            <th>Đề xuất mới</th>
            <th>Trạng thái</th>
            <th>Bằng chứng</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="row in diffRows"
            :key="row.path"
          >
            <td class="font-weight-medium">
              {{ row.path }}
            </td>
            <td class="text-caption text-medium-emphasis">
              {{ formatVal(row.current_value) }}
            </td>
            <td class="text-caption">
              {{ formatVal(row.proposed_value) }}
            </td>
            <td>
              <VChip
                v-if="row.locked"
                size="x-small"
                color="warning"
                variant="flat"
                prepend-icon="tabler-lock"
              >
                Đã khóa (giữ nguyên)
              </VChip>
              <VChip
                v-else-if="row.changed"
                size="x-small"
                color="info"
                variant="tonal"
              >
                Thay đổi
              </VChip>
              <VChip
                v-else
                size="x-small"
                variant="outlined"
              >
                Giữ nguyên
              </VChip>
            </td>
            <td class="text-caption">
              <span v-if="row.supporting_reference_ids?.length">
                Ảnh #{{ row.supporting_reference_ids.join(', #') }}
                <template v-if="row.eligible_reference_count">
                  (trên {{ row.eligible_reference_count }} họ)
                </template>
              </span>
              <span v-else>—</span>
            </td>
          </tr>
        </tbody>
      </VTable>

      <VAlert
        v-else
        type="info"
        variant="tonal"
        density="compact"
        class="mb-4"
      >
        {{ hasDraft
          ? 'Style đang có bản nháp DNA chưa phát hành. Bạn có thể bấm Tổng hợp lại hoặc Phát hành ngay bên dưới.'
          : 'Chưa có bảng diff mới. Bấm "Tổng hợp bản nháp & Xem Diff" sau khi đã gắn và phân tích ảnh tham chiếu.' }}
      </VAlert>

      <VRow align="end">
        <VCol
          cols="12"
          md="8"
        >
          <AppTextField
            v-model="changeNote"
            label="Ghi chú phát hành phiên bản mới"
            placeholder="VD: Bổ sung kiểu chữ viết tay từ ảnh #2, giữ nguyên bảng màu đã khóa"
          />
        </VCol>
        <VCol
          cols="12"
          md="4"
        >
          <VBtn
            block
            color="success"
            prepend-icon="tabler-rocket"
            :loading="publishing"
            @click="handlePublish"
          >
            Phát hành phiên bản mới
          </VBtn>
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
