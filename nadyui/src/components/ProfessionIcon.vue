<template>
  <img :src="iconUrl" class="prof-icon" />
</template>

<style lang="scss">
.prof-icon {
  height: 20px;
  vertical-align: text-bottom;
}
</style>

<script lang="ts">
import { defineComponent } from "vue";

export default defineComponent({
  name: "ProfessionIcon",

  props: {
    profession: {
      type: String,
      required: true,
    },
  },

  computed: {
    iconUrl(): string {
      return new URL(`../assets/${this.profession}.svg`, import.meta.url).href;
    },
  },
});
</script>
