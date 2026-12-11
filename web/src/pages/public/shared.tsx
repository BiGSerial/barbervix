import type { ReactNode } from 'react'
import { Link } from 'react-router'
import { BarberVixLogo } from '../../components/shell/BarberVixLogo'
import { Credit } from '../../components/shell/Credit'

/** Moldura das telas de conta (cadastro, confirmação, senha): marca do BarberVix e um cartão central. */
export function AccountShell({ title, description, children, wide }: { title: string; description?: ReactNode; children: ReactNode; wide?: boolean }) {
  return (
    <div className="flex min-h-dvh flex-col bg-bg">
      <header className="bg-bvx-black">
        <div className="mx-auto flex max-w-5xl items-center justify-between px-5 py-4">
          <Link to="/" aria-label="Página inicial do BarberVix"><BarberVixLogo className="w-36" wordmarkClassName="text-2xl" /></Link>
          <Link to="/entrar" className="rounded-xl px-3 py-2 text-sm font-semibold text-bvx-cream hover:bg-white/10">Entrar</Link>
        </div>
        <div aria-hidden className="barber-stripes h-2" />
      </header>
      <main className={`mx-auto flex w-full flex-1 flex-col justify-center px-5 py-10 ${wide ? 'max-w-2xl' : 'max-w-md'}`}>
        <h1 className="font-display text-3xl font-semibold tracking-tight text-ink">{title}</h1>
        {description && <p className="mt-2 text-muted">{description}</p>}
        <div className="mt-6">{children}</div>
      </main>
      <Credit className="justify-center pb-8" />
    </div>
  )
}
