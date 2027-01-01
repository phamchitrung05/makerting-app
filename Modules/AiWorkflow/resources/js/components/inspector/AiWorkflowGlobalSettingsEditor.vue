<!--
  =====================================================================
  CHỨC NĂNG FILE: Cấu hình quy trình và khung giờ yên tĩnh; giữ các thiết lập mở rộng.
  CÁC HÀM/METHOD TRONG FILE: wfSettings; patchWorkflowSettings.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: props dữ liệu cấu hình và catalog.
  - OUTPUT: Form tiếng Việt; sự kiện patch / điều phối tương ứng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import { AI_WORKFLOW_MODULE_SCOPES } from '../../utils/aiWorkflowMeta'
import { AI_WORKFLOW_DEFAULT_SETTINGS } from '../../data/aiWorkflowStaticData'

const props = defineProps({
  workflow: { type: Object, required: true },
})

const emit = defineEmits(['patch'])

defineOptions({ name: 'AiWorkflowGlobalSettingsEditor' })

const wfSettings = computed(() => {
  const raw = props.workflow?.settings_json

  return {
    ...raw,
    max_steps_per_tick: Number(raw?.max_steps_per_tick ?? AI_WORKFLOW_DEFAULT_SETTINGS.max_steps_per_tick),
    quiet_hours: {
      ...AI_WORKFLOW_DEFAULT_SETTINGS.quiet_hours,
      ...(raw?.quiet_hours || {}),
    },
  }
})

/** INPUT: nextSettings. OUTPUT: cập nhật cấu hình qua sự kiện; không sửa props. */
function patchWorkflowSettings(nextSettings) {
  emit('patch', { settings_json: nextSettings })
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <AppTextField
      :model-value="props.workflow.name || ''"
      label="Tên quy trình *"
      density="compact"
      @update:model-value="val => emit('patch', { name: val })"
    />

    <AppSelect
      :model-value="props.workflow.module_scope || 'omni_inbox'"
      label="Phạm vi Module"
      :items="AI_WORKFLOW_MODULE_SCOPES"
      item-title="label"
      item-value="value"
      density="compact"
      @update:model-value="val => emit('patch', { module_scope: val })"
    />

    <AppTextarea
      :model-value="props.workflow.description || ''"
      label="Mô tả quy trình"
      rows="2"
      auto-grow
      density="compact"
      @update:model-value="val => emit('patch', { description: val })"
    />

    <VDivider />

    <AppTextField
      :model-value="wfSettings.max_steps_per_tick"
      type="number"
      min="3"
      max="50"
      label="Giới hạn cầu chì bước liên tiếp / lượt (max_steps_per_tick)"
      density="compact"
      @update:model-value="val => patchWorkflowSettings({ ...wfSettings, max_steps_per_tick: Math.max(3, Math.min(50, Number(val || 15))) })"
    />

    <VSwitch
      :model-value="wfSettings.quiet_hours.enabled !== false"
      label="Bật tự né khung giờ đêm (Quiet Hours)"
      color="primary"
      density="compact"
      hide-details
      @update:model-value="val => patchWorkflowSettings({ ...wfSettings, quiet_hours: { ...wfSettings.quiet_hours, enabled: Boolean(val) } })"
    />

    <VRow
      v-if="wfSettings.quiet_hours.enabled !== false"
      dense
    >
      <VCol cols="4">
        <AppTextField
          :model-value="wfSettings.quiet_hours.start"
          label="Bắt đầu nghỉ"
          placeholder="22:00"
          density="compact"
          @update:model-value="val => patchWorkflowSettings({ ...wfSettings, quiet_hours: { ...wfSettings.quiet_hours, start: val } })"
        />
      </VCol>
      <VCol cols="4">
        <AppTextField
          :model-value="wfSettings.quiet_hours.end"
          label="Kết thúc"
          placeholder="08:00"
          density="compact"
          @update:model-value="val => patchWorkflowSettings({ ...wfSettings, quiet_hours: { ...wfSettings.quiet_hours, end: val } })"
        />
      </VCol>
      <VCol cols="4">
        <AppTextField
          :model-value="wfSettings.quiet_hours.resume_after"
          label="Gửi lại lúc"
          placeholder="08:05"
          density="compact"
          @update:model-value="val => patchWorkflowSettings({ ...wfSettings, quiet_hours: { ...wfSettings.quiet_hours, resume_after: val } })"
        />
      </VCol>
    </VRow>
  </div>
</template>
