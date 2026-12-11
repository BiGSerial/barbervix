import { useQuery } from '@tanstack/react-query'
import { ArrowRight, CheckCircle2, Circle, FileCheck2, HandCoins, PackageCheck, Plus, Sparkles, Wallet } from 'lucide-react'
import type { ReactNode } from 'react'
import { Link } from 'react-router'
import { api } from '../api/client'
import type { HomeData } from '../api/types'
import { can, useCurrentOrg } from '../auth/session'
import { OverviewCharts } from '../components/OverviewCharts'
import { screenIcon } from '../components/shell/icons'
import { Button, Card, ErrorAlert, Skeleton } from '../components/ui'
import { cx } from '../lib/cx'
import { useDocumentTitle } from '../lib/hooks'

const ROUTINE_ICONS: Record<string, ReactNode> = {
  cash: <Wallet className="size-5" aria-hidden />,
  receive_goods: <PackageCheck className="size-5" aria-hidden />,
  pay_professional: <HandCoins className="size-5" aria-hidden />,
  accountant: <FileCheck2 className="size-5" aria-hidden />,
}

export function HomePage() {
  const org = useCurrentOrg()!
  useDocumentTitle('Início')
  const home = useQuery({
    queryKey: ['home', org.id],
    queryFn: () => api.get<{ data: HomeData }>(`/organizations/${org.id}/home`),
  })

  if (home.error) return <ErrorAlert error={home.error} />
  if (home.isPending) {
    return (
      <div className="flex flex-col gap-4">
        <Skeleton className="h-10 w-72" />
        <Skeleton className="h-48" />
        <div className="grid gap-4 sm:grid-cols-2"><Skeleton className="h-28" /><Skeleton className="h-28" /></div>
      </div>
    )
  }

  const data = home.data.data
  const { steps, completed, total } = data.setup
  const pending = total > 0 && completed < total
  const progress = total === 0 ? 100 : Math.round((completed / total) * 100)
  const base = `/o/${org.id}`

  return (
    <div className="flex flex-col gap-8">
      <header className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <p className="text-sm font-medium text-brand-text">{org.branding.display_name}</p>
          <h1 className="mt-1 text-3xl font-semibold tracking-tight text-ink">{data.greeting}</h1>
        </div>
        {data.quick_actions.length > 0 && (
          <div className="flex flex-wrap gap-2">
            {data.quick_actions.map((a, i) => (
              <Link key={a.key} to={`${base}/${a.path}`}>
                <Button variant={i === 0 ? 'primary' : 'secondary'} icon={<Plus className="size-4" aria-hidden />} tabIndex={-1}>{a.label}</Button>
              </Link>
            ))}
          </div>
        )}
      </header>

      {data.routine.length > 0 && (
        <section aria-labelledby="routine-h">
          <h2 id="routine-h" className="mb-3 text-lg font-semibold text-ink">Rotina</h2>
          <ul className="grid gap-3 sm:grid-cols-2 2xl:grid-cols-4">
            {data.routine.map((r) => (
              <li key={r.key}>
                <Link to={`${base}/${r.path}`} className="group flex h-full items-start gap-3 rounded-2xl border border-line bg-surface p-4 shadow-card transition hover:border-brand/40 hover:bg-surface-2">
                  <span className="grid size-11 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand-text">{ROUTINE_ICONS[r.key] ?? <ArrowRight className="size-5" />}</span>
                  <span className="min-w-0 flex-1">
                    <span className="block font-semibold text-ink">{r.label}</span>
                    <span className="block text-sm text-muted">{r.hint}</span>
                  </span>
                  <ArrowRight className="mt-1 size-4 shrink-0 text-muted transition group-hover:translate-x-0.5" aria-hidden />
                </Link>
              </li>
            ))}
          </ul>
        </section>
      )}

      {/* sem unidade ainda (barbearia recém-criada) não há o que mostrar */}
      {can(org, 'reports.view') && org.units.length > 0 && <OverviewCharts orgId={org.id} />}

      {pending && (
        <Card as="section" className="overflow-hidden">
          <div className="flex flex-wrap items-center gap-4 border-b border-line p-5">
            <div className="grid size-11 place-items-center rounded-2xl bg-brand-soft text-brand-text"><Sparkles className="size-5" aria-hidden /></div>
            <div className="min-w-0 flex-1">
              <h2 className="font-semibold text-ink">Vamos deixar tudo pronto</h2>
              <p className="text-sm text-muted">{completed} de {total} passos concluídos</p>
            </div>
            <div className="h-2 w-full overflow-hidden rounded-full bg-surface-2 sm:w-40" role="progressbar" aria-valuenow={progress} aria-valuemin={0} aria-valuemax={100} aria-label="Progresso da configuração">
              <div className="h-full rounded-full bg-brand transition-all" style={{ width: `${progress}%` }} />
            </div>
          </div>
          <ol className="divide-y divide-line">
            {steps.map((s) => (
              <li key={s.key}>
                <Link to={`${base}/${s.path}`} className="group flex items-center gap-4 p-5 hover:bg-surface-2">
                  {s.done
                    ? <CheckCircle2 className="size-6 shrink-0 text-success" aria-label="Concluído" />
                    : <Circle className="size-6 shrink-0 text-line" aria-label="Pendente" />}
                  <span className="min-w-0 flex-1">
                    <span className={cx('block font-medium', s.done ? 'text-muted line-through' : 'text-ink')}>{s.title}</span>
                    <span className="block text-sm text-muted">{s.description}</span>
                  </span>
                  <ArrowRight className="size-5 text-muted transition group-hover:translate-x-0.5" aria-hidden />
                </Link>
              </li>
            ))}
          </ol>
        </Card>
      )}

      {data.stats.length > 0 && (
        <section aria-label="Resumo" className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {data.stats.map((s) => (
            <Link key={s.key} to={`${base}/${s.path}`}>
              <Card className="flex items-center gap-4 p-5 transition hover:border-brand-text">
                <div className="grid size-12 place-items-center rounded-2xl bg-brand-soft text-brand-text">{screenIcon(s.key === 'team' ? 'members' : s.key)}</div>
                <div>
                  <p className="text-3xl font-semibold tabular-nums tracking-tight text-ink">{s.value}</p>
                  <p className="text-sm text-muted">{s.label}</p>
                </div>
              </Card>
            </Link>
          ))}
        </section>
      )}
    </div>
  )
}
