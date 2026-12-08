import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CloudOff, KeyRound, MonitorSmartphone, RefreshCw, ShieldAlert } from 'lucide-react'
import { useEffect, useState } from 'react'
import { Link } from 'react-router'
import { toast } from 'sonner'
import { ApiError, api } from '../api/client'
import { useCurrentOrg } from '../auth/session'
import { ConfirmDialog, Modal } from '../components/overlay'
import { Badge, Button, Card, ErrorAlert, PageHeader, SelectField, Skeleton, TextField } from '../components/ui'
import { errorMessage } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'
import { cryptoAvailable, getDevice, getEvents, getGrant, refreshGrant, registerDevice } from '../lib/offline/device'
import type { LocalDevice, OfflineGrant } from '../lib/offline/types'

type DeviceRow = { id: string; name: string; unit: { id: string; name: string }; status: string; status_label: string; registered_by: string | null; registered_label: string; last_sync_label: string | null; allowed_actions: string[] }
type ReviewRow = { id: string; seq: number; type_label: string; device: string; operator: string | null; status_label: string; flagged: boolean; code: string | null; message: string | null; when_label: string | null; received_label: string; summary: string }
type Response = { data: { pin_set: boolean; units: { id: string; name: string }[]; devices: DeviceRow[]; review: ReviewRow[]; allowed_actions: string[]; limits: { grant_hours: number; max_payment_label: string } } }

/** Configurações da contingência offline (1.9). */
export function OfflineSettingsPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  useDocumentTitle('Contingência offline')
  const key = ['offline', org.id]
  const q = useQuery({ queryKey: key, queryFn: () => api.get<Response>(`/organizations/${org.id}/offline`) })
  const refresh = () => void client.invalidateQueries({ queryKey: key })
  const [local, setLocal] = useState<{ device: LocalDevice | null; grant: OfflineGrant | null; pending: number } | null>(null)
  const loadLocal = async () => setLocal({ device: (await getDevice()) ?? null, grant: (await getGrant()) ?? null, pending: (await getEvents()).filter((e) => e.status === 'pending').length })
  useEffect(() => { const id = window.setTimeout(() => void loadLocal(), 0); return () => window.clearTimeout(id) }, [])
  const [revoking, setRevoking] = useState<DeviceRow | null>(null)
  const [resolving, setResolving] = useState<ReviewRow | null>(null)
  const data = q.data?.data
  const manage = data?.allowed_actions.includes('register')
  const localHere = local?.device && local.device.orgId === org.id ? local.device : null

  const grant = useMutation({ mutationFn: refreshGrant, onSuccess: () => { toast.success('Autorização atualizada.'); void loadLocal() }, onError: (e) => toast.error(errorMessage(e)) })
  const revoke = useMutation({
    mutationFn: (id: string) => api.post(`/organizations/${org.id}/offline/devices/${id}/revoke`),
    onSuccess: () => { toast.success('Aparelho revogado.'); setRevoking(null); refresh() },
  })

  return (
    <>
      <PageHeader title="Contingência offline" description={`Quando a internet cair, a recepção continua num aparelho cadastrado. Tudo é conferido pelo servidor quando a internet volta. Autorização de ${data?.limits.grant_hours ?? 8} h; teto por pagamento ${data?.limits.max_payment_label ?? ''}.`}
        action={<Link to="/contingencia" className="inline-flex min-h-10 items-center gap-2 rounded-xl bg-brand px-4 font-semibold text-on-brand"><CloudOff className="size-4" aria-hidden /> Abrir modo contingência</Link>} />
      {q.isPending ? <Skeleton className="h-64 w-full rounded-2xl" /> : q.error ? <ErrorAlert error={q.error} /> : data && (
        <div className="flex flex-col gap-6">
          <div className="grid gap-4 lg:grid-cols-2">
            <PinCard orgId={org.id} pinSet={data.pin_set} onSaved={refresh} />
            <Card className="flex flex-col gap-3 p-5">
              <h2 className="flex items-center gap-2 font-semibold text-ink"><MonitorSmartphone className="size-5" aria-hidden /> Este aparelho</h2>
              {!cryptoAvailable() ? <p className="text-sm text-danger">Navegador sem WebCrypto/IndexedDB em conexão segura: não pode ser aparelho de contingência.</p>
                : localHere ? (
                  <>
                    <p className="text-sm text-muted">Cadastrado como <strong className="text-ink">{localHere.name}</strong> em {localHere.unitName}.{localHere.blocked ? ` ${localHere.blocked}` : ''}</p>
                    <p className="text-sm text-muted">{local?.grant ? `Autorização válida até ${local.grant.grant.expires_label}.` : 'Sem autorização para hoje.'} {local?.pending ? `${local.pending} registro(s) aguardando sincronização.` : ''}</p>
                    <Button variant="secondary" icon={<RefreshCw className="size-4" aria-hidden />} loading={grant.isPending} onClick={() => grant.mutate()}>Atualizar autorização</Button>
                  </>
                ) : manage ? <RegisterHere orgId={org.id} units={data.units} onDone={() => { void loadLocal(); refresh() }} />
                  : <p className="text-sm text-muted">Este aparelho não está cadastrado. A gerência cadastra o aparelho da recepção.</p>}
            </Card>
          </div>

          {data.devices.length > 0 && (
            <section>
              <h2 className="mb-2 text-sm font-semibold text-muted">Aparelhos cadastrados</h2>
              <Card><ul className="divide-y divide-line">
                {data.devices.map((d) => (
                  <li key={d.id} className="flex flex-wrap items-center gap-3 p-3 sm:px-4">
                    <div className="min-w-0 flex-1">
                      <p className="font-medium text-ink">{d.name} · {d.unit.name}</p>
                      <p className="text-sm text-muted">cadastrado {d.registered_label}{d.registered_by ? ` por ${d.registered_by}` : ''}{d.last_sync_label ? ` · última sincronização ${d.last_sync_label}` : ''}</p>
                    </div>
                    <Badge tone={d.status === 'active' ? 'success' : d.status === 'blocked' ? 'danger' : 'neutral'}>{d.status_label}</Badge>
                    {d.allowed_actions.includes('revoke') && <Button size="sm" variant="ghost" onClick={() => setRevoking(d)}>Revogar</Button>}
                  </li>
                ))}
              </ul></Card>
            </section>
          )}

          {data.allowed_actions.includes('review') && (
            <section>
              <h2 className="mb-2 flex items-center gap-2 text-sm font-semibold text-muted"><ShieldAlert className="size-4" aria-hidden /> Revisão do que foi feito offline <Badge tone={data.review.length ? 'warn' : 'success'}>{data.review.length}</Badge></h2>
              <Card>
                {data.review.length === 0 ? <p className="p-4 text-sm text-muted">Nada pendente. O caixa só fecha sem revisão pendente.</p> : (
                  <ul className="divide-y divide-line">
                    {data.review.map((r) => (
                      <li key={r.id} className="flex flex-wrap items-center gap-3 p-3 sm:px-4">
                        <div className="min-w-0 flex-1">
                          <p className="text-ink">{r.summary} <span className="text-muted">· {r.device} · {r.operator ?? 'operador desconhecido'} · {r.when_label ?? r.received_label}</span></p>
                          <p className="text-sm text-warn">{r.message}</p>
                        </div>
                        <Badge tone={r.flagged && r.status_label.startsWith('Aplicado') ? 'warn' : 'danger'}>{r.status_label}</Badge>
                        <Button size="sm" variant="secondary" onClick={() => setResolving(r)}>Resolver</Button>
                      </li>
                    ))}
                  </ul>
                )}
              </Card>
            </section>
          )}
        </div>
      )}
      <ConfirmDialog open={!!revoking} onOpenChange={(o) => !o && setRevoking(null)} title="Revogar aparelho?" description="Ele deixa de sincronizar. Registros ainda não enviados por ele não serão aceitos."
        confirmLabel="Revogar" loading={revoke.isPending} onConfirm={() => revoking && revoke.mutate(revoking.id)} />
      {resolving && <ResolveDialog orgId={org.id} row={resolving} onClose={() => setResolving(null)} onDone={() => { setResolving(null); refresh() }} />}
    </>
  )
}

function PinCard({ orgId, pinSet, onSaved }: { orgId: string; pinSet: boolean; onSaved: () => void }) {
  const [pin, setPin] = useState('')
  const save = useMutation({
    mutationFn: () => api.put(`/organizations/${orgId}/offline/pin`, { pin }),
    onSuccess: () => { setPin(''); toast.success('PIN offline salvo. Atualize a autorização do aparelho.'); onSaved() },
  })
  return (
    <Card className="flex flex-col gap-3 p-5">
      <h2 className="flex items-center gap-2 font-semibold text-ink"><KeyRound className="size-5" aria-hidden /> Meu PIN offline {pinSet && <Badge tone="success">definido</Badge>}</h2>
      <p className="text-sm text-muted">Identifica você no modo contingência. Use de 4 a 6 números, sem sequência. Não é a sua senha.</p>
      <div className="flex items-end gap-2">
        <div className="flex-1"><TextField label={pinSet ? 'Novo PIN' : 'PIN'} type="password" inputMode="numeric" autoComplete="new-password" maxLength={6} value={pin}
          onChange={(e) => setPin(e.target.value.replace(/\D/g, ''))} error={save.error instanceof ApiError ? (save.error.fields.pin ?? save.error.message) : undefined} /></div>
        <Button loading={save.isPending} disabled={pin.length < 4} onClick={() => save.mutate()}>Salvar</Button>
      </div>
    </Card>
  )
}

function RegisterHere({ orgId, units, onDone }: { orgId: string; units: { id: string; name: string }[]; onDone: () => void }) {
  const [unitId, setUnitId] = useState(units[0]?.id ?? '')
  const [name, setName] = useState('Recepção')
  const reg = useMutation({
    mutationFn: async () => {
      const unit = units.find((u) => u.id === unitId)!
      await registerDevice(orgId, unit, name)
      await refreshGrant().catch(() => undefined)
    },
    onSuccess: () => { toast.success('Aparelho pronto para contingência.'); onDone() },
    onError: (e) => toast.error(errorMessage(e)),
  })
  return (
    <div className="flex flex-col gap-3">
      <p className="text-sm text-muted">Use o aparelho que fica na recepção. Ele passa a ser a autoridade da fila durante a queda; outro aparelho cadastrado na mesma unidade é revogado.</p>
      {units.length > 1 && <SelectField label="Unidade" value={unitId} onChange={(e) => setUnitId(e.target.value)}>{units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}</SelectField>}
      <TextField label="Nome do aparelho" maxLength={60} value={name} onChange={(e) => setName(e.target.value)} />
      <Button loading={reg.isPending} disabled={name.trim().length < 2 || !unitId} onClick={() => reg.mutate()}>Usar este aparelho como contingência</Button>
    </div>
  )
}

function ResolveDialog({ orgId, row, onClose, onDone }: { orgId: string; row: ReviewRow; onClose: () => void; onDone: () => void }) {
  const [note, setNote] = useState('')
  const resolve = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/offline/events/${row.id}/resolve`, { note }),
    onSuccess: () => { toast.success('Marcado como resolvido.'); onDone() },
  })
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Resolver registro offline" description={`${row.summary}: ${row.message ?? ''} Resolver não aplica nada: se for preciso, refaça pelas telas normais.`}>
      <div className="flex flex-col gap-4">
        <ErrorAlert error={resolve.error} />
        <TextField label="Nota" maxLength={200} hint="O que foi feito. Fica no histórico." value={note} onChange={(e) => setNote(e.target.value)} />
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Voltar</Button><Button loading={resolve.isPending} disabled={note.trim().length < 3} onClick={() => resolve.mutate()}>Resolver</Button></div>
      </div>
    </Modal>
  )
}
