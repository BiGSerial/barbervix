import { useMutation, useQuery } from '@tanstack/react-query'
import { PackageCheck, Search, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { api } from '../../api/client'
import type { ProductList } from '../../api/types'
import { can, useCurrentOrg } from '../../auth/session'
import { fieldErrors } from '../../lib/errors'
import { useDebounced } from '../../lib/hooks'
import { stepStates } from '../../lib/steps'
import { CounterpartyPicker } from '../erp/common'
import { DocumentsPanel } from '../erp/DocumentsPanel'
import { MoneyField } from '../forms'
import { Modal } from '../overlay'
import { Done, Steps } from '../steps'
import { Button, ErrorAlert, Segmented, SelectField, TextField } from '../ui'

type Line = { product_id: string; name: string; quantity: string; total_cost_cents: number | null }
type Result = { entries: number; units: number; total_label: string; message: string; bill: { id: string; status: string; amount_label: string } | null }
type Pay = 'later' | 'now' | 'none'

const METHODS = [['pix', 'Pix'], ['boleto', 'Boleto'], ['transfer', 'Transferência'], ['company_card', 'Cartão da empresa'], ['cash_drawer', 'Dinheiro do caixa']] as const
const brl = (cents: number) => (cents / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })

/**
 * Receber mercadoria (1.34): a nota do fornecedor, os produtos que chegaram e, se quiser, a conta da compra.
 * O servidor grava tudo junto (ou nada), atualiza o custo e decide o que cada pessoa pode lançar.
 */
export function ReceiveGoodsWizard({ unitId, seesCost, withBill, onClose, onDone }: {
  unitId: string; seesCost: boolean; withBill: boolean; onClose: () => void; onDone: () => void
}) {
  const org = useCurrentOrg()!
  const [today] = useState(() => new Date().toLocaleDateString('sv-SE'))
  const titles = ['A nota', 'O que chegou', ...(withBill ? ['Pagamento'] : [])]
  const [step, setStep] = useState(0)
  const [supplier, setSupplier] = useState<{ id: string; name: string } | null>(null)
  const [invoice, setInvoice] = useState('')
  const [issuedOn, setIssuedOn] = useState(today)
  const [lines, setLines] = useState<Line[]>([])
  const [pay, setPay] = useState<Pay>('later')
  const [dueOn, setDueOn] = useState(today)
  const [method, setMethod] = useState('pix')
  const [amount, setAmount] = useState<number | null>(null)
  const sum = lines.reduce((s, l) => s + (l.total_cost_cents ?? 0), 0)

  const save = useMutation({
    mutationFn: () => api.post<{ data: Result }>(`/organizations/${org.id}/products/receive`, {
      unit_id: unitId, supplier_id: supplier?.id ?? null, invoice_number: invoice.trim() || null, issued_on: issuedOn,
      items: lines.map((l) => ({ product_id: l.product_id, quantity: Number(l.quantity), total_cost_cents: seesCost ? l.total_cost_cents : null })),
      bill: withBill && pay !== 'none' ? { amount_cents: amount ?? sum, paid_now: pay === 'now', ...(pay === 'now' ? { method } : { due_on: dueOn }) } : null,
    }),
    onSuccess: () => onDone(),
  })
  const errs = fieldErrors(save.error)
  const result = save.data?.data
  const last = titles.length - 1
  const ready = step === 0 ? issuedOn !== '' : step === 1 ? lines.length > 0 && lines.every((l) => Number(l.quantity) > 0) : true

  return (
    <Modal open onOpenChange={(o) => !o && onClose()} size="lg" title="Receber mercadoria"
      description="Use quando chegar uma compra do fornecedor: os produtos entram no estoque e, se quiser, a conta vai para o financeiro."
      footer={result ? <Button onClick={onClose}>Concluir</Button> : <>
        <Button variant="secondary" onClick={() => (step === 0 ? onClose() : setStep(step - 1))}>{step === 0 ? 'Cancelar' : 'Voltar'}</Button>
        {step < last ? <Button disabled={!ready} onClick={() => { if (step === 1 && amount === null) setAmount(sum || null); setStep(step + 1) }}>Continuar</Button>
          : <Button icon={<PackageCheck className="size-4" aria-hidden />} disabled={!ready} loading={save.isPending} onClick={() => save.mutate()}>Dar entrada</Button>}
      </>}>
      {result ? (
        <div className="flex flex-col gap-4">
          <Done icon={<PackageCheck className="size-7" aria-hidden />} title="Mercadoria recebida!">{result.message}</Done>
          {result.bill && can(org, 'documents.view') && (
            <div className="rounded-2xl border border-line p-4">
              <p className="mb-2 text-sm text-ink">Guarde a nota (PDF, foto ou XML) junto com a conta. Ela vai no pacote do contador.</p>
              <DocumentsPanel orgId={org.id} attachableType="bill" attachableId={result.bill.id} compact />
            </div>
          )}
        </div>
      ) : (
        <div className="flex flex-col gap-5">
          <Steps steps={stepStates(titles, step)} label="Receber mercadoria" />
          {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}

          {step === 0 && (
            <div className="grid gap-4 md:grid-cols-2">
              <div className="md:col-span-2">
                <CounterpartyPicker orgId={org.id} label="Fornecedor (opcional)" value={supplier} role="supplier" onChange={(v) => setSupplier(v)} />
              </div>
              <TextField label="Número da nota (opcional)" value={invoice} maxLength={30} inputMode="numeric" onChange={(e) => setInvoice(e.target.value)} error={errs.invoice_number} />
              <TextField label="Data da nota" type="date" max={today} value={issuedOn} required onChange={(e) => setIssuedOn(e.target.value)} error={errs.issued_on} />
            </div>
          )}

          {step === 1 && <Lines orgId={org.id} unitId={unitId} lines={lines} setLines={setLines} seesCost={seesCost} sum={sum} error={errs.items} />}

          {step === 2 && (
            <div className="flex flex-col gap-4">
              <Segmented label="E a conta dessa compra?" value={pay} onChange={setPay}
                options={[{ value: 'later', label: 'Vou pagar depois' }, { value: 'now', label: 'Já paguei' }, { value: 'none', label: 'Não lançar' }]} />
              {pay !== 'none' && (
                <div className="grid gap-4 md:grid-cols-2">
                  <MoneyField label="Valor total da nota" cents={amount} onChange={setAmount} error={errs['bill.amount_cents']}
                    hint={sum > 0 ? `Soma dos produtos: ${brl(sum)}. Inclua o frete, se houver.` : 'Inclua o frete, se houver.'} />
                  {pay === 'later' ? (
                    <TextField label="Vencimento" type="date" min={today} value={dueOn} onChange={(e) => setDueOn(e.target.value)} error={errs['bill.due_on']} />
                  ) : (
                    <SelectField label="Como pagou" value={method} onChange={(e) => setMethod(e.target.value)} error={errs['bill.method']}>
                      {METHODS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                    </SelectField>
                  )}
                </div>
              )}
              <p className="text-sm text-muted">
                {pay === 'none' ? 'Só os produtos entram no estoque. Se a compra tiver conta a pagar, lance depois em Financeiro → Contas.'
                  : 'A compra de mercadoria não conta como despesa do mês: o custo entra quando o produto é vendido.'}
              </p>
            </div>
          )}
        </div>
      )}
    </Modal>
  )
}

function Lines({ orgId, unitId, lines, setLines, seesCost, sum, error }: {
  orgId: string; unitId: string; lines: Line[]; setLines: (l: Line[]) => void; seesCost: boolean; sum: number; error?: string[]
}) {
  const [q, setQ] = useState('')
  const term = useDebounced(q.trim(), 250)
  const found = useQuery({
    queryKey: ['products', orgId, 'receive', term], enabled: term.length >= 2,
    queryFn: () => api.get<ProductList>(`/organizations/${orgId}/products?${new URLSearchParams({ q: term, status: 'active', unit_id: unitId })}`),
  })
  const add = (p: { id: string; name: string }) => {
    if (!lines.some((l) => l.product_id === p.id)) setLines([...lines, { product_id: p.id, name: p.name, quantity: '1', total_cost_cents: null }])
    setQ('')
  }
  const update = (i: number, patch: Partial<Line>) => setLines(lines.map((l, j) => (j === i ? { ...l, ...patch } : l)))
  return (
    <div className="flex flex-col gap-4">
      <div className="relative">
        <Search className="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted" aria-hidden />
        <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Busque o produto pelo nome ou código" aria-label="Buscar produto"
          className="min-h-[var(--control-h)] w-full rounded-xl border border-line bg-surface pl-10 pr-3 text-ink placeholder:text-muted" />
        {term.length >= 2 && (found.data?.data.length ?? 0) > 0 && (
          <ul className="absolute inset-x-0 top-full z-10 mt-1 max-h-64 overflow-y-auto rounded-xl border border-line bg-surface p-1 shadow-float">
            {found.data!.data.map((p) => (
              <li key={p.id}><button type="button" onClick={() => add(p)} className="flex w-full items-center justify-between gap-3 rounded-lg px-3 py-2 text-left hover:bg-surface-2">
                <span className="text-ink">{p.name}</span><span className="text-sm text-muted">estoque {p.stock.quantity}</span>
              </button></li>
            ))}
          </ul>
        )}
      </div>
      {lines.length === 0 ? <p className="rounded-2xl border border-dashed border-line p-6 text-center text-muted">Busque e adicione os produtos que vieram na nota.</p> : (
        <ul className="flex flex-col gap-2">
          {lines.map((l, i) => (
            <li key={l.product_id} className="grid grid-cols-[1fr_auto] items-end gap-3 rounded-2xl border border-line p-3 md:grid-cols-[1fr_8rem_12rem_auto]">
              <p className="col-span-2 font-medium text-ink md:col-span-1 md:self-center">{l.name}</p>
              <TextField label="Quantidade" inputMode="numeric" value={l.quantity} onChange={(e) => update(i, { quantity: e.target.value.replace(/\D/g, '').slice(0, 4) })} />
              {seesCost ? <MoneyField label="Valor pago (total)" cents={l.total_cost_cents} onChange={(v) => update(i, { total_cost_cents: v })} /> : <span className="max-md:hidden" />}
              <Button variant="ghost" size="icon" aria-label={`Remover ${l.name}`} onClick={() => setLines(lines.filter((_, j) => j !== i))}><Trash2 className="size-4" /></Button>
            </li>
          ))}
        </ul>
      )}
      {error && <p className="text-sm text-danger">{error.join(' ')}</p>}
      {seesCost && lines.length > 0 && <p className="text-right text-sm text-muted">Soma dos produtos: <strong className="tabular-nums text-ink">{brl(sum)}</strong> · o custo de cada unidade é calculado ao dar entrada.</p>}
    </div>
  )
}
