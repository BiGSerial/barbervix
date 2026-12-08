import { CloudOff, CloudUpload, Lock, Plus, RefreshCw, UserRound, Wifi } from 'lucide-react'
import { type FormEvent, useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router'
import { toast } from 'sonner'
import { errorMessage } from '../lib/errors'
import { useDocumentTitle, useOnline } from '../lib/hooks'
import { checkPin, cryptoAvailable, dropStaleSnapshot, getDevice, getEvents, getGrant, record, refreshGrant, sync } from '../lib/offline/device'
import { type LocalVisit, project } from '../lib/offline/projection'
import type { LocalDevice, LocalEvent, OfflineGrant, OfflineOperator } from '../lib/offline/types'
import { Modal } from '../components/overlay'
import { Badge, Button, Card, SelectField, TextField } from '../components/ui'
import { BarberVixLogo } from '../components/shell/BarberVixLogo'
import { MoneyField } from '../components/forms'

const money = (c: number) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(c / 100)

/**
 * Modo contingência (1.9): funciona sem internet e sem login. Registra fatos assinados; o servidor
 * revalida tudo ao sincronizar (ADR-0007). Itens novos aparecem como "pendente de confirmação".
 */
export function ContingencyPage() {
  useDocumentTitle('Modo contingência')
  const online = useOnline()
  const [device, setDevice] = useState<LocalDevice | null | undefined>(undefined)
  const [grant, setGrant] = useState<OfflineGrant | null>(null)
  const [events, setEvents] = useState<LocalEvent[]>([])
  const [operator, setOperator] = useState<OfflineOperator | null>(null)
  const [syncing, setSyncing] = useState(false)
  const [needsLogin, setNeedsLogin] = useState(false)
  const [now, setNow] = useState(0)
  const [dialog, setDialog] = useState<null | { kind: 'walk_in' } | { kind: 'call' | 'item' | 'pay'; visit: LocalVisit }>(null)

  const reload = useCallback(async () => {
    await dropStaleSnapshot()
    setDevice((await getDevice()) ?? null)
    setGrant((await getGrant()) ?? null)
    setEvents(await getEvents())
    setNow(Date.now())
  }, [])

  useEffect(() => { const id = window.setTimeout(() => void reload(), 0); return () => window.clearTimeout(id) }, [reload])

  const pending = events.filter((e) => e.status === 'pending')
  const reviewed = events.filter((e) => e.status === 'rejected' || e.flagged)

  const runSync = useCallback(async (silent = false) => {
    setSyncing(true)
    try {
      const r = await sync()
      setNeedsLogin(!!r.needsLogin)
      if (r.blocked) toast.error(r.blocked)
      else if (r.applied + r.rejected > 0) {
        toast[r.rejected ? 'warning' : 'success'](`${r.applied} confirmado(s)${r.rejected ? `, ${r.rejected} enviado(s) para revisão da gerência` : ''}.`)
      }
      if (!r.needsLogin && !r.blocked) await refreshGrant().catch(() => undefined)
    } catch (e) {
      if (!silent) toast.error(errorMessage(e))
    } finally {
      setSyncing(false)
      await reload()
    }
  }, [reload])

  // Volta da internet com pendências: tenta sincronizar sozinho a cada 30 s.
  useEffect(() => {
    if (!online || !pending.length || needsLogin) return
    const id = window.setInterval(() => void runSync(true), 30_000)
    const first = window.setTimeout(() => void runSync(true), 1_000)
    return () => { window.clearInterval(id); window.clearTimeout(first) }
  }, [online, pending.length, needsLogin, runSync])

  // Aviso ao sair com pendências (iOS/PWA: perder dados do site perde os eventos).
  useEffect(() => {
    if (!pending.length) return
    const warn = (e: BeforeUnloadEvent) => { e.preventDefault() }
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload', warn)
  }, [pending.length])

  const state = useMemo(() => (grant ? project(grant, events) : null), [grant, events])
  const prof = (id: string | null) => grant?.snapshot.professionals.find((p) => p.id === id)?.name
  const expired = grant && now > 0 ? new Date(grant.grant.expires_at).getTime() < now : false

  const act = async (type: string, payload: Record<string, unknown>) => {
    if (!operator) return
    if (!operator.operations.includes(type)) { toast.error('Operação não liberada para você offline.'); return }
    try {
      await record(type, payload, operator)
      await reload()
    } catch (e) {
      toast.error(errorMessage(e))
    }
  }

  if (device === undefined) return null

  return (
    <div className="min-h-dvh bg-bg">
      <header className="sticky top-0 z-10 border-b border-line bg-surface/95 backdrop-blur">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-3 px-4 py-3">
          <BarberVixLogo className="h-7" wordmarkClassName="text-lg text-ink" />
          <span className="font-display text-lg font-semibold text-ink">Modo contingência</span>
          {grant && <span className="text-sm text-muted">{grant.unit.name}</span>}
          <span className="flex-1" />
          <Badge tone={online ? 'success' : 'warn'}>{online ? <><Wifi className="size-3.5" aria-hidden /> Com internet</> : <><CloudOff className="size-3.5" aria-hidden /> Sem internet</>}</Badge>
          {pending.length > 0 && <Badge tone="brand">{pending.length} pendente(s)</Badge>}
          {online && device && <Button size="sm" variant="secondary" loading={syncing} icon={<CloudUpload className="size-4" aria-hidden />} onClick={() => void runSync()}>Sincronizar</Button>}
          {operator && <Button size="sm" variant="ghost" icon={<Lock className="size-4" aria-hidden />} onClick={() => setOperator(null)}>{operator.name.split(' ')[0]} · trocar</Button>}
        </div>
      </header>

      <main className="mx-auto flex max-w-6xl flex-col gap-5 px-4 py-5">
        {!cryptoAvailable() && <Notice tone="danger">Este navegador não oferece os recursos de segurança necessários (WebCrypto/IndexedDB em conexão segura).</Notice>}
        {needsLogin && <Notice>Para sincronizar, <Link className="font-semibold underline" to="/entrar" state={{ from: '/contingencia' }}>entre no sistema</Link> e volte aqui. Os registros continuam guardados neste aparelho.</Notice>}
        {device?.blocked && <Notice tone="danger">{device.blocked}</Notice>}
        {!device ? (
          <Card className="p-6">
            <h1 className="font-display text-xl font-semibold text-ink">Este aparelho não está preparado para contingência</h1>
            <p className="mt-2 text-muted">Com internet, a gerência abre <strong>Configurações › Contingência offline</strong> neste aparelho e toca em “Usar este aparelho”.</p>
            <Link to="/" className="mt-4 inline-block font-semibold text-brand underline">Ir para o sistema</Link>
          </Card>
        ) : !grant ? (
          <Card className="p-6">
            <h1 className="font-display text-xl font-semibold text-ink">Sem autorização offline para hoje</h1>
            <p className="mt-2 text-muted">A autorização é emitida com internet e vale por algumas horas. Com internet, toque em “Atualizar autorização”.</p>
            {online && <Button className="mt-4" icon={<RefreshCw className="size-4" aria-hidden />} onClick={() => refreshGrant().then(reload).catch((e) => toast.error(errorMessage(e)))}>Atualizar autorização</Button>}
          </Card>
        ) : !operator ? (
          <OperatorLogin grant={grant} onOk={setOperator} />
        ) : state && (
          <>
            <Notice>
              Autorização até <strong>{grant.grant.expires_label}</strong> · teto por pagamento {money(grant.grant.max_payment_cents)}.
              {' '}Tudo aqui é <strong>pendente de confirmação</strong> até sincronizar: o servidor confere preço, fila e caixa.
              {expired && <strong className="text-danger"> Autorização vencida: o que for registrado agora irá para revisão.</strong>}
            </Notice>
            <div className="flex flex-wrap gap-2">
              <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setDialog({ kind: 'walk_in' })}>Encaixe</Button>
            </div>
            <div className="grid gap-5 lg:grid-cols-3">
              <Column title="Aguardando">
                {state.visits.filter((v) => v.status === 'waiting').map((v) => (
                  <VisitRow key={v.id} v={v} sub={v.preferredId ? `prefere ${prof(v.preferredId)}` : v.time ?? 'encaixe'}>
                    <Button size="sm" onClick={() => setDialog({ kind: 'call', visit: v })}>Chamar</Button>
                  </VisitRow>
                ))}
                {state.appointments.map((a) => (
                  <VisitRow key={a.id} v={{ id: a.id, name: a.name, pending: false }} sub={`agendado ${a.time} · ${prof(a.professional_id) ?? ''}`}>
                    <Button size="sm" variant="secondary" onClick={() => void act('check_in', { visit_id: crypto.randomUUID(), appointment_id: a.id })}>Check-in</Button>
                  </VisitRow>
                ))}
              </Column>
              <Column title="Chamados e em atendimento">
                {state.visits.filter((v) => v.status === 'called' || v.status === 'in_service').map((v) => (
                  <VisitRow key={v.id} v={v} sub={`${v.status === 'called' ? 'chamado' : 'em atendimento'} · ${prof(v.professionalId) ?? ''}`}>
                    {v.status === 'called' ? <>
                      <Button size="sm" onClick={() => void act('transition', { visit_id: v.id, action: 'start' })}>Iniciar</Button>
                      <Button size="sm" variant="ghost" onClick={() => void act('transition', { visit_id: v.id, action: 'missed' })}>Ausente</Button>
                    </> : <>
                      <Button size="sm" variant="secondary" onClick={() => setDialog({ kind: 'item', visit: v })}>Serviço</Button>
                      <Button size="sm" onClick={() => void act('transition', { visit_id: v.id, action: 'finish' })}>Finalizar</Button>
                    </>}
                  </VisitRow>
                ))}
              </Column>
              <Column title="Aguardando pagamento">
                {state.visits.filter((v) => v.tab && v.tab.status === 'closed').map((v) => (
                  <VisitRow key={v.id} v={v} sub={`${v.tab!.items.map((i) => i.name).join(', ')} · estimativa ${money(v.tab!.estimateCents)}`}>
                    <Button size="sm" onClick={() => setDialog({ kind: 'pay', visit: v })}>Receber</Button>
                  </VisitRow>
                ))}
              </Column>
            </div>
            {state.visits.some((v) => v.pending && (v.tab?.status === 'paid' || ['missed', 'left'].includes(v.status) || (v.status === 'done' && !v.tab?.items.length))) && (
              <Column title="Concluídos (pendentes de confirmação)">
                {state.visits.filter((v) => v.pending && (v.tab?.status === 'paid' || ['missed', 'left'].includes(v.status) || (v.status === 'done' && !v.tab?.items.length))).map((v) => (
                  <VisitRow key={v.id} v={v} sub={v.tab?.status === 'paid' ? `pago · estimativa ${money(v.tab.estimateCents)}` : v.status === 'missed' ? 'ausente' : v.status === 'left' ? 'desistiu' : 'finalizado sem serviço'}>{null}</VisitRow>
                ))}
              </Column>
            )}
            {reviewed.length > 0 && (
              <Card className="p-4">
                <h2 className="mb-2 font-semibold text-ink">Enviados para revisão da gerência</h2>
                <ul className="flex flex-col gap-1 text-sm">{reviewed.map((e) => <li key={e.id} className="text-muted">#{e.seq} · {e.type} · {e.message}</li>)}</ul>
              </Card>
            )}
          </>
        )}
        <p className="text-center text-xs text-muted">BarberVix · por Vixforge Softwares · os dados do dia ficam só neste aparelho e são apagados na virada do dia.</p>
      </main>

      {grant && dialog?.kind === 'walk_in' && <WalkInDialog grant={grant} onClose={() => setDialog(null)} onSave={(name, pro) => { setDialog(null); void act('walk_in', { visit_id: crypto.randomUUID(), name, professional_id: pro || null }) }} />}
      {grant && dialog?.kind === 'call' && (
        <ChoiceDialog title={`Chamar ${dialog.visit.name}`} label="Profissional" options={grant.snapshot.professionals.map((p) => ({ id: p.id, name: p.name }))} initial={dialog.visit.preferredId ?? ''}
          onClose={() => setDialog(null)} onChoose={(id) => { setDialog(null); void act('call', { visit_id: dialog.visit.id, professional_id: id }) }} />
      )}
      {grant && dialog?.kind === 'item' && (
        <ChoiceDialog title={`Serviço para ${dialog.visit.name}`} label="Serviço" options={grant.snapshot.services.map((s) => ({ id: s.id, name: `${s.name} · ${money(s.price_cents)}` }))} initial=""
          onClose={() => setDialog(null)} onChoose={(id) => { setDialog(null); void act('add_item', { visit_id: dialog.visit.id, item_id: crypto.randomUUID(), service_id: id }) }} />
      )}
      {grant && dialog?.kind === 'pay' && <PayDialog grant={grant} visit={dialog.visit} onClose={() => setDialog(null)} onPay={(parts) => { setDialog(null); void act('pay', { visit_id: dialog.visit.id, request_id: crypto.randomUUID(), parts }) }} />}
    </div>
  )
}

function Notice({ children, tone = 'warn' }: { children: React.ReactNode; tone?: 'warn' | 'danger' }) {
  return <p className={`rounded-xl p-3 text-sm ${tone === 'danger' ? 'bg-danger-soft text-danger' : 'bg-warn-soft text-ink'}`}>{children}</p>
}

function Column({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <section>
      <h2 className="mb-2 text-sm font-semibold text-muted">{title}</h2>
      <Card><ul className="divide-y divide-line">{children}</ul></Card>
    </section>
  )
}

function VisitRow({ v, sub, children }: { v: { id: string; name: string; pending: boolean }; sub: string; children: React.ReactNode }) {
  return (
    <li className="flex flex-wrap items-center gap-2 p-3">
      <UserRound className="size-4 text-muted" aria-hidden />
      <div className="min-w-[10rem] flex-1">
        <p className="truncate font-medium text-ink">{v.name} {v.pending && <Badge tone="brand">pendente de confirmação</Badge>}</p>
        <p className="truncate text-xs text-muted">{sub}</p>
      </div>
      <div className="flex gap-1.5">{children}</div>
    </li>
  )
}

function OperatorLogin({ grant, onOk }: { grant: OfflineGrant; onOk: (op: OfflineOperator) => void }) {
  const [id, setId] = useState(grant.operators[0]?.membership_id ?? '')
  const [pin, setPin] = useState('')
  const [checking, setChecking] = useState(false)
  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const op = grant.operators.find((o) => o.membership_id === id)
    if (!op) return
    setChecking(true)
    const ok = await checkPin(op, pin)
    setChecking(false)
    setPin('')
    if (ok) onOk(op)
    else toast.error('PIN não confere.')
  }
  if (!grant.operators.length) return <Notice>Ninguém com PIN offline nesta autorização. Cada pessoa da recepção define o PIN em Configurações › Contingência offline, e a autorização é atualizada.</Notice>
  return (
    <Card className="mx-auto w-full max-w-sm p-6">
      <form onSubmit={submit} className="flex flex-col gap-4">
        <h1 className="font-display text-xl font-semibold text-ink">Quem está operando?</h1>
        <SelectField label="Operador" value={id} onChange={(e) => setId(e.target.value)}>
          {grant.operators.map((o) => <option key={o.membership_id} value={o.membership_id}>{o.name}</option>)}
        </SelectField>
        <TextField label="PIN offline" type="password" inputMode="numeric" autoComplete="off" maxLength={6} value={pin} onChange={(e) => setPin(e.target.value.replace(/\D/g, ''))} />
        <Button type="submit" loading={checking} disabled={pin.length < 4}>Entrar</Button>
      </form>
    </Card>
  )
}

function WalkInDialog({ grant, onClose, onSave }: { grant: OfflineGrant; onClose: () => void; onSave: (name: string, professionalId: string) => void }) {
  const [name, setName] = useState('')
  const [pro, setPro] = useState('')
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Encaixe" description="Só o nome. Telefone e cadastro ficam para quando a internet voltar.">
      <div className="flex flex-col gap-4">
        <TextField label="Nome" maxLength={40} value={name} onChange={(e) => setName(e.target.value)} />
        <SelectField label="Profissional (opcional)" value={pro} onChange={(e) => setPro(e.target.value)}>
          <option value="">Qualquer um</option>
          {grant.snapshot.professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </SelectField>
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button disabled={name.trim().length < 2} onClick={() => onSave(name.trim(), pro)}>Colocar na fila</Button></div>
      </div>
    </Modal>
  )
}

function ChoiceDialog({ title, label, options, initial, onClose, onChoose }: { title: string; label: string; options: { id: string; name: string }[]; initial: string; onClose: () => void; onChoose: (id: string) => void }) {
  const [value, setValue] = useState(initial || options[0]?.id || '')
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={title}>
      <div className="flex flex-col gap-4">
        <SelectField label={label} value={value} onChange={(e) => setValue(e.target.value)}>
          {options.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
        </SelectField>
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button disabled={!value} onClick={() => onChoose(value)}>Confirmar</Button></div>
      </div>
    </Modal>
  )
}

function PayDialog({ grant, visit, onClose, onPay }: { grant: OfflineGrant; visit: LocalVisit; onClose: () => void; onPay: (parts: { method_id: string; amount_cents: number }[]) => void }) {
  const [method, setMethod] = useState(grant.snapshot.payment_methods[0]?.id ?? '')
  const [cents, setCents] = useState<number | null>(visit.tab?.estimateCents ?? null)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={`Receber · ${visit.name}`} description="Estimativa pela tabela da autorização. O servidor confere o total ao sincronizar; se não bater, vai para revisão.">
      <div className="flex flex-col gap-4">
        <SelectField label="Forma informada pelo cliente" value={method} onChange={(e) => setMethod(e.target.value)}>
          {grant.snapshot.payment_methods.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
        </SelectField>
        <MoneyField label="Valor" cents={cents} onChange={setCents} hint={`Teto offline: ${money(grant.grant.max_payment_cents)}`} />
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button disabled={!cents || !method} onClick={() => onPay([{ method_id: method, amount_cents: cents ?? 0 }])}>Registrar</Button></div>
      </div>
    </Modal>
  )
}
