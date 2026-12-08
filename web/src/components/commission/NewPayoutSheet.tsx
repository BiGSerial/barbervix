import { useMutation, useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../../api/client'
import type { Option, PayoutDetail, PayoutPreview } from '../../api/types'
import { Sheet } from '../overlay'
import { Button, Card, ErrorAlert, Segmented, SelectField, Skeleton, TextField } from '../ui'

const METHODS = [{ value: 'pix', label: 'Pix' }, { value: 'cash', label: 'Dinheiro' }, { value: 'transfer', label: 'Transferência' }, { value: 'other', label: 'Outra' }] as const

/** Novo acerto (1.14, R2–R6; 1.15). Comissão, vales, bônus e consumo já registrados vêm da prévia do servidor. */
export function NewPayoutSheet({ orgId, units, professionals, today, onClose, onSaved }: {
  orgId: string; units: Option[]; professionals: Option[]; today: string; onClose: () => void; onSaved: () => void
}) {
  const [unitId, setUnitId] = useState(units[0]?.id ?? '')
  const [professionalId, setProfessionalId] = useState('')
  const [until, setUntil] = useState(today)
  const [method, setMethod] = useState<(typeof METHODS)[number]['value']>('pix')
  const [paidOn, setPaidOn] = useState(today)
  const [note, setNote] = useState('')
  const params = new URLSearchParams({ unit_id: unitId, professional_id: professionalId, until })
  const preview = useQuery({
    queryKey: ['payout-preview', orgId, params.toString()], enabled: !!unitId && !!professionalId && !!until,
    queryFn: () => api.get<{ data: PayoutPreview }>(`/organizations/${orgId}/commission-payouts/preview?${params}`),
    placeholderData: (prev) => prev,
  })
  const pv = preview.data?.data
  const save = useMutation({
    mutationFn: () => api.post<{ data: PayoutDetail }>(`/organizations/${orgId}/commission-payouts`, {
      unit_id: unitId, professional_id: professionalId, until, method, paid_on: paidOn, note: note.trim() || null,
      expected_count: pv?.count, expected_consumption: pv?.consumption_count, expected_adjustments: pv?.adjustment_count,
    }),
    onSuccess: (r) => { toast.success(`Recibo ${r.data.code} emitido. O profissional já pode assinar no aplicativo.`); onSaved() },
  })
  const fields = save.error instanceof ApiError ? save.error.fields : undefined

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title="Novo acerto" description="Registra o que você pagou ao profissional e emite o recibo para ele assinar."
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button>
        <Button loading={save.isPending} disabled={!pv?.can_issue} onClick={() => save.mutate()}>Emitir recibo</Button></>}>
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
              <li className="flex justify-between py-1"><span>Consumo de produtos{pv.consumption_count > 0 ? ` (${pv.consumption_count})` : ''}</span><span className="tabular-nums">− {pv.consumption_label}</span></li>
              <li className="mt-1 flex justify-between border-t border-line pt-2 text-base font-bold text-ink"><span>Valor líquido</span><span className="tabular-nums">{pv.net_label}</span></li>
            </ul>
            {pv.notice && <p className="mt-2 text-sm text-muted">{pv.notice}</p>}
            {pv.problem && <p className="mt-2 text-sm text-danger">{pv.problem}</p>}
          </Card>
        ))}

        <p className="-mt-2 text-sm text-muted">Vales, bônus e consumo entram do que já foi registrado na conta do profissional até a data escolhida (em <strong>Conta da equipe</strong>).</p>

        <Segmented label="Como você pagou" value={method} onChange={setMethod} options={METHODS.map((m) => ({ value: m.value, label: m.label }))} />
        <p className="-mt-3 text-xs text-muted">Só registro: o BarberVix não faz o pagamento.</p>
        <TextField label="Data do pagamento" type="date" max={today} value={paidOn} onChange={(e) => setPaidOn(e.target.value)} error={fields?.paid_on} />
        <TextField label="Observação (opcional)" maxLength={200} value={note} onChange={(e) => setNote(e.target.value)} />
      </div>
    </Sheet>
  )
}
