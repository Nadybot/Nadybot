import { fileURLToPath, URL } from "node:url";

import vue from "@vitejs/plugin-vue";
import { defineConfig } from "vite";

export default defineConfig(({ mode }) => ({
  plugins: [vue()],
  resolve: {
    alias: {
      "@": fileURLToPath(new URL("./src", import.meta.url)),
    },
    // vuejs-smart-table is shipped as source and omits the extensions
    extensions: [".mjs", ".js", ".mts", ".ts", ".jsx", ".tsx", ".json", ".vue"],
  },
  css: {
    preprocessorOptions: {
      scss: {
        // Bootstrap 5 is still written with @import and the old color functions
        quietDeps: true,
        silenceDeprecations: ["import"],
      },
    },
  },
  build: {
    sourcemap: true,
    minify: mode !== "development",
    // Always emit images as files instead of inlining the small ones
    assetsInlineLimit: 0,
    rolldownOptions: {
      output: {
        // The WEBSERVER_MODULE of the bot removes exactly the directories
        // css, img, and js when it uninstalls or updates NadyUI
        entryFileNames: "js/[name].[hash].js",
        chunkFileNames: "js/[name].[hash].js",
        assetFileNames: ({ names }) =>
          names.some((name) => name.endsWith(".css"))
            ? "css/[name].[hash][extname]"
            : "img/[name].[hash][extname]",
      },
    },
  },
}));
