<!--
  =====================================================================
  CHỨC NĂNG FILE: Điểm vào Route `/admin/visual-style/ingredients`
  (`admin-visual-style-ingredients` — Composition Surface < 40 dòng).
  =====================================================================
-->
<script setup>
import VisualIngredientWorkspace from '../../views/VisualIngredientWorkspace.vue'

definePage({
  meta: {
    layout: 'default',
    contentWidth: 'fluid',
  },
})
</script>

<template>
  <VisualIngredientWorkspace />
</template>
