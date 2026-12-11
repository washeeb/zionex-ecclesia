import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { defineConfig, type Plugin } from 'vitest/config'
import react from '@vitejs/plugin-react'

/** The Zoe loader (from the ZionEX artwork) drawn into index.html, so something shows before the app starts. */
function bootLoader(): Plugin {
  const file = createRequire(import.meta.url).resolve('@washeeb/zionex-tokens/artwork-files/zoe/loader.svg')
  return { name: 'zx-boot-loader', transformIndexHtml: (html) => html.replace('<!--zx-loader-->', readFileSync(file, 'utf8').replace(/<!--[\s\S]*?-->/g, '')) }
}

// The back office is served by Laravel: the build goes to server/public/app-build and Laravel answers every /app/ path with
// its index.html (and every /my/ path with my.html). In development Vite runs on 5180 and passes /api and /auth to Laravel on 8020 (same origin, so the
// session cookie and the CSRF token work as in production).
export default defineConfig(({ command }) => ({
  plugins: [react(), bootLoader()],
  base: command === 'build' ? '/app-build/' : '/app/',
  // Two pages: the back office (index.html, /app/) and the member app (my.html, /my/; part 11, paid extra).
  build: { outDir: '../server/public/app-build', emptyOutDir: true, rollupOptions: { input: { index: 'index.html', my: 'my.html' } } },
  server: {
    port: 5180,
    strictPort: true,
    proxy: { '/api': 'http://localhost:8020', '/auth': 'http://localhost:8020', '/my-api': 'http://localhost:8020' },
  },
  test: { environment: 'jsdom', globals: false, setupFiles: ['src/testSetup.ts'], testTimeout: 20000 },
}))
