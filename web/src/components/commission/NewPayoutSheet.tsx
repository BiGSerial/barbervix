import { useMutation, useQuery } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../../api/client'
import type { Option, PayoutDetail, PayoutPreview } from '../../api/types'
import { MoneyField } from '../forms'
import { Sheet } from '../overlay'
import { Button, Card, ErrorAlert, Segmented, SelectField, Skeleton, TextField } from '../ui'

type Line = { kind: 'advance' | 'bonus'; description: string; amount_cents: number | null }
const METHODS = [{ value: 'pix', label: 'Pix' }, { value: 'cash', label: 'Dinheiro' }, { value: 'transfer', label: 'Transferência' }, { value: 'other', label: 'Outra' }] as const

/** Novo acerto (1.14, R2–R6). Totais e validações vêm da prévia do servidor; a tela só coleta. */
export function NewPayoutSheet({ orgId, units, professionals, today, onClose, onSaved }: {
  orgId: string; units: Option[]; professionals: Option[]; today: string; onClose: () => void; onSaved: () => void
}) {
  const [unitId, setUnitId] = useState(units[0]?.id ?? '')
  const [professionalId, setProfessionalId] = useState('')
  const [until, setUntil] = useState(today)
  const [lines, setLines] = useState<Line[]>([])
  const [method, setMethod] = useState<(typeof METHODS)[number]['value']>('pix')
  const [paidOn, setPaidOn] = useState(today)
  const [note, setNote] = useState('')
  const ready = lines.filter((l) => l.amount_cents && l.description.trim().length >= 3)
  const params = new URLSearchParams({ unit_id: unitId, professional_id: professionalId, until })
  ready.forEach((l, i) => { params.set(`lines[${i}][kind]`, l.kind); params.set(`lines[${i}][amount_cents]`, String(l.amount_cents)) })
  const preview = useQuery({
    queryKey: ['payout-preview', orgId, params.toString()], enabled: !!unitId && !!professionalId && !!until,
    queryFn: () => api.get<{ data: PayoutPreview }>(`/organizations/${orgId}/commission-payouts/preview?${params}`),
    placeholderData: (prev) => prev,
  })
  const pv = preview.data?.data
  const save = useMutation({
    mutationFn: () => api.post<{ data: PayoutDetail }>(`/organizations/${orgId}/commission-payouts`, {
      unit_id: unitId, professional_id: professionalId, until, expected_count: pv?.count, method, paid_on: paidOn, note: note.trim() || null,
      lines: ready.map((l) => ({ kind: l.kind, description: l.description.trim(), amount_cents: l.amount_cents })),
    }),
    onSuccess: (r) => { toast.success(`Recibo ${r.data.code} emitido. O profissional já pode assinar no aplicativo.`); onSaved() },
  })
  const fields = save.error instanceof ApiError ? save.error.fields : undefined
  const setLine = (i: number, patch: Partial<Line>) => setLines(lines.map((l, k) => (k === i ? { ...l, ...patch } : l)))

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title="Novo acerto" description="Registra o que você pagou ao profissional e emite o recibo para ele assinar."
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button>
        <Button loading={save.isPending} disabled={!pv?.can_issue || lines.length !== ready.length} onClick={() => save.mutate()}>Emitir recibo</Button></>}>
      <div className="flex flex-col gap-5">
        <ErrorAlert error={save.error} />
        {units.length > 1 && (
          <SelectField label="Unidade" value={unitId} onChange={(e) => setUnitId(e.target.value)}>
            {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </SelectField>
        )}
        <SelectField label="Profissional" value={professionalId} onChange={(e) => setProfessionalId(e.target.value)}>
          <option value="">Escolha…</option>
          {professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </SelectField>
        <TextField label="Comissão liberada até" type="date" max={today} value={until} onChange={(e) => setUntil(e.target.value)} error={fields?.until} />

        {professionalId && (preview.isPending ? <Skeleton className="h-24 w-full rounded-2xl" /> : preview.error ? <ErrorAlert error={preview.error} /> : pv && (
          <Card className="p-4">
            <p className="text-sm text-muted">{pv.count} {pv.count === 1 ? 'serviço' : 'serviços'}{pv.from ? ` de ${pv.from.split('-').reverse().join('/')} a ${pv.to?.split('-').reverse().join('/')}` : ''}</p>
            <ul className="mt-2 text-sm">
              <li className="flex justify-between py-1"><span>Comissão liberada</span><span className="tabular-nums">{pv.commission_label}</span></li>
              <li className="flex justify-between py-1"><span>Bônus</span><span className="tabular-nums">+ {pv.bonus_label}</span></li>
              <li className="flex justify-between py-1"><span>Vales e adiantamentos</span><span className="tabular-nums">− {pv.advance_label}</span></li>
              <li className="mt-1 flex justify-between border-t border-line pt-2 text-base font-bold text-ink"><span>Valor líquido</span><span className="tabular-nums">{pv.net_label}</span></li>
            </ul>
            {pv.notice && <p className="mt-2 text-sm text-muted">{pv.notice}</p>}
            {pv.problem && <p className="mt-2 text-sm text-danger">{pv.problem}</p>}
          </Card>
        ))}

        <section className="flex flex-col gap-3">
          <div className="flex items-center justify-between">
            <h3 className="font-semibold text-ink">Vales e bônus</h3>
            <Button variant="ghost" size="sm" icon={<Plus className="size-4" aria-hidden />} disabled={lines.length >= 10}
              onClick={() => setLines([...lines, { kind: 'advance', description: '', amount_cents: null }])}>Adicionar</Button>
          </div>
          {lines.map((l, i) => (
            <Card key={i} className="flex flex-col gap-3 p-3">
              <div className="flex items-end gap-2">
                <div className="flex-1"><Segmented label="Tipo" value={l.kind} onChange={(kind) => setLine(i, { kind })} options={[{ value: 'advance', label: 'Vale/adiantamento' }, { value: 'bonus', label: 'Bônus' }]} /></div>
                <Button variant="ghost" size="icon" aria-label="Remover" onClick={() => setLines(lines.filter((_, k) => k !== i))}><Trash2 className="size-4" /></Button>
              </div>
              <TextField label="Descrição" maxLength={120} placeholder={l.kind === 'advance' ? 'Ex.: Vale dia 10' : 'Ex.: Meta da semana'} value={l.description} onChange={(e) => setLine(i, { description: e.target.value })} />
              <MoneyField label="Valor" cents={l.amount_cents} onChange={(amount_cents) => setLine(i, { amount_cents })} />
            </Card>
          ))}
        </section>

        <Segmented label="Como você pagou" value={method} onChange={setMethod} options={METHODS.map((m) => ({ value: m.value, label: m.label }))} />
        <p className="-mt-3 text-xs text-muted">Só registro: o BarberVix não faz o pagamento.</p>
        <TextField label="Data do pagamento" type="date" max={today} value={paidOn} onChange={(e) => setPaidOn(e.target.value)} error={fields?.paid_on} />
        <TextField label="Observação (opcional)" maxLength={200} value={note} onChange={(e) => setNote(e.target.value)} />
      </div>
    </Sheet>
  )
}
