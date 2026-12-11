import { useEffect } from 'react'
import type { Palette, Preferences } from '../api/types'

/**
 * Aplica preferências de exibição e a paleta da marca (ambas vindas do servidor)
 * no <html>. Guarda uma cópia local só para pintar a tela certa antes da API responder.
 */
export type Appearance = Pick<Preferences, 'theme' | 'text_size' | 'density' | 'reduce_motion'> & { palette?: Palette }

const STORAGE_KEY = 'bvx.appearance'
const darkQuery = () => window.matchMedia('(prefers-color-scheme: dark)')

let current: Appearance | null = null

export function applyAppearance(appearance: Appearance) {
  current = appearance
  const root = document.documentElement
  const dark = appearance.theme === 'dark' || (appearance.theme === 'system' && darkQuery().matches)

  root.dataset.theme = dark ? 'dark' : 'light'
  root.dataset.textSize = appearance.text_size
  root.dataset.density = appearance.density
  root.dataset.motion = appearance.reduce_motion ? 'reduce' : 'full'

  if (appearance.palette) applyPalette(appearance.palette)

  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(appearance))
  } catch {
    // Armazenamento indisponível (modo privado): segue sem cache.
  }
}

/** Só as cores da marca (usado também na página pública, sem guardar nada no aparelho). */
export function applyPalette(p: Palette) {
  const root = document.documentElement
  {
    const vars: Record<string, string> = {
      '--brand': p.base,
      '--on-brand': p.on_base,
      '--brand-hover': p.hover,
      '--brand-text-light': p.text_light,
      '--brand-text-dark': p.text_dark,
      '--brand-soft-light': p.soft_light,
      '--brand-soft-dark': p.soft_dark,
    }
    // Tons do tema da barbearia (1.21): o CSS escolhe o claro ou o escuro conforme a preferência.
    if (p.tones) {
      for (const mode of ['light', 'dark'] as const) {
        for (const [key, value] of Object.entries(p.tones[mode])) vars[`--t-${key.replace('_', '-')}-${mode === 'light' ? 'l' : 'd'}`] = value
      }
    }
    for (const [key, value] of Object.entries(vars)) root.style.setProperty(key, value)
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', p.base)
  }
}

/** Reaplica quando o sistema troca entre claro/escuro e a pessoa escolheu "automático". */
export function watchSystemTheme() {
  const query = darkQuery()
  const onChange = () => current?.theme === 'system' && applyAppearance(current)
  query.addEventListener('change', onChange)
  return () => query.removeEventListener('change', onChange)
}

export function cachedAppearance(): Appearance | null {
  try {
    const raw = localStorage.getItem(STORAGE_KEY)
    return raw ? (JSON.parse(raw) as Appearance) : null
  } catch {
    return null
  }
}

/** Tema da barbearia nas páginas públicas: claro ou escuro conforme o aparelho, sem guardar nada. */
export function applySystemTheme() {
  const dark = window.matchMedia('(prefers-color-scheme: dark)').matches
  document.documentElement.dataset.theme = dark ? 'dark' : 'light'
}

/** Troca o manifesto do app instalável (área do cliente com o nome e a cor da barbearia). */
export function useSiteManifest(href: string | null) {
  useEffect(() => {
    if (!href) return
    const link = document.querySelector<HTMLLinkElement>('link[rel="manifest"]')
    if (!link) return
    const previous = link.href
    link.href = href
    return () => { link.href = previous }
  }, [href])
}
