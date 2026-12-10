import { useMutation, useQuery } from '@tanstack/react-query'
import { Download, FileCheck2, HandCoins } from 'lucide-react'
import { useState } from 'react'
import { ApiError, api } from '../../api/client'
import type { Option, PayoutDetail, PayoutPreview } from '../../api/types'
import { cx } from '../../lib/cx'
import { stepStates } from '../../lib/steps'
import { Modal } from '../overlay'
import { Done, Steps } from '../steps'
import { Button, ErrorAlert, Segmented, SelectField, Skeleton, TextField } from '../ui'

const METHODS = [{ value: 'pix', label: 'Pix' }, { value: 'cash', label: 'Dinheiro' }, { value: 'transfer', label: 'Transferência' }, { value: 'other', label: 'Outra' }] as const
const TITLES = ['Quem vai receber', 'Confira o valor', 'Como você pagou']

/**
 * Pagar o profissional e gerar o recibo (1.14, R2–R6; 1.15), em 3 passos.
 * Comissão, vales, bônus e consumo vêm da prévia do servidor; o recibo sai assinável e em PDF.
 */
export function NewPayoutSheet({ orgId, units, professionals, today, initialProfessional, onClose, onSaved }: {
  orgId: string; units: Option[]; professionals: Option[]; today: string; initialProfessional?: string; onClose: () => void; onSaved: () => void
}) {
  const [step, setStep] = useState(initialProfessional ? 1 : 0)
  const [unitId, setUnitId] = useState(units[0]?.id ?? '')
  const [professionalId, setProfessionalId] = useState(initialProfessional ?? '')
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
    onSuccess: () => onSaved(),
  })
  const fields = save.error instanceof ApiError ? save.error.fields : undefined
  const done = save.data?.data
  const name = professionals.find((p) => p.id === professionalId)?.name ?? ''

  return (
    <Modal open onOpenChange={(o) => !o && onClose()} size="lg" title="Pagar profissional e gerar recibo"
      description="O sistema soma a comissão, desconta vales e o que ele pegou da loja, e gera o recibo para ele assinar."
      footer={done ? <Button onClick={onClose}>Concluir</Button> : <>
        <Button variant="secondary" onClick={() => (step === 0 ? onClose() : setStep(step - 1))}>{step === 0 ? 'Cancelar' : 'Voltar'}</Button>
        {step < 2 ? <Button disabled={step === 0 ? !professionalId : !pv?.can_issue} onClick={() => setStep(step + 1)}>Continuar</Button>
          : <Button icon={<FileCheck2 className="size-4" aria-hidden />} loading={save.isPending} disabled={!pv?.can_issue} onClick={() => save.mutate()}>Gerar recibo</Button>}
      </>}>
      {done ? (
        <Done icon={<FileCheck2 className="size-7" aria-hidden />} title={`Recibo ${done.code} gerado`}
          actions={<a href={`/api/v1/organizations/${orgId}/commission-payouts/${done.id}/pdf`} download
            className="inline-flex min-h-[var(--control-h)] items-center gap-2 rounded-xl border border-line px-4 font-medium text-ink hover:bg-surface-2"><Download className="size-4" aria-hidden />Baixar PDF para imprimir</a>}>
          {done.professional.name} recebeu <strong className="text-ink">{done.net_label}</strong>. Ele pode assinar pelo próprio celular, no BarberVix, ou você imprime e ele assina no papel.
        </Done>
      ) : (
        <div className="flex flex-col gap-5">
          <Steps steps={stepStates(TITLES, step)} label="Pagar profissional" />
          <ErrorAlert error={save.error} />

          {step === 0 && (
            <div className="flex flex-col gap-4">
              {units.length > 1 && (
                <SelectField label="Unidade" value={unitId} onChange={(e) => setUnitId(e.target.value)}>
                  {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
                </SelectField>
              )}
              <fieldset>
                <legend className="mb-2 text-sm font-medium text-ink">Profissional</legend>
                <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                  {professionals.map((p) => (
                    <label key={p.id} className={cx('flex min-h-12 cursor-pointer items-center gap-3 rounded-xl border px-3 transition has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-brand-text',
                      professionalId === p.id ? 'border-brand bg-brand-soft text-brand-text' : 'border-line text-ink hover:bg-surface-2')}>
                      <input type="radio" name="professional" className="sr-only" checked={professionalId === p.id} onChange={() => setProfessionalId(p.id)} />
                      <HandCoins className="size-4 shrink-0" aria-hidden /><span className="truncate font-medium">{p.name}</span>
                    </label>
                  ))}
                </div>
              </fieldset>
              <TextField label="Pagar o que foi feito até" type="date" max={today} value={until} onChange={(e) => setUntil(e.target.value)} error={fields?.until}
                hint="Só entram atendimentos de caixas já fechados até essa data." />
            </div>
          )}

          {step === 1 && (preview.isPending ? <Skeleton className="h-40 w-full rounded-2xl" /> : preview.error ? <ErrorAlert error={preview.error} /> : pv && (
            <div className="flex flex-col gap-4">
              <div className="rounded-2xl bg-surface-2 p-5 text-center">
                <p className="text-muted">Valor a pagar para {name}</p>
                <p className="font-display text-4xl font-bold tabular-nums text-ink">{pv.net_label}</p>
                <p className="mt-1 text-sm text-muted">{pv.count} {pv.count === 1 ? 'atendimento' : 'atendimentos'}{pv.from ? ` de ${pv.from.split('-').reverse().join('/')} a ${pv.to?.split('-').reverse().join('/')}` : ''}</p>
              </div>
              <ul className="divide-y divide-line rounded-2xl border border-line text-sm">
                <Row label="Comissão dos atendimentos" value={pv.commission_label} />
                <Row label="Bônus" value={`+ ${pv.bonus_label}`} />
                <Row label="Vales e adiantamentos já pagos" value={`− ${pv.advance_label}`} />
                <Row label={`Produtos que ele pegou da loja${pv.consumption_count > 0 ? ` (${pv.consumption_count})` : ''}`} value={`− ${pv.consumption_label}`} />
              </ul>
              {pv.notice && <p className="text-sm text-muted">{pv.notice}</p>}
              {pv.problem && <p className="rounded-xl bg-danger-soft p-3 text-sm text-danger">{pv.problem}</p>}
              <p className="text-sm text-muted">Vale ou bônus faltando? Registre antes em <strong>Comissões → Conta da equipe</strong>.</p>
            </div>
          ))}

          {step === 2 && (
            <div className="grid gap-4 md:grid-cols-2">
              <div className="md:col-span-2">
                <Segmented label="Como você pagou" value={method} onChange={setMethod} options={METHODS.map((m) => ({ value: m.value, label: m.label }))} />
                <p className="mt-1 text-xs text-muted">Só registro: o BarberVix não faz o pagamento.</p>
              </div>
              <TextField label="Data do pagamento" type="date" max={today} value={paidOn} onChange={(e) => setPaidOn(e.target.value)} error={fields?.paid_on} />
              <TextField label="Observação (opcional)" maxLength={200} value={note} onChange={(e) => setNote(e.target.value)} />
            </div>
          )}
        </div>
      )}
    </Modal>
  )
}

function Row({ label, value }: { label: string; value: string }) {
  return <li className="flex justify-between gap-3 p-3"><span className="text-ink">{label}</span><span className="tabular-nums text-ink">{value}</span></li>
}
