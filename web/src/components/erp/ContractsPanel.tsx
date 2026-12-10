import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { FileSignature, Plus } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../api/client'
import { MoneyField } from '../forms'
import { Modal } from '../overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, SelectField, TextField } from '../ui'
import { fieldErrors } from '../../lib/errors'
import { Notice, ReasonModal } from './common'

type Kind = { key: string; label: string; share_label: string }
type Contract = {
  id: string; kind: string; kind_label: string; share_label: string; starts_on: string; starts_label: string; ends_on: string | null; ends_label: string | null
  reference: string | null; signed_on: string | null; union_registered_on: string | null; salary_cents: number | null; salary_label: string | null
  chair_rent_cents: number | null; chair_rent_label: string | null; chair_rent_period: string | null; notes: string | null; end_reason: string | null
  active: boolean; regular: boolean; warnings: string[]; allowed_actions: ('update' | 'end')[]
}
type ContractsResponse = { data: Contract[]; meta: { kinds: Kind[]; rent_periods: Record<string, string> } }

/** Vínculos do profissional por vigência (1.24c). Classificação e pendências vêm do servidor. */
export function ContractsPanel({ orgId, professionalId }: { orgId: string; professionalId: string }) {
  const key = ['contracts', orgId, professionalId]
  const qc = useQueryClient()
  const q = useQuery({ queryKey: key, queryFn: () => api.get<ContractsResponse>(`/organizations/${orgId}/professionals/${professionalId}/contracts`) })
  const [creating, setCreating] = useState(false)
  const [ending, setEnding] = useState<Contract | null>(null)
  const refresh = () => void qc.invalidateQueries({ queryKey: key })
  if (q.isPending) return <ListSkeleton />
  if (q.error) return <ErrorAlert error={q.error} />
  const { data, meta } = q.data!
  return (
    <div className="flex flex-col gap-4">
      <Notice tone="info">O vínculo diz como o valor de cada atendimento entra no resultado: comissão de empregado é custo; cota-parte de parceiro (Lei 13.352/2016) só é tratada como receita do parceiro com a parceria homologada e validada pelo contador. Registro gerencial: o enquadramento tributário é do contador.</Notice>
      <div className="flex justify-end">
        <Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setCreating(true)}>Novo vínculo</Button>
      </div>
      {data.length === 0 ? (
        <EmptyState icon={<FileSignature className="size-6" aria-hidden />} title="Sem vínculo registrado" description="Enquanto não houver, os valores entram como comissão e aparecem como pendência." />
      ) : data.map((c) => (
        <Card key={c.id} className="flex flex-col gap-2">
          <div className="flex flex-wrap items-center gap-2">
            <p className="font-medium text-ink">{c.kind_label}</p>
            {c.active && <Badge tone="success">Vigente</Badge>}
            {!c.regular && <Badge tone="warn">Pendente</Badge>}
            <span className="ml-auto text-sm text-muted">{c.starts_label} — {c.ends_label ?? 'sem fim'}</span>
          </div>
          <p className="text-sm text-muted">
            {[c.reference && `Contrato ${c.reference}`, c.union_registered_on && `homologado em ${c.union_registered_on.split('-').reverse().join('/')}`,
              c.salary_label && `salário ${c.salary_label}`, c.chair_rent_label && `aluguel ${c.chair_rent_label}`, `valores: ${c.share_label.toLowerCase()}`].filter(Boolean).join(' · ')}
          </p>
          {c.end_reason && <p className="text-sm text-muted">Encerrado: {c.end_reason}</p>}
          {c.warnings.map((w) => <Notice key={w}>{w}</Notice>)}
          {c.allowed_actions.includes('end') && (
            <div className="flex justify-end"><Button size="sm" variant="ghost" onClick={() => setEnding(c)}>Encerrar</Button></div>
          )}
        </Card>
      ))}
      {creating && <ContractModal orgId={orgId} professionalId={professionalId} kinds={meta.kinds} periods={meta.rent_periods} onClose={() => setCreating(false)} onSaved={refresh} />}
      {ending && <EndContractModal orgId={orgId} contract={ending} onClose={() => setEnding(null)} onSaved={refresh} />}
    </div>
  )
}

function ContractModal({ orgId, professionalId, kinds, periods, onClose, onSaved }: {
  orgId: string; professionalId: string; kinds: Kind[]; periods: Record<string, string>; onClose: () => void; onSaved: () => void
}) {
  const [form, setForm] = useState({ kind: 'employee', starts_on: '', reference: '', signed_on: '', union_registered_on: '', salary_cents: null as number | null, chair_rent_cents: null as number | null, chair_rent_period: 'month', notes: '' })
  const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) => setForm((f) => ({ ...f, [k]: v }))
  const save = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/professionals/${professionalId}/contracts`, {
      ...form, reference: form.reference || null, signed_on: form.signed_on || null, union_registered_on: form.union_registered_on || null, notes: form.notes || null,
    }),
    onSuccess: () => { onSaved(); toast.success('Vínculo registrado. O anterior foi encerrado na véspera.'); onClose() },
  })
  const errs = fieldErrors(save.error)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Novo vínculo" description="Vale a partir da data de início; o vínculo vigente termina na véspera. Acertos já emitidos não mudam." size="md"
      footer={<>
        <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
        <Button type="submit" form="contract-form" loading={save.isPending}>Registrar</Button>
      </>}>
      <form id="contract-form" className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <div className="grid gap-4 sm:grid-cols-2">
          <SelectField label="Tipo" value={form.kind} onChange={(e) => set('kind', e.target.value)} error={errs.kind}>
            {kinds.map((k) => <option key={k.key} value={k.key}>{k.label}</option>)}
          </SelectField>
          <TextField label="Referência do contrato (opcional)" maxLength={80} value={form.reference} onChange={(e) => set('reference', e.target.value)} error={errs.reference} />
        </div>
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField label="Início" type="date" required value={form.starts_on} onChange={(e) => set('starts_on', e.target.value)} error={errs.starts_on} />
          <TextField label="Assinado em (opcional)" type="date" value={form.signed_on} onChange={(e) => set('signed_on', e.target.value)} error={errs.signed_on} />
        </div>
        {form.kind === 'partner' && (
          <TextField label="Homologação da parceria (data)" type="date" value={form.union_registered_on} hint="Sem ela, os valores seguem como comissão até a regularização."
            onChange={(e) => set('union_registered_on', e.target.value)} error={errs.union_registered_on} />
        )}
        {form.kind === 'employee' && <MoneyField label="Salário informado (opcional)" cents={form.salary_cents} onChange={(v) => set('salary_cents', v)} error={errs.salary_cents} />}
        {form.kind === 'chair_renter' && (
          <div className="grid gap-4 sm:grid-cols-2">
            <MoneyField label="Aluguel da cadeira" cents={form.chair_rent_cents} onChange={(v) => set('chair_rent_cents', v)} error={errs.chair_rent_cents} />
            <SelectField label="Período" value={form.chair_rent_period} onChange={(e) => set('chair_rent_period', e.target.value)}>
              {Object.entries(periods).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
            </SelectField>
          </div>
        )}
        <TextField label="Observação (opcional)" maxLength={300} value={form.notes} onChange={(e) => set('notes', e.target.value)} error={errs.notes} />
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}
      </form>
    </Modal>
  )
}

function EndContractModal({ orgId, contract, onClose, onSaved }: { orgId: string; contract: Contract; onClose: () => void; onSaved: () => void }) {
  const [endsOn, setEndsOn] = useState(contract.ends_on ?? '')
  return (
    <ReasonModal title={`Encerrar ${contract.kind_label}`} description="Informe o último dia do vínculo e o motivo." confirmLabel="Encerrar"
      onConfirm={(reason) => {
        if (!endsOn) return Promise.reject(new Error('Informe o último dia.'))
        return api.post(`/organizations/${orgId}/contracts/${contract.id}/end`, { ends_on: endsOn, reason }).then(() => { onSaved(); toast.success('Vínculo encerrado.') })
      }}
      onClose={onClose}>
      <TextField label="Último dia" type="date" value={endsOn} onChange={(e) => setEndsOn(e.target.value)} />
    </ReasonModal>
  )
}
