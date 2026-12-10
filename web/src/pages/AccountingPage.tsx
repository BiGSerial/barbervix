import { useQuery } from '@tanstack/react-query'
import { Download } from 'lucide-react'
import { useState } from 'react'
import { api } from '../api/client'
import { useCurrentOrg } from '../auth/session'
import { ClosingTab } from '../components/erp/ClosingTab'
import { DocumentsPanel } from '../components/erp/DocumentsPanel'
import { Notice } from '../components/erp/common'
import { Badge, Card, ErrorAlert, ListSkeleton, PageHeader } from '../components/ui'
import { cx } from '../lib/cx'
import { useDocumentTitle } from '../lib/hooks'

type Row = { fiscal_entity_id: string; label: string; month: string; month_label: string; status: string; status_label: string; version: number; awaiting: boolean }
type Res = { data: Row[]; meta: { awaiting: number; can_review: boolean; can_export: boolean } }

/**
 * Contabilidade (1.30): o contador vê os meses encerrados das empresas que acessa, valida ou devolve
 * e baixa os relatórios. Sem operar caixa e sem alterar registros (o servidor garante).
 */
export function AccountingPage() {
  const org = useCurrentOrg()!
  useDocumentTitle('Contabilidade')
  const q = useQuery({ queryKey: ['accounting-overview', org.id], queryFn: () => api.get<Res>(`/organizations/${org.id}/accounting/overview`) })
  const [sel, setSel] = useState<Row | null>(null)
  const current = sel ?? q.data?.data.find((r) => r.awaiting) ?? null
  const base = `/api/v1/organizations/${org.id}/finance`
  const link = 'inline-flex min-h-[var(--control-h)] items-center gap-2 rounded-xl border border-line px-4 text-sm font-medium text-ink hover:bg-surface-2'

  return (
    <div className="flex flex-col gap-6">
      <PageHeader title="Contabilidade" description="Meses encerrados pela barbearia, para conferir, validar ou devolver. Se você atende outras barbearias, troque no seletor de barbearia." />
      <Notice tone="info">Relatórios gerenciais e documentos ficam aqui, com acesso pelo seu login. Nada é enviado por e-mail. Validar não altera nenhum lançamento.</Notice>
      {q.error && <ErrorAlert error={q.error} />}
      {q.isPending ? <ListSkeleton /> : q.data && (
        <Card className="p-0">
          <h2 className="px-4 pt-3 font-semibold text-ink">Últimos 12 meses {q.data.meta.awaiting > 0 && <Badge tone="warn">{q.data.meta.awaiting} aguardando você</Badge>}</h2>
          {q.data.data.length === 0 ? <p className="p-4 text-sm text-muted">Nenhum mês encerrado ainda.</p> : (
            <ul className="divide-y divide-line text-sm">
              {q.data.data.map((r) => (
                <li key={`${r.fiscal_entity_id}-${r.month}`}>
                  <button type="button" onClick={() => setSel(r)} className={cx('flex w-full flex-wrap items-center gap-3 px-4 py-2 text-left hover:bg-surface-2', current?.month === r.month && current.fiscal_entity_id === r.fiscal_entity_id && 'bg-surface-2')}>
                    <span className="w-20 font-medium tabular-nums text-ink">{r.month_label}</span>
                    <span className="flex-1 text-ink">{r.label}</span>
                    <Badge tone={r.awaiting ? 'warn' : r.status === 'validated' ? 'success' : 'neutral'}>{r.status_label}{r.version ? ` · v${r.version}` : ''}</Badge>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </Card>
      )}
      {current && (
        <>
          {q.data?.meta.can_export && (
            <div className="flex flex-wrap gap-2">
              <a className={link} href={`${base}/dre.pdf?month=${current.month}`} download><Download className="size-4" aria-hidden />DRE em PDF</a>
              <a className={link} href={`${base}/dre.csv?month=${current.month}`} download><Download className="size-4" aria-hidden />DRE em planilha</a>
              <a className={link} href={`${base}/dre.csv?month=${current.month}&sheet=entries`} download><Download className="size-4" aria-hidden />Lançamentos do mês</a>
            </div>
          )}
          <ClosingTab key={`${current.fiscal_entity_id}-${current.month}`} orgId={org.id} initialMonth={current.month} initialEntity={current.fiscal_entity_id} />
          <section>
            <h2 className="mb-3 font-semibold text-ink">Documentos de {current.month_label}</h2>
            <DocumentsPanel orgId={org.id} month={current.month} />
          </section>
        </>
      )}
    </div>
  )
}
