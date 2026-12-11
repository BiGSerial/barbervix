import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, Download } from 'lucide-react'
import { useState } from 'react'
import { ApiError, api } from '../../api/client'
import { Badge, Button, Card, ErrorAlert, ListSkeleton, Switch } from '../ui'
import { cx } from '../../lib/cx'
import { stepStates } from '../../lib/steps'
import { Steps } from '../steps'
import { Notice, ReasonModal } from './common'
import { type ConfirmOptions, useConfirm } from '../overlay'
import { MonthPicker } from './ReportTabs'

type Item = { code: string; level: 'block' | 'warn' | 'info'; message: string; count: number }
type Scope = { fiscal_entity_id: string; label: string; cnpj: string | null; units: string[]; status: string; status_label: string; version: number }
type Detail = {
  label: string; cnpj: string | null; month_label: string; units: string[]; status: string; status_label: string; version: number
  checklist: Item[]; checklist_source: 'live' | 'snapshot'
  snapshot: { dre: { key: string; label: string; cents: number }[]; counts: Record<string, number>; cash_flow: Record<string, string> } | null
  versions: { id: string; version: number; sha256: string; note: string | null; author: string | null; created_label: string; download_url: string }[]
  events: { action: string; to_label: string; version: number; note: string | null; author: string | null; created_label: string }[]
  allowed_actions: Action[]
}
type Action = 'review' | 'back_to_open' | 'close' | 'deliver' | 'validate' | 'return' | 'reopen'

const LABELS: Record<Action, string> = {
  review: 'Iniciar conferência', back_to_open: 'Voltar para aberto', close: 'Encerrar o mês', deliver: 'Disponibilizar ao contador',
  validate: 'Validar', return: 'Devolver com observação', reopen: 'Reabrir (com motivo)',
}
const brl = (c: number) => (c / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })

/** Encerramento mensal (1.29): o servidor calcula o checklist, decide as ações possíveis e grava a versão. */
export function ClosingTab({ orgId, initialMonth, initialEntity }: { orgId: string; initialMonth?: string; initialEntity?: string }) {
  const qc = useQueryClient()
  const [month, setMonth] = useState(() => { if (initialMonth) return initialMonth; const d = new Date(); d.setDate(0); return d.toLocaleDateString('sv-SE').slice(0, 7) })
  const list = useQuery({ queryKey: ['closings', orgId, month], queryFn: () => api.get<{ data: Scope[] }>(`/organizations/${orgId}/finance/closings?month=${month}`) })
  const [picked, setPicked] = useState(initialEntity ?? '')
  const entity = picked || list.data?.data[0]?.fiscal_entity_id || ''
  const qs = `fiscal_entity_id=${entity}&month=${month}`
  const detail = useQuery({ queryKey: ['closing', orgId, qs], enabled: entity !== '', queryFn: () => api.get<{ data: Detail }>(`/organizations/${orgId}/finance/closings/show?${qs}`) })
  const [asking, setAsking] = useState<Action | null>(null)
  const refresh = () => qc.invalidateQueries({ queryKey: ['closing'] }).then(() => qc.invalidateQueries({ queryKey: ['closings'] }))
  const act = useMutation({
    mutationFn: ({ action, note }: { action: Action; note?: string }) => api.post(`/organizations/${orgId}/finance/closings/${action}`, { fiscal_entity_id: entity, month, note }),
    onSuccess: () => void refresh(),
  })
  const [confirm, confirmElement] = useConfirm()
  // Ações que congelam ou entregam o mês pedem confirmação; as demais vão direto.
  const run = async (action: Action) => {
    const ask: Partial<Record<Action, ConfirmOptions>> = {
      close: { title: `Encerrar ${detail.data?.data.month_label ?? 'o mês'}?`, tone: 'primary', confirmLabel: 'Encerrar o mês',
        description: 'O mês fica congelado: vendas, contas e caixas dele não mudam mais. Se precisar corrigir algo depois, só reabrindo com motivo, o que fica no histórico.' },
      deliver: { title: 'Disponibilizar ao contador?', tone: 'primary', confirmLabel: 'Disponibilizar',
        description: 'O contador recebe o aviso e passa a baixar o pacote deste mês pelo portal dele.' },
      validate: { title: 'Validar o mês?', tone: 'primary', confirmLabel: 'Validar',
        description: 'Você confirma que conferiu o pacote deste mês. Ele fica marcado como validado por você, com data e hora no histórico.' },
    }
    const options = ask[action]
    if (options && !(await confirm(options))) return
    act.mutate({ action })
  }
  const d = detail.data?.data
  const frozen = !!d && ['closed', 'delivered', 'validated'].includes(d.status)
  const exportsQ = useQuery({
    queryKey: ['accounting-exports', orgId, qs], enabled: frozen, retry: false,
    queryFn: () => api.get<{ data: Export[]; meta: ExportMeta }>(`/organizations/${orgId}/accounting/exports?${qs}`),
  })
  const hasPackage = (exportsQ.data?.data ?? []).some((e) => e.status === 'ready' && !e.superseded)
  const stepIndex = !d ? 0 : d.status === 'open' ? 0 : d.status === 'review' ? 1 : d.status === 'closed' ? (hasPackage ? 3 : 2) : 4
  const NEXT: Record<number, { text: string; action?: Action }> = {
    0: { text: 'Comece a conferência: o sistema lista o que falta resolver no mês (caixas abertos, contas sem baixa, recibos pendentes…).', action: 'review' },
    1: { text: 'Resolva os itens "Resolver antes de encerrar". Depois de encerrado, o mês fica congelado e não muda mais.', action: 'close' },
    2: { text: 'Gere o pacote do contador logo abaixo: um ZIP com relatórios, planilhas e comprovantes do mês.' },
    3: { text: 'Pacote pronto. Libere para o contador: ele recebe um aviso e baixa tudo pelo portal dele.', action: 'deliver' },
    4: { text: d?.status === 'validated' ? 'O contador conferiu e validou este mês. Tudo certo!' : 'Entregue. Agora é com o contador: ele confere e valida, ou devolve com uma observação.' },
  }
  const next = NEXT[stepIndex]
  const blockedItems = act.error instanceof ApiError && act.error.code === 'closing_blocked' ? (act.error.details.checklist as Item[]) : null

  return (
    <div className="flex flex-col gap-4">
      {confirmElement}
      <div className="flex flex-wrap items-end gap-3">
        <MonthPicker month={month} onChange={setMonth} />
        <div className="flex flex-wrap gap-2">
          {(list.data?.data ?? []).map((s) => (
            <button key={s.fiscal_entity_id} type="button" onClick={() => setPicked(s.fiscal_entity_id)}
              className={cx('rounded-xl border px-3 py-2 text-left text-sm', s.fiscal_entity_id === entity ? 'border-accent bg-surface-2' : 'border-line')}>
              <span className="block font-medium text-ink">{s.label}</span>
              <span className="text-xs text-muted">{s.cnpj ?? s.units.join(', ')} · {s.status_label}{s.version ? ` · v${s.version}` : ''}</span>
            </button>
          ))}
        </div>
      </div>
      {list.error && <ErrorAlert error={list.error} />}
      {list.data?.data.length === 0 && <p className="text-sm text-muted">Nenhuma empresa com todas as unidades acessíveis para você.</p>}
      {detail.isPending && entity ? <ListSkeleton /> : d && (
        <>
          <Card className="flex flex-col gap-4 p-5">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div>
                <p className="font-display text-lg font-semibold text-ink">Entregar {d.month_label} ao contador</p>
                <p className="text-sm text-muted">{d.label.includes(d.cnpj ?? '\u0000') ? d.label : `${d.label}${d.cnpj ? ` · CNPJ ${d.cnpj}` : ''}`} · {d.units.join(', ')}</p>
              </div>
              <Badge tone={d.status === 'open' ? 'neutral' : d.status === 'review' ? 'warn' : 'success'}>{d.status_label}{d.version ? ` · versão ${d.version}` : ''}</Badge>
            </div>
            <Steps steps={stepStates(['Conferir o mês', 'Encerrar', 'Gerar o pacote', 'Entregar ao contador'], stepIndex)} label="Entrega ao contador" />
            <div className="flex flex-wrap items-center gap-3 rounded-2xl bg-surface-2 p-4">
              {stepIndex === 4 && <CheckCircle2 className="size-5 text-success" aria-hidden />}
              <p className="min-w-0 flex-1 text-ink">{next.text}</p>
              {next.action && d.allowed_actions.includes(next.action) && (
                <Button loading={act.isPending && act.variables?.action === next.action} onClick={() => void run(next.action!)}>{LABELS[next.action]}</Button>
              )}
            </div>
            {d.allowed_actions.some((a) => a !== next.action) && (
              <div className="flex flex-wrap gap-2">
                {d.allowed_actions.filter((a) => a !== next.action).map((a) => (
                  <Button key={a} size="sm" variant={a === 'validate' ? 'primary' : 'secondary'} loading={act.isPending && act.variables?.action === a}
                    onClick={() => (a === 'reopen' || a === 'return' ? setAsking(a) : void run(a))}>{LABELS[a]}</Button>
                ))}
              </div>
            )}
          </Card>
          {act.error && !blockedItems && <ErrorAlert error={act.error} />}
          {blockedItems && <Notice tone="danger">Há pendências que impedem o encerramento. Resolva os itens marcados como bloqueio.</Notice>}
          <Card className="p-0">
            <h3 className="px-4 pt-3 font-semibold text-ink">O que conferir {d.checklist_source === 'snapshot' ? '(como estava ao encerrar)' : 'agora'}</h3>
            {(blockedItems ?? d.checklist).length === 0 ? <p className="flex items-center gap-2 p-4 text-sm text-ink"><CheckCircle2 className="size-4 text-success" aria-hidden />Nada pendente.</p> : (
              <ul className="divide-y divide-line text-sm">
                {(blockedItems ?? d.checklist).map((i) => (
                  <li key={i.code} className="flex items-start gap-3 px-4 py-2">
                    <Badge tone={i.level === 'block' ? 'danger' : i.level === 'warn' ? 'warn' : 'neutral'}>{i.level === 'block' ? 'Resolver antes de encerrar' : i.level === 'warn' ? 'Vale conferir' : 'Para saber'}</Badge>
                    <span className="flex-1 text-ink">{i.message}{i.count > 1 ? ` (${i.count})` : ''}</span>
                  </li>
                ))}
              </ul>
            )}
          </Card>
          {['closed', 'delivered', 'validated'].includes(d.status) && <PackageBox orgId={orgId} qs={qs} />}
          {(d.snapshot || d.versions.length > 0 || d.events.length > 0) && (
            <details className="rounded-2xl border border-line bg-surface">
              <summary className="cursor-pointer px-4 py-3 font-medium text-ink">Detalhes técnicos (fotografia, versões e histórico)</summary>
              <div className="flex flex-col gap-4 border-t border-line p-4">
          {d.snapshot && (
            <Card className="p-0">
              <h3 className="px-4 pt-3 font-semibold text-ink">Fotografia da versão {d.version}</h3>
              <table className="w-full text-sm"><tbody>
                {d.snapshot.dre.filter((l) => ['gross', 'own_revenue', 'contribution', 'result'].includes(l.key)).map((l) => (
                  <tr key={l.key} className="border-b border-line"><td className="px-4 py-2 text-ink">{l.label}</td><td className="px-4 py-2 text-right tabular-nums text-ink">{brl(l.cents)}</td></tr>
                ))}
                <tr className="border-b border-line"><td className="px-4 py-2 text-ink">Saldo final de caixa</td><td className="px-4 py-2 text-right tabular-nums text-ink">{d.snapshot.cash_flow.closing}</td></tr>
                <tr><td className="px-4 py-2 text-ink">Lançamentos / comandas pagas</td><td className="px-4 py-2 text-right tabular-nums text-ink">{d.snapshot.counts.ledger_entries} / {d.snapshot.counts.paid_tabs}</td></tr>
              </tbody></table>
            </Card>
          )}
          {d.versions.length > 0 && (
            <Card className="p-0">
              <h3 className="px-4 pt-3 font-semibold text-ink">Versões (todas preservadas)</h3>
              <ul className="divide-y divide-line text-sm">
                {d.versions.map((v) => (
                  <li key={v.id} className="flex flex-wrap items-center gap-3 px-4 py-2">
                    <span className="font-medium text-ink">v{v.version}</span>
                    <span className="text-muted">{v.created_label}{v.author ? ` · ${v.author}` : ''}{v.note ? ` · ${v.note}` : ''}</span>
                    <span className="min-w-0 flex-1 truncate font-mono text-[11px] text-muted" title="SHA-256 da fotografia">{v.sha256}</span>
                    <a href={v.download_url} download className="inline-flex items-center gap-1 text-sm font-medium text-ink underline"><Download className="size-4" aria-hidden />JSON</a>
                  </li>
                ))}
              </ul>
            </Card>
          )}
          {d.events.length > 0 && (
            <Card className="p-0">
              <h3 className="px-4 pt-3 font-semibold text-ink">Histórico</h3>
              <ul className="divide-y divide-line text-sm">
                {d.events.map((e, i) => <li key={i} className="px-4 py-2 text-ink">{e.created_label} · {e.to_label}{e.author ? ` · ${e.author}` : ''}{e.note ? ` — ${e.note}` : ''}</li>)}
              </ul>
            </Card>
          )}
              </div>
            </details>
          )}
        </>
      )}
      {asking && (
        <ReasonModal title={LABELS[asking]} confirmLabel={asking === 'reopen' ? 'Reabrir' : 'Devolver'} tone={asking === 'reopen' ? 'danger' : 'primary'}
          description={asking === 'reopen' ? 'O mês volta para conferência; a versão atual fica guardada e o próximo encerramento gera uma nova.' : 'O mês volta para "encerrado" com a sua observação.'}
          onConfirm={(note) => act.mutateAsync({ action: asking, note })} onClose={() => setAsking(null)} />
      )}
    </div>
  )
}

type Export = {
  id: string; version: number; status: string; status_label: string; size_label: string | null; sha256: string | null; files: number | null; omitted: number | null
  error: string | null; error_label: string | null; created_label: string; expires_label: string; download_url: string | null; superseded: boolean; include_counterparty_documents: boolean
}
type ExportMeta = { can_request: boolean; can_include_documents: boolean; dataset_missing: boolean }

/** Pacote do contador (1.31): gerado no servidor a partir da versão encerrada; link vale 15 minutos. */
function PackageBox({ orgId, qs }: { orgId: string; qs: string }) {
  const qc = useQueryClient()
  const q = useQuery({
    queryKey: ['accounting-exports', orgId, qs], retry: false,
    queryFn: () => api.get<{ data: Export[]; meta: ExportMeta }>(`/organizations/${orgId}/accounting/exports?${qs}`),
    refetchInterval: (query) => (query.state.data?.data.some((e) => e.status === 'queued' || e.status === 'running') ? 3000 : false),
  })
  const params = new URLSearchParams(qs)
  const [withDocs, setWithDocs] = useState(false)
  const make = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/accounting/exports`, { fiscal_entity_id: params.get('fiscal_entity_id'), month: params.get('month'), include_counterparty_documents: withDocs }),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ['accounting-exports', orgId] }),
  })
  if (q.error instanceof ApiError && q.error.status === 403) return null
  return (
    <Card className="flex flex-col gap-3 p-4">
      <div className="flex flex-wrap items-center gap-3">
        <h3 className="flex-1 font-semibold text-ink">Pacote do contador (ZIP)</h3>
        {q.data?.meta.can_request && <Button variant="secondary" loading={make.isPending} onClick={() => make.mutate()}>Gerar pacote</Button>}
      </div>
      <p className="text-sm text-muted">Sai dos dados congelados no encerramento: pagamentos e cadastros alterados depois não mudam o pacote. DRE em PDF, planilhas CSV e XLSX, comprovantes conferidos pelo SHA-256, a fotografia do encerramento e o manifesto. Fica disponível por 30 dias.</p>
      {q.data?.meta.dataset_missing && <Notice>Este encerramento é anterior aos dados congelados do pacote. Reabra e encerre o mês de novo para gerar.</Notice>}
      {q.data?.meta.can_request && q.data.meta.can_include_documents && (
        <Switch label="Incluir CPF/CNPJ das contrapartes" description="Só quando o contador precisar para a escrituração. Fica registrado na auditoria." checked={withDocs} onChange={setWithDocs} />
      )}
      {(q.error || make.error) && <ErrorAlert error={q.error ?? make.error} />}
      {(q.data?.data ?? []).map((e) => (
        <div key={e.id} className="flex flex-wrap items-center gap-3 rounded-xl border border-line p-3 text-sm">
          <Badge tone={e.status === 'ready' ? 'success' : e.status === 'failed' ? 'danger' : 'warn'}>{e.status_label}</Badge>
          {e.superseded && <Badge tone="neutral">Versão substituída</Badge>}
          {e.include_counterparty_documents && <Badge tone="brand">Com CPF/CNPJ</Badge>}
          <span className="text-ink">v{e.version} · {e.created_label}{e.size_label ? ` · ${e.size_label}` : ''}{e.files ? ` · ${e.files} arquivo(s)` : ''}{e.omitted ? ` · ${e.omitted} omitido(s)` : ''}</span>
          <span className="text-muted">até {e.expires_label}</span>
          {e.download_url && <a href={e.download_url} download className="ml-auto inline-flex items-center gap-1 font-medium text-ink underline"><Download className="size-4" aria-hidden />Baixar ZIP</a>}
          {e.error_label && <span className="w-full text-danger">{e.error_label}</span>}
          {e.sha256 && <span className="w-full truncate font-mono text-[11px] text-muted" title="SHA-256 do ZIP">{e.sha256}</span>}
        </div>
      ))}
    </Card>
  )
}
