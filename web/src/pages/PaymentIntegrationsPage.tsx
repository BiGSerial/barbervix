import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CreditCard, Link2, Link2Off, RefreshCw, Store } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { ApiError, api } from '../api/client'
import { useCurrentOrg } from '../auth/session'
import { Modal } from '../components/overlay'
import { Badge, Button, Card, ErrorAlert, ListSkeleton, Loading, PageHeader, SelectField, TextField } from '../components/ui'
import { useDocumentTitle } from '../lib/hooks'

type Terminal = { id: string; label: string; external_id: string; unit_id: string | null; status: string; status_label: string; operating_mode: string | null }
type Integration = {
  provider: string; enabled: boolean; environment: string; channels: string[]; notice: string
  account: { id: string; status: string; external_user_id: string; live_mode: boolean | null; expires_at: string | null; last_error: string | null } | null
  terminals: Terminal[]; units: { id: string; name: string; pos: string | null }[]
  allowed_actions: ('connect' | 'disconnect' | 'sync_terminals' | 'bind_terminal' | 'bind_unit')[]
}

/** Organização que iniciou o OAuth: o retorno do Mercado Pago chega num endereço fixo, sem o id na URL. */
const PENDING_ORG = 'barbervix:mp-oauth-org'

/**
 * Maquininhas e Pix (1.33b). Liga a conta Mercado Pago DA BARBEARIA (OAuth). O dinheiro vai direto
 * para essa conta; o BarberVix não recebe, não guarda e não repassa valores. Tudo decidido no servidor.
 */
export function PaymentIntegrationsPage() {
  const org = useCurrentOrg()!
  const qc = useQueryClient()
  useDocumentTitle('Maquininhas e Pix')
  const key = ['payment-integrations', org.id]
  const info = useQuery({ queryKey: key, queryFn: () => api.get<{ data: Integration }>(`/organizations/${org.id}/payment-integrations/mercadopago`) })
  const d = info.data?.data
  const base = `/organizations/${org.id}/payment-integrations/mercadopago`
  const set = (r: { data: Integration }) => qc.setQueryData(key, r)
  const onError = (e: unknown) => toast.error(e instanceof ApiError ? e.message : 'Não foi possível concluir.')
  const [disconnecting, setDisconnecting] = useState(false)
  const [reason, setReason] = useState('')
  const [unitFor, setUnitFor] = useState<string | null>(null)

  const connect = useMutation({
    mutationFn: () => api.post<{ data: { authorization_url: string } }>(`${base}/connect`),
    onSuccess: (r) => { sessionStorage.setItem(PENDING_ORG, org.id); window.location.assign(r.data.authorization_url) },
    onError,
  })
  const sync = useMutation({ mutationFn: () => api.post<{ data: Integration }>(`${base}/terminals/sync`), onSuccess: (r) => { set(r); toast.success('Lista de maquininhas atualizada.') }, onError })
  const bind = useMutation({
    mutationFn: (v: { id: string; unit_id: string | null; label: string }) => api.put<{ data: Integration }>(`${base}/terminals/${v.id}`, { unit_id: v.unit_id, label: v.label }),
    onSuccess: set, onError,
  })
  const disconnect = useMutation({
    mutationFn: () => api.post<{ data: Integration }>(`${base}/disconnect`, { reason }),
    onSuccess: (r) => { set(r); setDisconnecting(false); toast.success('Conta desconectada.') }, onError,
  })

  const can = (a: Integration['allowed_actions'][number]) => d?.allowed_actions.includes(a) ?? false
  return (
    <>
      <PageHeader title="Maquininhas e Pix" description="Cobrança pela conta Mercado Pago da própria barbearia: maquininha Point, QR Code no balcão e Pix copia e cola." />
      {info.isPending ? <ListSkeleton /> : info.error ? <ErrorAlert error={info.error} /> : d && (
        <div className="flex flex-col gap-6">
          <Card className="flex flex-col gap-3 p-5">
            <div className="flex flex-wrap items-center gap-2">
              <CreditCard className="size-5 text-brand-text" aria-hidden />
              <h2 className="flex-1 font-semibold text-ink">Conta Mercado Pago</h2>
              <Badge tone={d.environment === 'production' ? 'brand' : 'warn'}>{d.environment === 'production' ? 'Produção' : 'Teste (sandbox)'}</Badge>
              {d.account && <Badge tone={d.account.status === 'active' ? 'success' : 'danger'}>{d.account.status === 'active' ? 'Conectada' : d.account.status === 'expired' ? 'Autorização vencida' : 'Desconectada'}</Badge>}
            </div>
            <p className="text-sm text-muted">{d.notice}</p>
            {!d.enabled ? (
              <p role="status" className="rounded-xl bg-surface-2 p-3 text-sm text-muted">A integração está desligada neste servidor. Quem administra a instalação liga as chaves do Mercado Pago (ver manual de implantação).</p>
            ) : (
              <>
                {d.account && <p className="text-sm text-ink">Conta nº <span className="font-mono">{d.account.external_user_id}</span>{d.account.expires_at ? ` · autorização até ${new Date(d.account.expires_at).toLocaleDateString('pt-BR')}` : ''}{d.account.last_error ? ` · ${d.account.last_error}` : ''}</p>}
                <p className="text-sm text-muted">Canais ligados: {d.channels.length ? d.channels.map((c) => ({ point: 'Maquininha', qr: 'QR Code', pix: 'Pix' })[c] ?? c).join(', ') : 'nenhum'}.</p>
                <div className="flex flex-wrap gap-2">
                  {can('connect') && <Button icon={<Link2 className="size-4" aria-hidden />} loading={connect.isPending} onClick={() => connect.mutate()}>Conectar conta Mercado Pago</Button>}
                  {can('sync_terminals') && <Button variant="secondary" icon={<RefreshCw className="size-4" aria-hidden />} loading={sync.isPending} onClick={() => sync.mutate()}>Atualizar maquininhas</Button>}
                  {can('disconnect') && <Button variant="secondary" icon={<Link2Off className="size-4" aria-hidden />} onClick={() => setDisconnecting(true)}>Desconectar</Button>}
                </div>
              </>
            )}
          </Card>

          {d.account?.status === 'active' && (
            <>
              <Card className="flex flex-col gap-3 p-5">
                <h2 className="font-semibold text-ink">Maquininhas</h2>
                <p className="text-sm text-muted">Ligue cada maquininha a uma unidade. Ela passa para o modo PDV e recebe uma cobrança por vez; as demais esperam na fila.</p>
                {d.terminals.length === 0 ? <p className="text-sm text-muted">Nenhuma maquininha encontrada nesta conta. Toque em “Atualizar maquininhas”.</p> : (
                  <ul className="flex flex-col divide-y divide-border">
                    {d.terminals.map((t) => <TerminalRow key={t.id} t={t} units={d.units} busy={bind.isPending} onSave={(unit_id, label) => bind.mutate({ id: t.id, unit_id, label })} />)}
                  </ul>
                )}
              </Card>
              <Card className="flex flex-col gap-3 p-5">
                <h2 className="font-semibold text-ink">QR Code no balcão</h2>
                <p className="text-sm text-muted">Cada unidade precisa de uma loja e um caixa na conta para gerar o QR da cobrança.</p>
                <ul className="flex flex-col divide-y divide-border">
                  {d.units.map((u) => (
                    <li key={u.id} className="flex flex-wrap items-center gap-2 py-2">
                      <Store className="size-4 text-muted" aria-hidden />
                      <span className="flex-1 text-ink">{u.name}</span>
                      {u.pos ? <Badge tone="success">Caixa {u.pos}</Badge> : can('bind_unit') && <Button size="sm" variant="secondary" onClick={() => setUnitFor(u.id)}>Criar loja e caixa</Button>}
                    </li>
                  ))}
                </ul>
              </Card>
            </>
          )}
        </div>
      )}

      <Modal open={disconnecting} onOpenChange={setDisconnecting} title="Desconectar a conta?" description="As cobranças pela operadora param. O caixa manual continua funcionando.">
        <div className="flex flex-col gap-3">
          <TextField label="Motivo" value={reason} onChange={(e) => setReason(e.target.value)} />
          {disconnect.error ? <ErrorAlert error={disconnect.error} /> : null}
          <Button variant="danger" disabled={reason.trim().length < 3} loading={disconnect.isPending} onClick={() => disconnect.mutate()}>Desconectar</Button>
        </div>
      </Modal>
      {unitFor && <UnitBinding orgId={org.id} unitId={unitFor} onClose={() => setUnitFor(null)} onDone={set} />}
    </>
  )
}

function TerminalRow({ t, units, busy, onSave }: { t: Terminal; units: Integration['units']; busy: boolean; onSave: (unit: string | null, label: string) => void }) {
  const [unit, setUnit] = useState(t.unit_id ?? '')
  const [label, setLabel] = useState(t.label)
  const changed = unit !== (t.unit_id ?? '') || label !== t.label
  return (
    <li className="flex flex-wrap items-end gap-2 py-3">
      <div className="min-w-40 flex-1"><TextField label={`Nome (${t.external_id})`} value={label} maxLength={40} onChange={(e) => setLabel(e.target.value)} /></div>
      <div className="w-48"><SelectField label="Unidade" value={unit} onChange={(e) => setUnit(e.target.value)}>
        <option value="">Sem unidade (desligada)</option>
        {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
      </SelectField></div>
      <Badge tone={t.status === 'available' ? 'success' : t.status === 'disabled' ? 'neutral' : 'warn'}>{t.status_label}</Badge>
      <Button size="sm" variant="secondary" disabled={!changed || !label.trim()} loading={busy} onClick={() => onSave(unit || null, label.trim())}>Salvar</Button>
    </li>
  )
}

function UnitBinding({ orgId, unitId, onClose, onDone }: { orgId: string; unitId: string; onClose: () => void; onDone: (r: { data: Integration }) => void }) {
  const [f, setF] = useState({ street_name: '', street_number: '', city_name: '', state_name: '', reference: '' })
  const save = useMutation({
    mutationFn: () => api.post<{ data: Integration }>(`/organizations/${orgId}/payment-integrations/mercadopago/units/${unitId}`, { ...f, reference: f.reference || null }),
    onSuccess: (r) => { onDone(r); onClose(); toast.success('Loja e caixa criados na conta.') },
  })
  const field = (k: keyof typeof f, label: string) => <TextField label={label} value={f[k]} onChange={(e) => setF({ ...f, [k]: e.target.value })} />
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Criar loja e caixa" description="Endereço da unidade, exigido pelo Mercado Pago para a loja.">
      <div className="flex flex-col gap-3">
        {field('street_name', 'Rua')}{field('street_number', 'Número')}{field('city_name', 'Cidade')}{field('state_name', 'Estado')}{field('reference', 'Referência (opcional)')}
        {save.error ? <ErrorAlert error={save.error} /> : null}
        <Button loading={save.isPending} disabled={!f.street_name || !f.street_number || !f.city_name || !f.state_name} onClick={() => save.mutate()}>Criar</Button>
      </div>
    </Modal>
  )
}

/** Retorno do OAuth (endereço fixo cadastrado no Mercado Pago). O código vai para o servidor e some da barra. */
export function PaymentOauthReturnPage() {
  const [params] = useSearchParams()
  const navigate = useNavigate()
  const orgId = sessionStorage.getItem(PENDING_ORG)
  const done = useRef(false)
  const complete = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/payment-integrations/mercadopago/callback`, { state: params.get('state'), code: params.get('code') }),
    onSuccess: () => { sessionStorage.removeItem(PENDING_ORG); toast.success('Conta Mercado Pago conectada.'); navigate(`/o/${orgId}/configuracoes/pagamentos`, { replace: true }) },
  })
  useEffect(() => {
    if (done.current || !orgId || !params.get('code') || !params.get('state')) return
    done.current = true
    window.history.replaceState(null, '', window.location.pathname) // o código não fica no histórico
    complete.mutate()
  }, [orgId, params, complete])
  return (
    <main className="mx-auto flex max-w-md flex-col gap-4 px-5 py-16">
      <h1 className="text-2xl font-semibold text-ink">Conectando o Mercado Pago…</h1>
      {!orgId || (!params.get('code') && !complete.isPending && !complete.isSuccess)
        ? <p className="text-muted">Autorização não concluída. {params.get('error') ? 'O Mercado Pago informou que o acesso foi negado.' : ''} Volte às configurações e tente de novo.</p>
        : complete.error ? <ErrorAlert error={complete.error} /> : <Loading />}
    </main>
  )
}
