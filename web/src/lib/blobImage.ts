import { useEffect, useState } from 'react'

/**
 * Imagens que precisam de credencial (token da TV ou sessão da equipe) viram URL de objeto em memória.
 * Nada vai para cache persistente, service worker ou armazenamento local (fotos são dado pessoal).
 */
const MAX = 60
const urls = new Map<string, string>()
const pending = new Map<string, Promise<string | null>>()

function remember(key: string, url: string) {
  urls.set(key, url)
  while (urls.size > MAX) {
    const [oldest, value] = urls.entries().next().value as [string, string]
    urls.delete(oldest)
    URL.revokeObjectURL(value)
  }
}

function load(key: string, src: string, token: string | null): Promise<string | null> {
  const cached = urls.get(key)
  if (cached) return Promise.resolve(cached)
  const running = pending.get(key)
  if (running) return running
  const job = fetch(src, token ? { headers: { Authorization: `Bearer ${token}` }, credentials: 'omit' } : { credentials: 'same-origin' })
    .then((r) => (r.ok ? r.blob() : null))
    .then((b) => {
      if (!b) return null
      const url = URL.createObjectURL(b)
      remember(key, url)
      return url
    })
    .catch(() => null)
    .finally(() => pending.delete(key))
  pending.set(key, job)
  return job
}

/** `path` relativo a /api/v1. Com `token`, usa o token da TV; sem, a sessão da equipe. */
export function useBlobImage(path: string | null | undefined, token: string | null = null): string | null {
  const key = path ? `${token ? 'tv' : 'staff'}:${path}` : null
  const [loaded, setLoaded] = useState<{ key: string; url: string | null } | null>(null)
  useEffect(() => {
    if (!key || !path || urls.has(key)) return
    let alive = true
    void load(key, `/api/v1${path}`, token).then((url) => { if (alive) setLoaded({ key, url }) })
    return () => { alive = false }
  }, [key, path, token])
  if (!key) return null
  return urls.get(key) ?? (loaded?.key === key ? loaded.url : null)
}

/** Descarta tudo (ex.: TV desconectada). */
export function forgetBlobImages() {
  urls.forEach((u) => URL.revokeObjectURL(u))
  urls.clear()
}
