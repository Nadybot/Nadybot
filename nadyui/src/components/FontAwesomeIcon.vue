<template>
  <img
    :src="iconUrl"
    :height="size"
    :width="size"
    :style="'filter: invert(' + invert + '%);'"
    class="fa-icon"
  />
</template>

<script lang="ts">
import { defineComponent } from "vue";

export default defineComponent({
  name: "FontAwesomeIcon",

  props: {
    icon: {
      type: String,
      required: true,
    },
    size: {
      type: Number,
      default: 14,
      required: false,
    },
    invert: {
      type: Number,
      default: 100,
      required: false,
    },
  },

  computed: {
    iconUrl(): string {
      return new URL(
        `../assets/font-awesome-icons/${this.icon}.svg`,
        import.meta.url
      ).href;
    },
  },
});
</script>
