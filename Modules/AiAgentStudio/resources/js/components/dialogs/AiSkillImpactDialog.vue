<!--
  =====================================================================
  CHỨC NĂNG FILE: Popup cảnh báo tác động (`AiSkillImpactDialog.vue`)
  trước khi gỡ Tool/Resource hoặc tạm tắt Skill dùng chung.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { getReadinessMeta } from '../../utils/aiSkillMeta'

const props = defineProps({
  impact: { type: Object, default: null },
  loading: { type: Boolean, default: false },
  title: { type: String, default: 'Cảnh báo ảnh hưởng tới Skill / Agent' },
  confirmLabel: { type: String, default: 'Vẫn tiếp tục' },
  confirmColor: { type: String, default: 'warning' },
})

const emit = defineEmits(['confirm', 'cancel'])

const isOpen = defineModel({ type: Boolean, default: false })

defineOptions({ name: 'AiSkillImpactDialog' })

/* eslint-disable camelcase -- summary schema matches SkillImpactAnalyzer */
const summary = computed(() => props.impact?.summary || {
  affected_agents_count: 0,
  affected_skills_count: 0,
  became_disabled: 0,
  became_blocked: 0,
  became_degraded: 0,
})
/* eslint-enable camelcase */

const rows = computed(() => (Array.isArray(props.impact?.impacts) ? props.impact.impacts : []))
const isBreaking = computed(() => Boolean(props.impact?.has_breaking_impact))

function close() {
  isOpen.value = false
  emit('cancel')
}

function handleConfirm() {
  emit('confirm')
  isOpen.value = false
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    width="760"
    max-width="95vw"
  >
    <AppDialogLayout
      close-label="Đóng cảnh báo ảnh hưởng"
      @close="close"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              :color="isBreaking ? 'error' : 'warning'"
              variant="tonal"
              rounded="lg"
              size="40"
            >
              <VIcon
                :icon="isBreaking ? 'tabler-alert-octagon' : 'tabler-alert-triangle'"
                size="22"
              />
            </VAvatar>
          </template>
          <VCardTitle class="text-h5 font-weight-semibold">
            {{ props.title }}
          </VCardTitle>
          <VCardSubtitle>
            Kiểm tra trước các cặp Agent × Skill sẽ đổi trạng thái nếu bạn thực hiện thao tác này.
          </VCardSubtitle>
        </VCardItem>
      </template>

      <div class="pa-6 d-flex flex-column gap-4">
        <div class="d-flex flex-wrap gap-2">
          <VChip
            size="small"
            color="primary"
            variant="tonal"
          >
            {{ summary.affected_agents_count }} Agent ảnh hưởng
          </VChip>
          <VChip
            v-if="summary.became_blocked > 0"
            size="small"
            color="error"
            variant="tonal"
          >
            {{ summary.became_blocked }} bị chặn (blocked)
          </VChip>
          <VChip
            v-if="summary.became_disabled > 0"
            size="small"
            color="error"
            variant="tonal"
          >
            {{ summary.became_disabled }} bị tắt (disabled)
          </VChip>
          <VChip
            v-if="summary.became_degraded > 0"
            size="small"
            color="warning"
            variant="tonal"
          >
            {{ summary.became_degraded }} chạy suy giảm (degraded)
          </VChip>
        </div>

        <VAlert
          :type="isBreaking ? 'error' : 'warning'"
          variant="tonal"
          density="compact"
        >
          {{ isBreaking
            ? 'Thao tác này gây ảnh hưởng nghiêm trọng (Skill sẽ bị chặn hoặc tắt trên một số Agent).'
            : 'Thao tác này làm một số Skill chuyển sang chế độ suy giảm (vẫn chạy nhưng mất tính năng tùy chọn/nhánh điều kiện).' }}
        </VAlert>

        <div
          v-if="rows.length"
          class="rounded border overflow-hidden"
        >
          <VTable density="compact">
            <thead>
              <tr>
                <th>Agent</th>
                <th>Skill</th>
                <th>Chuyển trạng thái</th>
                <th>Ghi chú thiếu</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(row, idx) in rows"
                :key="`${row.agent_id}-${row.skill_code}-${idx}`"
              >
                <td>
                  <div class="font-weight-medium">
                    {{ row.agent_name }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    <code>{{ row.agent_code }}</code>
                  </div>
                </td>
                <td>
                  <code>{{ row.skill_code }}</code>
                </td>
                <td>
                  <div class="d-flex align-center gap-1 flex-wrap">
                    <VChip
                      size="x-small"
                      variant="tonal"
                      :color="getReadinessMeta(row.before_status).color"
                    >
                      {{ getReadinessMeta(row.before_status).label }}
                    </VChip>
                    <VIcon
                      icon="tabler-arrow-right"
                      size="14"
                    />
                    <VChip
                      size="x-small"
                      variant="flat"
                      :color="getReadinessMeta(row.after_status).color"
                    >
                      {{ getReadinessMeta(row.after_status).label }}
                    </VChip>
                  </div>
                </td>
                <td class="text-caption text-medium-emphasis">
                  <div v-if="row.reasons?.length">
                    {{ row.reasons[0] }}
                  </div>
                  <span v-else>—</span>
                </td>
              </tr>
            </tbody>
          </VTable>
        </div>
      </div>

      <template #footer>
        <VCardActions class="justify-end gap-3 w-100">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="props.loading"
            @click="close"
          >
            Hủy bỏ
          </VBtn>
          <VBtn
            variant="flat"
            :color="isBreaking ? 'error' : props.confirmColor"
            :loading="props.loading"
            @click="handleConfirm"
          >
            {{ props.confirmLabel }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
