import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { createHash } from 'node:crypto'
import { readdirSync } from 'node:fs'
import { defineConfig, type Plugin } from 'vite'

// Em desenvolvimento a SPA e a API ficam na mesma origem (localhost:5173) via proxy,
// para que os cookies de sessão do Sanctum sejam first-party (SameSite=Lax, HttpOnly).
const backend = process.env.BACKEND_URL ?? 'http://localhost:8000'

/**
 * Service worker da PWA (1.9), gerado no build com a lista exata dos arquivos do app.
 * Guarda só os arquivos estáticos do app; nunca respostas da API (dados ficam no servidor e, na
 * contingência, no IndexedDB do aparelho cadastrado).
 */
function serviceWorker(): Plugin {
  return {
    name: 'barbervix-service-worker',
    apply: 'build',
    generateBundle(_, bundle) {
      const built = Object.keys(bundle).filter((f) => !f.endsWith('.map') && f !== 'index.html' && !f.endsWith('.wasm')) // leitor de código: baixado só se usado
      const statics = ['favicon.svg', 'manifest.webmanifest', ...readdirSync('public/icons').map((f) => `icons/${f}`)]
      const files = ['/', ...built.map((f) => `/${f}`), ...statics.map((f) => `/${f}`)]
      const version = createHash('sha256').update(files.join('|')).digest('hex').slice(0, 12)
      this.emitFile({ type: 'asset', fileName: 'sw.js', source: swSource(version, files) })
    },
  }
}

function swSource(version: string, files: string[]): string {
  return `// Gerado no build (vite.config.ts). Versão ${version}.
const CACHE = 'barbervix-${version}'
const FILES = ${JSON.stringify(files)}
const NEVER = ['/api/', '/sanctum/', '/broadcasting/', '/storage/']

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE).then((c) => c.addAll(FILES)).then(() => self.skipWaiting()))
})

self.addEventListener('activate', (event) => {
  event.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k.startsWith('barbervix-') && k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()))
})

self.addEventListener('fetch', (event) => {
  const req = event.request
  const url = new URL(req.url)
  if (req.method !== 'GET' || url.origin !== self.location.origin || NEVER.some((p) => url.pathname.startsWith(p))) return
  if (req.mode === 'navigate') {
    // Página: rede primeiro (versão nova), sem rede abre o app guardado.
    event.respondWith(fetch(req).catch(() => caches.match('/', { cacheName: CACHE, ignoreVary: true })))
    return
  }
  event.respondWith(caches.match(req, { cacheName: CACHE, ignoreVary: true }).then((hit) => hit || fetch(req)))
})
`
}

export default defineConfig({
  plugins: [react(), tailwindcss(), serviceWorker()],
  server: {
    port: 5173,
    strictPort: true,
    proxy: {
      '/api': { target: backend, changeOrigin: false },
      '/sanctum': { target: backend, changeOrigin: false },
    },
  },
})
