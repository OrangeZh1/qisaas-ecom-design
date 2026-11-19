import './assets/main.css'

import { createApp } from 'vue'
import { createPinia } from 'pinia'
import ui from '@nuxt/ui/vue-plugin'

import App from './App.vue'
import router from './router'
import { vReveal } from './directives/reveal'

function loadRuntimeConfig(): Promise<void> {
  window.__APP_PC_CONFIG__ = window.__APP_PC_CONFIG__ || {}
  return new Promise((resolve) => {
    const script = document.createElement('script')
    const tenantMatch = window.location.pathname.match(/^\/pc\/ecom_design\/([a-zA-Z0-9_]{1,32})(?:\/|$)/)
    script.src = tenantMatch
      ? `/pc/ecom_design/${tenantMatch[1]}/runtime-config.js`
      : window.location.pathname.startsWith('/pc/ecom_design')
        ? '/pc/ecom_design/runtime-config.js'
        : '/runtime-config.js'
    script.onload = () => resolve()
    script.onerror = () => resolve()
    document.head.appendChild(script)
  })
}

loadRuntimeConfig().finally(() => {
  const app = createApp(App)
  app.use(createPinia())
  app.use(router)
  app.use(ui)
  app.directive('reveal', vReveal)
  app.mount('#app')
})
