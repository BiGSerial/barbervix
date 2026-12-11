import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Ban, CheckCircle2, Gift, HandCoins, LockOpen, Package, Percent, Plus, Receipt, RotateCcw, Trash2, UserRound } from 'lucide-react'
import { type ReactNode, useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../../api/client'
import type { CashState, TabDetail, TabItem } from '../../api/types'
import { PaySheet, ReceiptLink } from '../cash/PaySheet'
import { CounterpartyPicker } from '../erp/common'
import { ProductPicker } from '../products/ProductPicker'
import { errorMessage } from '../../lib/errors'
import { MoneyField } from '../forms'
import { Modal, Sheet, useConfirm } from '../overlay'
import { Badge, Button, ErrorAlert, Loading, Segmented, SelectField, Switch, TextField } from '../ui'

/**
 * Detalhe da comanda. Totais, rateio e permissões vêm do servidor; a tela só mostra e envia.
 * Toda alteração leva a `version` vista: se outra pessoa mudou antes, o servidor recusa (M19).
 */
const STATUS_TONE: Record<TabDetail['status'], 'brand' | 'warn' | 'success' | 'danger'> = { open: 'brand', closed: 'warn', paid: 'success', cancelled: 'danger' }

export function TabSheet({ orgId, tabId, onClose }: { orgId: string; tabId: string; onClose: () => void }) {
  const client = useQueryClient()
  const key = ['tab', orgId, tabId]
  const query = useQuery({ queryKey: key, queryFn: () => api.get<{ data: TabDetail }>(`/organizations/${orgId}/tabs/${tabId}`) })
  const tab = query.data?.data
  const [dialog, setDialog] = useState<null | 'add' | 'product' | 'adjust' | 'cancel' | 'refund' | { item: TabItem }>(null)
  const [paying, setPaying] = useState(false)
  // Formas ativas da unidade, só quando for receber.
  const cash = useQuery({
    queryKey: ['cash', orgId, tab?.unit.id ?? ''],
    queryFn: () => api.get<{ data: CashState }>(`/organizations/${orgId}/cash?unit_id=${tab!.unit.id}`),
    enabled: paying && !!tab,
  })

  const done = (res: { data: TabDetail }, message?: string) => {
    client.setQueryData(key, res)
    void client.invalidateQueries({ queryKey: ['tabs', orgId] })
    void client.invalidateQueries({ queryKey: ['queue', orgId] })
    void client.invalidateQueries({ queryKey: ['cash', orgId] })
    if (message) toast.success(message)
  }
  const fail = (e: unknown) => {
    if (e instanceof ApiError && e.code === 'tab_changed') {
      toast.warning(e.message)
      void query.refetch()
    } else toast.error(errorMessage(e))
  }
  const send = useMutation({
    mutationFn: ({ path, body }: { path: string; body?: Record<string, unknown>; message?: string }) =>
      api.post<{ data: TabDetail }>(`/organizations/${orgId}/tabs/${tabId}${path}`, { version: tab!.version, ...body }),
    onSuccess: (res, vars) => done(res, vars.message),
    onError: fail,
  })
  const can = (a: string) => tab?.allowed_actions.includes(a) ?? false
  const [confirm, confirmElement] = useConfirm()
  const removeItem = async (i: TabItem) => {
    const ok = await confirm({
      title: `Remover ${i.name} da comanda?`,
      description: 'O item sai da comanda e do total. Se precisar, ele terá de ser lançado de novo.',
      confirmLabel: 'Remover item',
    })
    if (ok) send.mutate({ path: `/items/${i.id}/remove`, message: `${i.name} removido.` })
  }

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={tab ? `Comanda ${tab.label}` : 'Comanda'}
      description={tab ? `${tab.name} · ${tab.kind_label}${tab.professional ? ` · ${tab.professional.name}` : ''}` : undefined}
      footer={tab && (
        <div className="flex w-full flex-wrap items-center gap-2">
          {can('cancel') && <Button variant="ghost" icon={<Ban className="size-4" aria-hidden />} onClick={() => setDialog('cancel')}>Cancelar comanda</Button>}
          {can('refund') && <Button variant="ghost" icon={<RotateCcw className="size-4" aria-hidden />} onClick={() => setDialog('refund')}>Estornar</Button>}
          <span className="flex-1" />
          {can('receipt') && <ReceiptLink orgId={orgId} tabId={tab.id} />}
          {can('pay') && <Button icon={<HandCoins className="size-4" aria-hidden />} onClick={() => setPaying(true)}>Receber {tab.totals.total_label}</Button>}
          {can('reopen') && <Button variant="secondary" icon={<LockOpen className="size-4" aria-hidden />} loading={send.isPending && send.variables?.path === '/reopen'}
            onClick={() => send.mutate({ path: '/reopen', message: 'Comanda reaberta.' })}>Reabrir</Button>}
          {can('close') && <Button icon={<CheckCircle2 className="size-4" aria-hidden />} loading={send.isPending && send.variables?.path === '/close'}
            onClick={() => send.mutate({ path: '/close', message: 'Comanda fechada. Aguardando pagamento.' })}>Fechar para pagamento</Button>}
        </div>
      )}>
      {query.isPending ? <Loading /> : query.error ? <ErrorAlert error={query.error} /> : tab && (
        <div className="flex flex-col gap-5">
          <div className="flex flex-wrap items-center gap-2">
            <Badge tone={STATUS_TONE[tab.status]}>{tab.status_label}</Badge>
            <Badge>{tab.visit_status_label}</Badge>
            {tab.cancel_reason && <span className="text-sm text-muted">Motivo: {tab.cancel_reason}</span>}
          </div>

          <dl className="grid grid-cols-2 gap-2 rounded-2xl bg-surface-2 p-3 text-sm sm:grid-cols-4">
            <Time label="Chegada" value={tab.times.checked_in} />
            <Time label="Início" value={tab.times.started} />
            <Time label="Espera" value={tab.times.waiting_min !== null ? `${tab.times.waiting_min} min` : null} />
            <Time label={tab.times.in_progress ? 'Em atendimento há' : 'Duração'} value={tab.times.duration_min !== null ? `${tab.times.duration_min} min` : null} />
          </dl>

          <section>
            <div className="mb-2 flex items-center justify-between">
              <h3 className="font-semibold text-ink">Itens</h3>
              {can('add_item') && (
                <div className="flex gap-1.5">
                  <Button size="sm" variant="secondary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setDialog('add')}>Serviço</Button>
                  <Button size="sm" variant="secondary" icon={<Package className="size-4" aria-hidden />} onClick={() => setDialog('product')}>Produto</Button>
                </div>
              )}
            </div>
            {tab.items.length === 0 ? <p className="rounded-xl border border-dashed border-line p-4 text-sm text-muted">Nenhum item lançado.</p> : (
              <ul className="divide-y divide-line rounded-2xl border border-line">
                {tab.items.map((i) => (
                  <li key={i.id} className="flex flex-col gap-1 p-3">
                    <div className="flex items-start gap-2">
                      <div className="min-w-0 flex-1">
                        <p className="flex flex-wrap items-center gap-1.5 font-medium text-ink">{i.quantity > 1 && `${i.quantity}× `}{i.name}{i.kind === 'product' && <Badge>{i.kind_label}</Badge>}</p>
                        <p className="flex items-center gap-1 text-sm text-muted">
                          {i.professional && <><UserRound className="size-3.5" aria-hidden /> {i.kind === 'product' ? `vendido por ${i.professional.name}` : i.professional.name} · </>}
                          {i.price_label}{i.quantity > 1 ? ' cada' : ''}
                        </p>
                      </div>
                      <div className="text-right">
                        {i.discount_label && <p className="text-sm text-muted line-through">{i.gross_label}</p>}
                        <p className="font-semibold tabular-nums text-ink">{i.courtesy ? 'R$ 0,00' : Money(i.net_cents)}</p>
                      </div>
                    </div>
                    {i.discount_label && <p className="text-sm text-brand-text">{i.discount_label}{i.adjust_reason ? ` · ${i.adjust_reason}` : ''}</p>}
                    {(i.allowed_actions.includes('adjust') || i.allowed_actions.includes('remove')) && (
                      <div className="flex gap-1.5">
                        {i.allowed_actions.includes('adjust') && <Button size="sm" variant="ghost" icon={<Percent className="size-4" aria-hidden />} onClick={() => setDialog({ item: i })}>Desconto ou cortesia</Button>}
                        {i.allowed_actions.includes('remove') && <Button size="sm" variant="ghost" aria-label={`Remover ${i.name}`} icon={<Trash2 className="size-4" aria-hidden />}
                          loading={send.isPending && send.variables?.path === `/items/${i.id}/remove`}
                          onClick={() => void removeItem(i)} />}
                      </div>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </section>

          <section aria-label="Totais" className="rounded-2xl border border-line p-4">
            <Row label="Itens" value={tab.totals.gross_label} />
            {tab.totals.item_discounts_cents > 0 && <Row label="Descontos nos itens" value={`− ${tab.totals.item_discounts_label}`} />}
            {tab.totals.courtesies_cents > 0 && <Row label="Cortesias" value={`− ${tab.totals.courtesies_label}`} />}
            {tab.totals.discount_cents > 0 && <Row label={<>Desconto geral{tab.discount_reason && <span className="text-muted"> · {tab.discount_reason}</span>}</>} value={`− ${tab.totals.discount_label}`} />}
            {tab.totals.surcharge_cents > 0 && <Row label={<>Acréscimo{tab.surcharge_reason && <span className="text-muted"> · {tab.surcharge_reason}</span>}</>} value={`+ ${tab.totals.surcharge_label}`} />}
            <div className="mt-2 flex items-baseline justify-between border-t border-line pt-3">
              <span className="text-lg font-semibold text-ink">Total</span>
              <span className="text-2xl font-bold tabular-nums text-ink">{tab.totals.total_label}</span>
            </div>
            {can('adjust') && <Button className="mt-3" size="sm" variant="secondary" icon={<Receipt className="size-4" aria-hidden />} onClick={() => setDialog('adjust')}>Desconto geral ou acréscimo</Button>}
          </section>
          <FiscalPartiesSection orgId={orgId} tab={tab} onSaved={(res) => done(res, 'Dados fiscais salvos.')} />
          {tab.payments.length > 0 && (
            <section>
              <h3 className="mb-2 font-semibold text-ink">Pagamentos {tab.paid_label && <span className="text-sm font-normal text-muted">· pago em {tab.paid_label}</span>}</h3>
              <ul className="divide-y divide-line rounded-2xl border border-line text-sm">
                {tab.payments.map((p) => (
                  <li key={p.id} className="flex items-start gap-3 p-3">
                    <div className="min-w-0 flex-1">
                      <p className="text-ink">{p.kind_label} · {p.method}{p.reference ? ` · ${p.reference}` : ''}</p>
                      <p className="text-muted">{p.time} · {p.by}{p.change_label ? ` · troco ${p.change_label}` : ''}{p.reason ? ` · ${p.reason}` : ''}</p>
                    </div>
                    <span className={`font-semibold tabular-nums ${p.kind === 'reversal' ? 'text-danger' : 'text-ink'}`}>{p.amount_label}</span>
                  </li>
                ))}
              </ul>
            </section>
          )}
          <p className="text-xs text-muted">Valores calculados pelo sistema. Formas de pagamento apenas registradas pelo caixa.</p>
        </div>
      )}

      {tab && dialog === 'add' && tab.options && (
        <AddItemDialog tab={tab} loading={send.isPending} onClose={() => setDialog(null)}
          onSubmit={(body) => send.mutate({ path: '/items', body: { ...body, id: crypto.randomUUID() }, message: 'Serviço lançado.' }, { onSuccess: () => setDialog(null) })} />
      )}
      {tab && dialog === 'product' && tab.options && (
        <ProductPicker orgId={orgId} tabId={tab.id} professionals={tab.options.professionals} defaultProfessional={tab.professional?.id ?? null}
          loading={send.isPending} onClose={() => setDialog(null)}
          onSubmit={(body) => send.mutate({ path: '/items', body: { ...body, id: crypto.randomUUID() }, message: 'Produto lançado. Estoque atualizado.' }, { onSuccess: () => setDialog(null) })} />
      )}
      {tab && typeof dialog === 'object' && dialog !== null && (
        <AdjustDialog title={`Desconto ou cortesia · ${dialog.item.name}`} base={dialog.item.gross_label} withCourtesy loading={send.isPending}
          initialCourtesy={dialog.item.courtesy} initialCents={dialog.item.courtesy ? null : dialog.item.discount_cents || null}
          error={send.error} onClose={() => setDialog(null)}
          onSubmit={(body) => send.mutate({ path: `/items/${dialog.item.id}/adjust`, body, message: 'Ajuste aplicado.' }, { onSuccess: () => setDialog(null) })} />
      )}
      {tab && dialog === 'adjust' && (
        <AdjustDialog title="Desconto geral e acréscimo" base={tab.totals.subtotal_label} withSurcharge loading={send.isPending}
          initialCents={tab.discount_reason ? tab.totals.discount_cents : null} initialSurcharge={tab.totals.surcharge_cents || null}
          error={send.error} onClose={() => setDialog(null)}
          onSubmit={(body) => send.mutate({ path: '/adjust', body, message: 'Ajuste aplicado.' }, { onSuccess: () => setDialog(null) })} />
      )}
      {tab && paying && cash.data && (
        cash.data.data.session
          ? <PaySheet orgId={orgId} tab={tab} methods={cash.data.data.payment_methods} onClose={() => setPaying(false)}
              onPaid={(paid) => { setPaying(false); done({ data: paid }) }} />
          : <Modal open onOpenChange={() => setPaying(false)} title="Caixa fechado" description="Abra o caixa da unidade para receber."><Button onClick={() => setPaying(false)}>Entendi</Button></Modal>
      )}
      {tab && dialog === 'refund' && (
        <ReasonDialog title="Estornar pagamento" description="Gera estorno das formas registradas no caixa aberto agora. A comanda volta a aguardar pagamento."
          confirm="Estornar" loading={send.isPending} onClose={() => setDialog(null)}
          onConfirm={(reason) => send.mutate({ path: '/refund', body: { reason, request_id: crypto.randomUUID() }, message: 'Pagamento estornado.' }, { onSuccess: () => setDialog(null) })} />
      )}
      {tab && dialog === 'cancel' && (
        <CancelDialog loading={send.isPending} onClose={() => setDialog(null)}
          onConfirm={(reason) => send.mutate({ path: '/cancel', body: { reason }, message: 'Comanda cancelada.' }, { onSuccess: () => setDialog(null) })} />
      )}
      {confirmElement}
    </Sheet>
  )
}

function Money(cents: number) {
  return (cents / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })
}

function Time({ label, value }: { label: string; value: string | null }) {
  return (
    <div>
      <dt className="text-xs text-muted">{label}</dt>
      <dd className="font-semibold tabular-nums text-ink">{value ?? '—'}</dd>
    </div>
  )
}

function Row({ label, value }: { label: ReactNode; value: string }) {
  return (
    <div className="flex items-baseline justify-between gap-3 py-1 text-sm">
      <span className="text-ink">{label}</span>
      <span className="tabular-nums text-ink">{value}</span>
    </div>
  )
}

function AddItemDialog({ tab, loading, onClose, onSubmit }: {
  tab: TabDetail; loading: boolean; onClose: () => void; onSubmit: (body: { service_id: string; professional_id: string; quantity: number }) => void
}) {
  const opts = tab.options!
  const [serviceId, setServiceId] = useState('')
  const [professionalId, setProfessionalId] = useState(tab.professional?.id ?? opts.professionals[0]?.id ?? '')
  const [quantity, setQuantity] = useState('1')
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Lançar serviço" description="O preço é o da tabela da unidade agora e fica congelado na comanda.">
      <div className="flex flex-col gap-4">
        <SelectField label="Serviço" value={serviceId} onChange={(e) => setServiceId(e.target.value)}>
          <option value="">Escolha…</option>
          {opts.services.map((s) => <option key={s.id} value={s.id}>{s.name} · {s.price_label}</option>)}
        </SelectField>
        <div className="grid grid-cols-[1fr_6rem] gap-3">
          <SelectField label="Quem fez" value={professionalId} onChange={(e) => setProfessionalId(e.target.value)}>
            {opts.professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </SelectField>
          <SelectField label="Qtd." value={quantity} onChange={(e) => setQuantity(e.target.value)}>
            {Array.from({ length: 10 }, (_, i) => <option key={i + 1} value={i + 1}>{i + 1}</option>)}
          </SelectField>
        </div>
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>Cancelar</Button>
          <Button disabled={!serviceId} loading={loading} onClick={() => onSubmit({ service_id: serviceId, professional_id: professionalId, quantity: Number(quantity) })}>Lançar</Button>
        </div>
      </div>
    </Modal>
  )
}

function AdjustDialog({ title, base, withCourtesy, withSurcharge, initialCourtesy = false, initialCents, initialSurcharge = null, loading, error, onClose, onSubmit }: {
  title: string; base: string; withCourtesy?: boolean; withSurcharge?: boolean; initialCourtesy?: boolean; initialCents: number | null
  initialSurcharge?: number | null; loading: boolean; error: unknown; onClose: () => void; onSubmit: (body: Record<string, unknown>) => void
}) {
  const [courtesy, setCourtesy] = useState(initialCourtesy)
  const [mode, setMode] = useState<'amount' | 'percent'>('amount')
  const [cents, setCents] = useState<number | null>(initialCents)
  const [percent, setPercent] = useState('')
  const [surcharge, setSurcharge] = useState<number | null>(initialSurcharge)
  const [reason, setReason] = useState('')
  const fields = error instanceof ApiError ? error.fields : {}
  const discount = courtesy ? null : mode === 'amount' ? (cents ? { type: 'amount', value: cents } : null)
    : (percent ? { type: 'percent', value: Number(percent.replace(',', '.')) } : null)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={title} description={`Base: ${base}. Exige motivo e fica no histórico.`}>
      <div className="flex flex-col gap-4">
        {error instanceof ApiError && Object.keys(fields).length === 0 && <ErrorAlert error={error} />}
        {withCourtesy && <Switch label="Cortesia" description="O item sai por R$ 0,00." checked={courtesy} onChange={setCourtesy} />}
        {!courtesy && (
          <>
            <Segmented label="Desconto em" value={mode} onChange={setMode} options={[{ value: 'amount', label: 'Reais' }, { value: 'percent', label: 'Percentual' }]} />
            {mode === 'amount'
              ? <MoneyField label="Desconto" cents={cents} onChange={setCents} error={fields.discount ?? fields['discount.value']} hint="Deixe vazio para tirar o desconto." />
              : <TextField label="Desconto (%)" inputMode="decimal" placeholder="Ex.: 10" value={percent} onChange={(e) => setPercent(e.target.value.replace(/[^\d,.]/g, ''))} error={fields.discount ?? fields['discount.value']} />}
          </>
        )}
        {withSurcharge && <MoneyField label="Acréscimo (taxa)" cents={surcharge} onChange={setSurcharge} error={fields.surcharge_cents} />}
        <TextField label="Motivo" maxLength={200} placeholder="Ex.: cliente fiel, serviço refeito" hint="Fica no histórico. Não registre dado de saúde ou outro dado sensível." value={reason} onChange={(e) => setReason(e.target.value)} error={fields.reason} />
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>Cancelar</Button>
          <Button icon={courtesy ? <Gift className="size-4" aria-hidden /> : undefined} loading={loading} disabled={reason.trim().length < 3}
            onClick={() => onSubmit({ discount, reason, ...(withCourtesy ? { courtesy } : {}), ...(withSurcharge ? { surcharge_cents: surcharge ?? 0 } : {}) })}>Aplicar</Button>
        </div>
      </div>
    </Modal>
  )
}

function CancelDialog({ loading, onClose, onConfirm }: { loading: boolean; onClose: () => void; onConfirm: (reason: string) => void }) {
  const [reason, setReason] = useState('')
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Cancelar a comanda?" description="Uma comanda cancelada não volta. Fica no histórico com o motivo.">
      <div className="flex flex-col gap-4">
        <TextField label="Motivo" maxLength={200} hint="Não registre dado de saúde ou outro dado sensível." value={reason} onChange={(e) => setReason(e.target.value)} />
        <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <Button variant="secondary" onClick={onClose}>Voltar</Button>
          <Button className="border-transparent bg-danger text-white hover:bg-danger hover:opacity-90 dark:text-black" loading={loading}
            disabled={reason.trim().length < 3} onClick={() => onConfirm(reason)}>Cancelar comanda</Button>
        </div>
      </div>
    </Modal>
  )
}

function ReasonDialog({ title, description, confirm, loading, onClose, onConfirm }: { title: string; description: string; confirm: string; loading: boolean; onClose: () => void; onConfirm: (reason: string) => void }) {
  const [reason, setReason] = useState('')
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={title} description={description}>
      <div className="flex flex-col gap-4">
        <TextField label="Motivo" maxLength={200} hint="Fica no histórico. Não registre dado sensível." value={reason} onChange={(e) => setReason(e.target.value)} />
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>Voltar</Button>
          <Button loading={loading} disabled={reason.trim().length < 3} onClick={() => onConfirm(reason)}>{confirm}</Button>
        </div>
      </div>
    </Modal>
  )
}

/**
 * Quem recebeu o serviço (cliente), quem pagou e quem consta no documento fiscal (1.24a).
 * Tudo opcional: o consumidor não identificado é admitido quando a operação permite.
 */
function FiscalPartiesSection({ orgId, tab, onSaved }: { orgId: string; tab: TabDetail; onSaved: (res: { data: TabDetail }) => void }) {
  const fp = tab.fiscal_parties
  const [editing, setEditing] = useState(false)
  const [payer, setPayer] = useState(fp.payer)
  const [taker, setTaker] = useState<TabDetail['fiscal_parties']['payer']>(fp.tax_taker)
  const save = useMutation({
    mutationFn: () => api.put<{ data: TabDetail }>(`/organizations/${orgId}/tabs/${tab.id}/fiscal-parties`, { payer_counterparty_id: payer?.id ?? null, tax_taker_counterparty_id: taker?.id ?? null }),
    onSuccess: (res) => { onSaved(res); setEditing(false) },
  })
  if (!fp.can_edit && !fp.payer && !fp.tax_taker) return null
  return (
    <section aria-label="Dados fiscais" className="rounded-2xl border border-line p-4 text-sm">
      <div className="mb-2 flex items-center justify-between">
        <h3 className="font-semibold text-ink">Pagador e tomador</h3>
        {fp.can_edit && !editing && <Button size="sm" variant="ghost" onClick={() => { setPayer(fp.payer); setTaker(fp.tax_taker); setEditing(true) }}>Identificar</Button>}
      </div>
      {!editing ? (
        <dl className="grid gap-1">
          <div className="flex justify-between gap-2"><dt className="text-muted">Atendido</dt><dd className="text-ink">{tab.client?.name ?? tab.name}</dd></div>
          <div className="flex justify-between gap-2"><dt className="text-muted">Pagador</dt><dd className="text-ink">{fp.payer ? `${fp.payer.name}${fp.payer.tax_id_masked ? ` · ${fp.payer.tax_id_masked}` : ''}` : 'Não identificado'}</dd></div>
          <div className="flex justify-between gap-2"><dt className="text-muted">Tomador da nota</dt><dd className="text-ink">{fp.tax_taker ? `${fp.tax_taker.name}${fp.tax_taker.tax_id_masked ? ` · ${fp.tax_taker.tax_id_masked}` : ''}` : 'Consumidor não identificado'}</dd></div>
        </dl>
      ) : (
        <div className="flex flex-col gap-3">
          <CounterpartyPicker orgId={orgId} label="Pagador" role="payer" value={payer} onChange={setPayer} />
          <CounterpartyPicker orgId={orgId} label="Tomador do documento fiscal" role="tax_taker" value={taker} onChange={setTaker} />
          <p className="text-xs text-muted">O CPF/CNPJ só é exigido quando a operação ou a legislação pedir. Não comprova quem pagou.</p>
          {save.error && <ErrorAlert error={save.error} />}
          <div className="flex justify-end gap-2">
            <Button size="sm" variant="secondary" onClick={() => setEditing(false)}>Voltar</Button>
            <Button size="sm" loading={save.isPending} onClick={() => save.mutate()}>Salvar</Button>
          </div>
        </div>
      )}
    </section>
  )
}
