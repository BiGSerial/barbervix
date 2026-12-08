import { useState } from 'react'
import { cx } from '../../lib/cx'

/**
 * Logo do produto BarberVix (arquivo em public/brand/). Enquanto o arquivo não
 * existir, mostra o nome em texto com as cores da identidade.
 */
export function BarberVixLogo({ className, wordmarkClassName }: { className?: string; wordmarkClassName?: string }) {
  const [failed, setFailed] = useState(false)
  if (!failed) {
    return <img src="/brand/barbervix-logo.png" alt="BarberVix" className={className} onError={() => setFailed(true)} />
  }
  return (
    <span className={cx('font-display font-bold tracking-tight text-bvx-cream', wordmarkClassName)}>
      Barber<span className="text-bvx-copper">Vix</span>
    </span>
  )
}

/** Ícone compacto do produto (mesmo desenho do favicon). */
export function BarberVixIcon({ className = 'size-5' }: { className?: string }) {
  return <img src="/favicon.svg" alt="" aria-hidden className={className} />
}
