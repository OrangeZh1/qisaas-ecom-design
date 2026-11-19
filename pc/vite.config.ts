import { fileURLToPath, URL } from 'node:url'

import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'
import vueDevTools from 'vite-plugin-vue-devtools'
import ui from '@nuxt/ui/vite'

function normalizeBasePath(value: string): string {
  const trimmed = value.trim()
  if (!trimmed) return '/'
  if (/^https?:\/\//.test(trimmed)) return trimmed.endsWith('/') ? trimmed : `${trimmed}/`
  const path = trimmed.replace(/^\/+|\/+$/g, '')
  return path ? `/${path}/` : '/'
}

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  const base = normalizeBasePath(env.VITE_PC_BASE_PATH || (mode === 'production' ? '/pc/ecom_design/' : '/'))
  return {
    base,
    server: {
    proxy: {
      '/api': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
      '/resource': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
      '/uploads': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
    },
    },
    plugins: [
    vue(),
    ...(mode === 'development' && env.VITE_ENABLE_DEVTOOLS === '1' ? [vueDevTools()] : []),
    ui({
      ui: {
        colors: {
          // 主题主色改为黑色：调色板取中性灰阶，真正的纯黑/纯白在 main.css 里通过
          // 覆盖 --ui-primary 实现（浅色=黑、深色=白，保证两种模式都清晰可见）
          primary: 'neutral',
          secondary: 'violet',
          neutral: 'slate',
        },
      },
    }),
    ],
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('./src', import.meta.url)),
      },
    },
  }
})
