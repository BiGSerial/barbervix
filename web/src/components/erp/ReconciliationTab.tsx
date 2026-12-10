import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, FileUp, Undo2 } from 'lucide-react'
import { useRef, useState } from 'react'
import { ApiError, api } from '../../api/client'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, SelectField, TextField } from '../ui'
import { cx } from '../../lib/cx'
import { Notice, ReasonModal, Stat } from './common'

type Suggestion = { entry_id: string; days: number; confidence: 'high' | 'medium' }
type Line = { id: string; date_label: string; amount_cents: number; amount_label: string; description: string; reference: string | null; status: 'pending' | 'matched' | 'ignored'; ignore_reason: string | null; match_id: string | null; suggestions: Suggestion[]; allowed_actions: ('match' | 'ignore' | 'restore' | 'undo')[] }
type Entry = { id: string; date_label: string; amount_cents: number; amount_label: string; description: string; nature_label: string }
type Import = { id: string; format: string; status: string; status_label: string; period_label: string; account_ref: string | null; account_mismatch: boolean; lines_count: number; duplicates_count: number; credits_label: string; debits_label: string; created_label: string; lines: { date_label: string; amount_label: string; description: string; duplicate: boolean }[] | null }
type Res = { data: { lines: Line[]; entries: Entry[]; summary: { pending: number; matched: number; ignored: number; statement_net_label: string; ledger_net_label: string }; imports: Import[] }; meta: { month: string; can_manage: boolean; notice: string } }
type Mapping = { date: string; description: string; amount: string; debit: string; credit: string; reference: string; date_format: string; has_header: boolean }

type Setup = { financial_accounts: { id: string; kind: string; name: string; account_hint: string | null; active: boolean }[] }

/** Mesma consulta (e cache) de Contas e plano. */
function useFinanceSetup(orgId: string) {
  return useQuery({ queryKey: ['finance-setup', orgId], queryFn: () => api.get<{ data: Setup }>(`/organizations/${orgId}/finance/setup`).then((r) => r.data) })
}

const brl = (cents: number) => (cents / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })

/** Conciliação (1.28): importa o extrato, confere com os lançamentos e registra a decisão. O servidor valida somas e estados. */
export function ReconciliationTab({ orgId }: { orgId: string }) {
  const qc = useQueryClient()
  const setup = useFinanceSetup(orgId)
  const accounts = (setup.data?.financial_accounts ?? []).filter((a) => a.active && a.kind !== 'cash_drawer')
  const [accountId, setAccountId] = useState('')
  const [month, setMonth] = useState(() => new Date().toLocaleDateString('sv-SE').slice(0, 7))
  const account = accountId || accounts[0]?.id || ''
  const key = ['reconciliation', orgId, account, month]
  const q = useQuery({ queryKey: key, enabled: account !== '', queryFn: () => api.get<Res>(`/organizations/${orgId}/finance/reconciliation?financial_account_id=${account}&month=${month}`) })
  const refresh = () => qc.invalidateQueries({ queryKey: ['reconciliation', orgId] })
  const [lines, setLines] = useState<string[]>([])
  const [entries, setEntries] = useState<string[]>([])
  const [justification, setJustification] = useState('')
  const [reasonFor, setReasonFor] = useState<null | { kind: 'ignore' | 'undo'; line: Line }>(null)
  const match = useMutation({
    mutationFn: (body: { line_ids: string[]; entry_ids: string[]; adjustment?: { description: string } }) => api.post(`/organizations/${orgId}/finance/reconciliation/matches`, { financial_account_id: account, ...body }),
    onSuccess: () => { setLines([]); setEntries([]); setJustification(''); void refresh(); void qc.invalidateQueries({ queryKey: ['finance-dre'] }) },
  })
  const restore = useMutation({ mutationFn: (id: string) => api.post(`/organizations/${orgId}/finance/reconciliation/lines/${id}/restore`), onSuccess: () => void refresh() })
  const d = q.data?.data
  const selectedLines = d?.lines.filter((l) => lines.includes(l.id)) ?? []
  const selectedEntries = d?.entries.filter((e) => entries.includes(e.id)) ?? []
  // só para orientar a seleção; quem decide se bate é o servidor
  const diff = selectedLines.reduce((s, l) => s + l.amount_cents, 0) - selectedEntries.reduce((s, e) => s + e.amount_cents, 0)
  const unbalanced = match.error instanceof ApiError && match.error.code === 'match_unbalanced'
  const toggle = (list: string[], set: (v: string[]) => void, id: string) => set(list.includes(id) ? list.filter((x) => x !== id) : [...list, id])

  if (setup.isPending) return <ListSkeleton />
  if (accounts.length === 0) return <EmptyState icon={<FileUp className="size-6" />} title="Nenhuma conta bancária cadastrada" description="Cadastre a conta em Contas e plano para importar o extrato." />

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-end gap-3">
        <div className="w-64"><SelectField label="Conta" value={account} onChange={(e) => { setAccountId(e.target.value); setLines([]); setEntries([]) }}>
          {accounts.map((a) => <option key={a.id} value={a.id}>{a.name}{a.account_hint ? ` · final ${a.account_hint}` : ''}</option>)}
        </SelectField></div>
        <div className="w-44"><TextField label="Mês" type="month" value={month} onChange={(e) => e.target.value && setMonth(e.target.value)} /></div>
      </div>
      {q.data && <Notice tone="info">{q.data.meta.notice}</Notice>}
      {q.error && <ErrorAlert error={q.error} />}
      {q.data?.meta.can_manage && <ImportBox orgId={orgId} accountId={account} onDone={() => void refresh()} />}
      {q.isPending ? <ListSkeleton /> : d && (
        <>
          <div className="grid gap-3 grid-cols-[repeat(auto-fit,minmax(12rem,1fr))]">
            <Stat label="Pendentes" value={String(d.summary.pending)} tone={d.summary.pending > 0 ? 'warn' : 'success'} />
            <Stat label="Conferidas" value={String(d.summary.matched)} />
            <Stat label="Ignoradas" value={String(d.summary.ignored)} />
            <Stat label="Extrato no mês" value={d.summary.statement_net_label} />
            <Stat label="Registro no mês" value={d.summary.ledger_net_label} />
          </div>
          <div className="grid gap-4 lg:grid-cols-2">
            <Card className="p-0">
              <h3 className="px-4 pt-3 font-semibold text-ink">Extrato</h3>
              {d.lines.length === 0 ? <p className="p-4 text-sm text-muted">Nenhuma linha importada neste mês.</p> : (
                <ul className="divide-y divide-line text-sm">
                  {d.lines.map((l) => (
                    <li key={l.id} className={cx('flex flex-wrap items-center gap-2 px-4 py-2', lines.includes(l.id) && 'bg-surface-2')}>
                      {l.allowed_actions.includes('match') && <input type="checkbox" aria-label={`Selecionar ${l.description}`} checked={lines.includes(l.id)} onChange={() => toggle(lines, setLines, l.id)} />}
                      <span className="w-20 tabular-nums text-muted">{l.date_label}</span>
                      <span className="min-w-0 flex-1 truncate text-ink" title={l.description}>{l.description}</span>
                      <span className={cx('tabular-nums', l.amount_cents < 0 ? 'text-danger' : 'text-ink')}>{l.amount_label}</span>
                      {l.status === 'matched' && <Badge tone="success">Conferida</Badge>}
                      {l.status === 'ignored' && <Badge tone="neutral" >Ignorada: {l.ignore_reason}</Badge>}
                      {l.allowed_actions.includes('match') && l.suggestions[0] && (
                        <Button size="sm" variant={l.suggestions[0].confidence === 'high' ? 'primary' : 'secondary'} icon={<Check className="size-4" aria-hidden />}
                          onClick={() => match.mutate({ line_ids: [l.id], entry_ids: [l.suggestions[0].entry_id] })}>
                          Conferir com {d.entries.find((e) => e.id === l.suggestions[0].entry_id)?.description ?? 'sugestão'}
                        </Button>
                      )}
                      {l.allowed_actions.includes('ignore') && <Button size="sm" variant="ghost" onClick={() => setReasonFor({ kind: 'ignore', line: l })}>Ignorar</Button>}
                      {l.allowed_actions.includes('restore') && <Button size="sm" variant="ghost" onClick={() => restore.mutate(l.id)}>Voltar a pendente</Button>}
                      {l.allowed_actions.includes('undo') && <Button size="sm" variant="ghost" icon={<Undo2 className="size-4" aria-hidden />} onClick={() => setReasonFor({ kind: 'undo', line: l })}>Desfazer</Button>}
                    </li>
                  ))}
                </ul>
              )}
            </Card>
            <Card className="p-0">
              <h3 className="px-4 pt-3 font-semibold text-ink">Lançamentos ainda não conferidos</h3>
              {d.entries.length === 0 ? <p className="p-4 text-sm text-muted">Tudo conferido.</p> : (
                <ul className="divide-y divide-line text-sm">
                  {d.entries.map((e) => (
                    <li key={e.id} className={cx('flex items-center gap-2 px-4 py-2', entries.includes(e.id) && 'bg-surface-2')}>
                      {q.data?.meta.can_manage && <input type="checkbox" aria-label={`Selecionar ${e.description}`} checked={entries.includes(e.id)} onChange={() => toggle(entries, setEntries, e.id)} />}
                      <span className="w-20 tabular-nums text-muted">{e.date_label}</span>
                      <span className="min-w-0 flex-1 truncate text-ink" title={`${e.nature_label} · ${e.description}`}>{e.description}</span>
                      <span className={cx('tabular-nums', e.amount_cents < 0 ? 'text-danger' : 'text-ink')}>{e.amount_label}</span>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
          </div>
          {lines.length > 0 && (
            <Card className="flex flex-wrap items-end gap-3">
              <p className="text-sm text-ink">{lines.length} linha(s) × {entries.length} lançamento(s) · diferença {brl(diff)}</p>
              {(diff !== 0 || unbalanced) && <div className="min-w-64 flex-1"><TextField label="Justificativa da diferença (tarifa, juros…)" value={justification} maxLength={120} onChange={(e) => setJustification(e.target.value)} hint="A diferença vira lançamento de despesa ou receita financeira." /></div>}
              <Button loading={match.isPending} onClick={() => match.mutate({ line_ids: lines, entry_ids: entries, ...(justification ? { adjustment: { description: justification } } : {}) })}>Confirmar conferência</Button>
            </Card>
          )}
          {match.error && <ErrorAlert error={match.error} />}
          {d.imports.length > 0 && (
            <Card className="p-0">
              <h3 className="px-4 pt-3 font-semibold text-ink">Importações</h3>
              <ul className="divide-y divide-line text-sm">
                {d.imports.map((i) => <li key={i.id} className="flex flex-wrap gap-2 px-4 py-2 text-ink"><span>{i.created_label}</span><span>{i.format}</span><span>{i.period_label}</span><span>{i.lines_count} linha(s){i.duplicates_count ? `, ${i.duplicates_count} repetida(s)` : ''}</span><Badge tone={i.status === 'confirmed' ? 'success' : i.status === 'preview' ? 'warn' : 'neutral'}>{i.status_label}</Badge></li>)}
              </ul>
            </Card>
          )}
        </>
      )}
      {reasonFor && (
        <ReasonModal title={reasonFor.kind === 'ignore' ? 'Ignorar linha do extrato' : 'Desfazer conferência'} confirmLabel={reasonFor.kind === 'ignore' ? 'Ignorar' : 'Desfazer'}
          description={reasonFor.kind === 'undo' ? 'As linhas voltam a pendentes; a tarifa/diferença lançada na conferência é estornada.' : undefined}
          onConfirm={(reason) => (reasonFor.kind === 'ignore'
            ? api.post(`/organizations/${orgId}/finance/reconciliation/lines/${reasonFor.line.id}/ignore`, { reason })
            : api.post(`/organizations/${orgId}/finance/reconciliation/matches/${reasonFor.line.match_id}/undo`, { reason })).then(() => refresh())}
          onClose={() => setReasonFor(null)} />
      )}
    </div>
  )
}

function ImportBox({ orgId, accountId, onDone }: { orgId: string; accountId: string; onDone: () => void }) {
  const input = useRef<HTMLInputElement>(null)
  const [file, setFile] = useState<File | null>(null)
  const [mapping, setMapping] = useState<Mapping | null>(null)
  const [headers, setHeaders] = useState<string[]>([])
  const [preview, setPreview] = useState<Import | null>(null)
  const send = useMutation({
    mutationFn: (args: { f: File; m: Mapping | null }) => {
      const form = new FormData()
      form.append('financial_account_id', accountId)
      form.append('file', args.f)
      if (args.m) Object.entries(args.m).forEach(([k, v]) => { if (v !== '') form.append(`mapping[${k}]`, typeof v === 'boolean' ? (v ? '1' : '0') : v) })
      return api.upload<{ data: Import }>(`/organizations/${orgId}/finance/reconciliation/imports`, form)
    },
    onSuccess: (r) => { setPreview(r.data); setMapping(null) },
    onError: (e) => {
      if (e instanceof ApiError && e.code === 'mapping_required') {
        const det = e.details as { headers: string[]; guess: Record<string, number | null | string | boolean> }
        const g = (k: string) => (det.guess[k] === null || det.guess[k] === undefined ? '' : String(det.guess[k]))
        setHeaders(det.headers)
        setMapping({ date: g('date'), description: g('description'), amount: det.guess.debit !== null && det.guess.credit !== null ? '' : g('amount'), debit: g('debit'), credit: g('credit'), reference: g('reference'), date_format: 'd/m/Y', has_header: true })
      }
    },
  })
  const decide = useMutation({
    mutationFn: (action: 'confirm' | 'cancel') => api.post(`/organizations/${orgId}/finance/reconciliation/imports/${preview!.id}/${action}`, action === 'confirm' ? { confirm_account: preview!.account_mismatch } : {}),
    onSuccess: () => { setPreview(null); setFile(null); if (input.current) input.current.value = ''; onDone() },
  })
  const col = (label: string, k: keyof Mapping, optional = true) => (
    <SelectField label={label} value={String(mapping?.[k] ?? '')} onChange={(e) => setMapping((m) => (m ? { ...m, [k]: e.target.value } : m))}>
      {optional && <option value="">—</option>}
      {headers.map((h, i) => <option key={`${h}-${i}`} value={String(i)}>{h || `Coluna ${i + 1}`}</option>)}
    </SelectField>
  )
  const showError = send.error && !(send.error instanceof ApiError && send.error.code === 'mapping_required')

  return (
    <Card className="flex flex-col gap-3">
      <div className="flex flex-wrap items-center gap-3">
        <input ref={input} type="file" accept=".ofx,.csv,.txt,.xlsx,.xml" className="sr-only" id="statement-file"
          onChange={(e) => { const f = e.target.files?.[0] ?? null; setFile(f); setPreview(null); setMapping(null); if (f) send.mutate({ f, m: null }) }} />
        <Button variant="secondary" icon={<FileUp className="size-4" aria-hidden />} loading={send.isPending} onClick={() => input.current?.click()}>Importar extrato (OFX, CSV ou XLSX)</Button>
        <span className="text-sm text-muted">{file ? file.name : 'Baixe o extrato no site ou app do banco e envie aqui. Nada é enviado ao banco.'}</span>
      </div>
      {mapping && file && (
        <div className="grid gap-3 sm:grid-cols-4">
          {col('Data', 'date', false)}{col('Descrição', 'description', false)}{col('Valor (com sinal)', 'amount')}{col('Documento', 'reference')}
          {col('Débito', 'debit')}{col('Crédito', 'credit')}
          <SelectField label="Formato da data" value={mapping.date_format} onChange={(e) => setMapping({ ...mapping, date_format: e.target.value })}>
            <option value="d/m/Y">31/12/2027</option><option value="Y-m-d">2027-12-31</option><option value="m/d/Y">12/31/2027</option><option value="d/m/y">31/12/27</option>
          </SelectField>
          <div className="flex items-end"><Button onClick={() => send.mutate({ f: file, m: mapping })} loading={send.isPending}>Ler com estas colunas</Button></div>
        </div>
      )}
      {showError && <ErrorAlert error={send.error} />}
      {preview && (
        <div className="flex flex-col gap-2 rounded-xl border border-line p-3 text-sm">
          <p className="font-semibold text-ink">Prévia · {preview.period_label} · {preview.lines_count} linha(s) · entradas {preview.credits_label} · saídas {preview.debits_label}</p>
          {preview.duplicates_count > 0 && <p className="text-muted">{preview.duplicates_count} linha(s) já importada(s) antes serão descartadas.</p>}
          {preview.account_mismatch && <Notice tone="danger">A conta do arquivo ({preview.account_ref}) não confere com o cadastro. Só confirme se tiver certeza de que é o extrato desta conta.</Notice>}
          <ul className="max-h-48 overflow-auto text-muted">{preview.lines?.map((l, i) => <li key={i} className={cx(l.duplicate && 'line-through')}>{l.date_label} · {l.description} · {l.amount_label}</li>)}</ul>
          <div className="flex gap-2">
            <Button onClick={() => decide.mutate('confirm')} loading={decide.isPending}>Confirmar importação</Button>
            <Button variant="secondary" onClick={() => decide.mutate('cancel')}>Cancelar</Button>
          </div>
          {decide.error && <ErrorAlert error={decide.error} />}
        </div>
      )}
    </Card>
  )
}
