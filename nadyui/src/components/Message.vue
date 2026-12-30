<template>
  <ao-message
    :content="content"
    @open-popup="active_popup = $event"
    @run-command="runCommand($event)"
  ></ao-message>

  <popup
    v-for="popup in popups"
    :title="popup.title"
    :content="popup.content"
    :key="popup.id"
    :show="active_popup == popup.id"
    @close="active_popup = null"
    @open-popup="active_popup = $event"
    @run-command="runCommand($event)"
  >
  </popup>
</template>

<script lang="ts">
import { defineComponent } from "vue";
import { AoWindow, windowsOf } from "@/nadybot/aoxml";

interface Data {
  active_popup: string | null;
}

export default defineComponent({
  name: "Message",

  data(): Data {
    return {
      active_popup: null,
    };
  },

  mounted(): void {
    document.addEventListener("keydown", this.closePopupIfEscape);
  },

  unmounted(): void {
    document.removeEventListener("keydown", this.closePopupIfEscape);
  },

  props: {
    content: {
      type: Element,
      required: true,
    },
  },

  methods: {
    closePopupIfEscape: function (e: KeyboardEvent): void {
      if (e.key == "Escape") {
        this.active_popup = null;
      }
    },
    runCommand: function (e: string): void {
      this.active_popup = null;
      this.$emit("run-command", e);
    },
  },

  computed: {
    popups(): AoWindow[] {
      return windowsOf(this.content);
    },
  },

  emits: ["run-command"],
});
</script>
