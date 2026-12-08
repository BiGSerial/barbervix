import { useInfiniteQuery } from '@tanstack/react-query'
import { ArrowRight, ChevronDown, History } from 'lucide-react'
import { useState } from 'react'
import { api } from '../api/client'
import type { AuditEntry, Paginated } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { Avatar, Button, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader } from '../components/ui'
import { cx } from '../lib/cx'
import { dayLabel, timeLabel } from '../lib/format'
import { useDocumentTitle } from '../lib/hooks'

type HistoryResponse = Paginated<AuditEntry> & { meta: Paginated<AuditEntry>['meta'] & { categories: { key: string; label: string }[] } }

export function HistoryPage() {
  const org = useCurrentOrg()!
  const [category, setCategory] = useState('')
  const [open, setOpen] = useState<string | null>(null)
  useDocumentTitle('Histórico')

  const logs = useInfiniteQuery({
    queryKey: ['audit', org.id, category],
    queryFn: ({ pageParam }) =>
      api.get<HistoryResponse>(`/organizations/${org.id}/audit-logs?page=${pageParam}${category ? `&category=${category}` : ''}`),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined),
    placeholderData: (prev) => prev,
  })
  const categories = logs.data?.pages[0]?.meta.categories ?? []
  const entries = logs.data?.pages.flatMap((p) => p.data) ?? []

  const groups: { day: string; items: AuditEntry[] }[] = []
  for (const e of entries) {
    const day = dayLabel(e.created_at)
    if (groups.at(-1)?.day !== day) groups.push({ day, items: [] })
    groups.at(-1)!.items.push(e)
  }

  return (
    <>
      <PageHeader title="Histórico" description="Tudo o que foi feito no sistema, por quem e quando. Nada aqui pode ser apagado ou alterado." />

      {categories.length > 0 && (
        <div role="group" aria-label="Filtrar histórico" className="mb-6 flex flex-wrap gap-2">
          {[{ key: '', label: 'Tudo' }, ...categories].map((c) => (
            <button
              key={c.key}
              aria-pressed={category === c.key}
              onClick={() => setCategory(c.key)}
              className={cx(
                'min-h-9 rounded-full border px-4 text-sm font-medium transition',
                category === c.key ? 'border-transparent bg-brand text-on-brand' : 'border-line bg-surface text-muted hover:text-ink',
              )}
            >
              {c.label}
            </button>
          ))}
        </div>
      )}

      {logs.isPending ? <ListSkeleton rows={5} /> : logs.error ? <ErrorAlert error={logs.error} /> : entries.length === 0 ? (
        <EmptyState icon={<History className="size-6" />} title="Nada por aqui ainda" description="As ações da equipe aparecem aqui conforme acontecem." />
      ) : (
        <div className={cx('flex flex-col gap-8', logs.isFetching && !logs.isFetchingNextPage && 'opacity-70')}>
          {groups.map((g) => (
            <section key={g.day}>
              <h2 className="mb-3 text-sm font-semibold capitalize text-muted">{g.day}</h2>
              <Card>
                <ol className="divide-y divide-line">
                  {g.items.map((e) => {
                    const expanded = open === e.id
                    const hasChanges = e.changes.length > 0
                    return (
                      <li key={e.id}>
                        <button
                          type="button"
                          disabled={!hasChanges}
                          aria-expanded={hasChanges ? expanded : undefined}
                          onClick={() => setOpen(expanded ? null : e.id)}
                          className="flex w-full items-center gap-4 p-4 text-left enabled:hover:bg-surface-2 sm:px-5"
                        >
                          <Avatar name={e.actor?.name ?? 'Sistema'} size="sm" />
                          <span className="min-w-0 flex-1">
                            <span className="block font-medium text-ink">{e.title}</span>
                            <span className="block text-sm text-muted">{e.actor?.name ?? 'Sistema'} · {timeLabel(e.created_at)}</span>
                          </span>
                          {hasChanges && <ChevronDown className={cx('size-5 text-muted transition', expanded && 'rotate-180')} aria-hidden />}
                        </button>
                        {expanded && (
                          <dl className="mx-4 mb-4 grid gap-2 rounded-xl bg-surface-2 p-4 text-sm sm:mx-5">
                            {e.changes.map((c) => (
                              <div key={c.field} className="grid gap-1 sm:grid-cols-[12rem_1fr]">
                                <dt className="font-medium text-muted">{c.label}</dt>
                                <dd className="flex flex-wrap items-center gap-2 text-ink">
                                  {c.from !== null && <span className="text-muted line-through">{c.from || '—'}</span>}
                                  {c.from !== null && c.to !== null && <ArrowRight className="size-3.5 text-muted" aria-label="para" />}
                                  {c.to !== null && <span>{c.to || '—'}</span>}
                                </dd>
                              </div>
                            ))}
                          </dl>
                        )}
                      </li>
                    )
                  })}
                </ol>
              </Card>
            </section>
          ))}
          {logs.hasNextPage && (
            <Button variant="secondary" className="self-center" loading={logs.isFetchingNextPage} onClick={() => logs.fetchNextPage()}>
              Ver mais antigos
            </Button>
          )}
        </div>
      )}
    </>
  )
}
