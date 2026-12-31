// Has to come first, because it defines the order of Vuetify's CSS layers
import 'vuetify/styles'
import './styles.css'

import { createApp } from 'vue'
import App from './App.vue'

import { createVuetify } from 'vuetify'
import { aliases, mdi } from 'vuetify/iconsets/mdi-svg'
import { mdiDownload, mdiEye, mdiEyeOff, mdiInformationVariant } from '@mdi/js'

const vuetify = createVuetify({
  theme: {
    defaultTheme: 'light',
  },
  display: {
    thresholds: { md: 960, lg: 1280, xl: 1920, xxl: 2560 },
  },
  icons: {
    defaultSet: 'mdi',
    aliases: {
      ...aliases,
      download: mdiDownload,
      eye: mdiEye,
      eyeOff: mdiEyeOff,
      info: mdiInformationVariant,
    },
    sets: {
      mdi,
    },
  },
})

createApp(App).use(vuetify).mount('#app')
