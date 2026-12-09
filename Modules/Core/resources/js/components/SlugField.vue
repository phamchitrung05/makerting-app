<!--
  =====================================================================
  CHỨC NĂNG FILE: Ô nhập slug tái sử dụng cho mọi tài nguyên có URL (Core).
  =====================================================================

  Component "dumb" — KHÔNG tự gọi API. Các module dùng chung kèm composable
  `useSlugField` (trong `Modules/Core/resources/js/composables/useSlugField.js`):
  - v-model          : chuỗi slug hiện tại (bind hai chiều).
  - suggesting       : cờ đang gọi API gợi ý (spinner góc phải).
  - available        : null | true | false — base slug còn trống/đã có/trùng.
  - takenBy          : base đang bị record khác chiếm (để hiện cảnh báo trùng).
  - sluggableType    : alias morph ('visual_style', 'writing_profile', 'ai_agent'...) —
  tự động chuẩn hóa `prefix` về dạng `/<segment>/` qua `resolveSlugPrefix()`.
  - prefix           : tùy chọn ghi đè prefix (truyền `""` nếu muốn ẩn prefix);
  mọi giá trị khác rỗng đều được chuẩn hóa về `/<segment>/`.

  Emit:
  - update:modelValue (string) — user gõ tay.
  - requestSuggest   (void)   — yêu cầu parent gọi API gợi ý khi blur.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import AppTextField from '@core/components/app-form-elements/AppTextField.vue'
import { resolveSlugPrefix } from '../utils/slugHelper'

const props = defineProps({
  modelValue: { type: String, default: '' },
  suggesting: { type: Boolean, default: false },
  available: { type: [Boolean, null], default: null },
  takenBy: { type: [String, null], default: null },
  sluggableType: { type: String, default: '' },
  prefix: { type: String, default: undefined },
})

const emit = defineEmits(['update:modelValue', 'requestSuggest'])

defineOptions({ name: 'CoreSlugField', inheritAttrs: false })

const normalizedPrefix = computed(() => resolveSlugPrefix(props.sluggableType, props.prefix))

/* Trạng thái hiển thị góc phải input: spinner > check/warning > nothing. */
const suffixMeta = computed(() => {
  if (props.suggesting)
    return { icon: 'tabler-loader-2 animate-spin', color: 'secondary' }
  if (props.available === true)
    return { icon: 'tabler-circle-check', color: 'success' }
  if (props.available === false)
    return { icon: 'tabler-alert-circle', color: 'warning' }

  return null
})
</script>

<template>
  <AppTextField
    :model-value="modelValue"
    :prefix="normalizedPrefix || undefined"
    persistent-placeholder
    v-bind="$attrs"
    @update:model-value="emit('update:modelValue', $event)"
    @blur="emit('requestSuggest')"
  >
    <template
      v-if="suffixMeta"
      #append-inner
    >
      <VIcon
        :icon="suffixMeta.icon"
        :color="suffixMeta.color"
        size="20"
      />
    </template>
  </AppTextField>
</template>
