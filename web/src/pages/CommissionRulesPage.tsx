import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Percent, Plus } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../api/client'
import type { CommissionRuleView, Option } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { MoneyField } from '../components/forms'
import { ConfirmDialog, Modal, Sheet } from '../components/overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, PageHeader, Segmented, SelectField, Skeleton, Switch, TextField } from '../components/ui'
import { errorMessage } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'

type Response = { data: CommissionRuleView[]; meta: { today: string; units: Option[]; professionals: Option[]; services: Option[]; explanation: string } }

export function CommissionRulesPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  useDocumentTitle('Regras de comissão')
  const key = ['commission-rules', org.id]
  const list = useQuery({ queryKey: key, queryFn: () => api.get<Response>(`/organizations/${org.id}/commission-rules`) })
  const [creating, setCreating] = useState(false)
  const [ending, setEnding] = useState<CommissionRuleView | null>(null)
  const [deleting, setDeleting] = useState<CommissionRuleView | null>(null)
  const refresh = () => void client.invalidateQueries({ queryKey: key })
  const remove = useMutation({
    mutationFn: (id: string) => api.delete(`/organizations/${org.id}/commission-rules/${id}`),
    onSuccess: () => { toast.success('Regra excluída.'); setDeleting(null); refresh() },
    onError: (e) => toast.error(errorMessage(e)),
  })

  return (
    <>
      <PageHeader title="Regras de comissão" description={list.data?.meta.explanation}
        action={<Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setCreating(true)}>Nova regra</Button>} />
      {list.isPending ? <Skeleton className="h-48 w-full rounded-2xl" /> : list.error ? <ErrorAlert error={list.error} /> : list.data.data.length === 0 ? (
        <EmptyState icon={<Percent className="size-6" aria-hidden />} title="Nenhuma regra" description="Sem regra, a comissão sai R$ 0,00 e aparece como “sem regra”. Comece por uma regra geral." />
      ) : (
        <Card><ul className="divide-y divide-line">
          {list.data.data.map((r) => (
            <li key={r.id} className={`flex flex-wrap items-center gap-3 p-3 sm:px-4 ${r.state === 'ended' ? 'opacity-60' : ''}`}>
              <span className="grid h-11 min-w-16 place-items-center rounded-xl bg-brand-soft px-2 font-bold tabular-nums text-brand">{r.value_label.replace(' por serviço', '')}</span>
              <div className="min-w-0 flex-1">
                <p className="truncate font-medium text-ink">{r.scope.professional} · {r.scope.service} · {r.scope.unit}</p>
                <p className="text-sm text-muted">{r.period_label}{r.pays_courtesy ? ' · paga cortesia' : ''}{r.value_label.endsWith('por serviço') ? ' · valor fixo por serviço' : ''}</p>
              </div>
              <Badge tone={r.state === 'current' ? 'success' : r.state === 'future' ? 'brand' : 'neutral'}>{r.state_label}</Badge>
              {r.allowed_actions.includes('end') && <Button size="sm" variant="secondary" onClick={() => setEnding(r)}>Encerrar</Button>}
              {r.allowed_actions.includes('delete') && <Button size="sm" variant="ghost" onClick={() => setDeleting(r)}>Excluir</Button>}
            </li>
          ))}
        </ul></Card>
      )}
      {creating && list.data && <RuleSheet orgId={org.id} meta={list.data.meta} onClose={() => setCreating(false)} onSaved={() => { setCreating(false); refresh() }} />}
      {ending && list.data && <EndDialog orgId={org.id} rule={ending} today={list.data.meta.today} onClose={() => setEnding(null)} onDone={() => { setEnding(null); refresh() }} />}
      <ConfirmDialog open={!!deleting} onOpenChange={(o) => !o && setDeleting(null)} title="Excluir regra futura?" description={deleting?.label ?? ''}
        confirmLabel="Excluir" tone="danger" loading={remove.isPending} onConfirm={() => deleting && remove.mutate(deleting.id)} />
    </>
  )
}

function RuleSheet({ orgId, meta, onClose, onSaved }: { orgId: string; meta: Response['meta']; onClose: () => void; onSaved: () => void }) {
  const [type, setType] = useState<'percent' | 'fixed'>('percent')
  const [percent, setPercent] = useState('')
  const [amount, setAmount] = useState<number | null>(null)
  const [scope, setScope] = useState({ unit_id: '', professional_id: '', service_id: '' })
  const [from, setFrom] = useState(meta.today)
  const [courtesy, setCourtesy] = useState(false)
  const save = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/commission-rules`, {
      type, valid_from: from, pays_courtesy: courtesy,
      percent_bp: type === 'percent' ? Math.round(Number(percent.replace(',', '.')) * 100) || null : null,
      amount_cents: type === 'fixed' ? amount : null,
      unit_id: scope.unit_id || null, professional_id: scope.professional_id || null, service_id: scope.service_id || null,
    }),
    onSuccess: () => { toast.success('Regra criada.'); onSaved() },
  })
  const fields = save.error instanceof ApiError ? save.error.fields : {}
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title="Nova regra de comissão" description="Regras não são editadas: para mudar, crie outra com nova data. A anterior do mesmo alcance é encerrada sozinha."
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button loading={save.isPending} onClick={() => save.mutate()}>Criar regra</Button></>}>
      <div className="flex flex-col gap-4">
        {save.error instanceof ApiError && <ErrorAlert error={save.error} />}
        <Segmented label="Tipo" value={type} onChange={setType} options={[{ value: 'percent', label: 'Percentual' }, { value: 'fixed', label: 'Valor fixo' }]} />
        {type === 'percent'
          ? <TextField label="Percentual (%)" inputMode="decimal" placeholder="40" value={percent} onChange={(e) => setPercent(e.target.value.replace(/[^\d,.]/g, ''))} error={fields.percent_bp} />
          : <MoneyField label="Valor por serviço" cents={amount} onChange={setAmount} hint="Nunca passa do valor líquido do serviço." error={fields.amount_cents} />}
        <SelectField label="Profissional" value={scope.professional_id} onChange={(e) => setScope({ ...scope, professional_id: e.target.value })} error={fields.professional_id}>
          <option value="">Todos os profissionais</option>
          {meta.professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </SelectField>
        <SelectField label="Serviço" value={scope.service_id} onChange={(e) => setScope({ ...scope, service_id: e.target.value })} error={fields.service_id}>
          <option value="">Todos os serviços</option>
          {meta.services.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </SelectField>
        {meta.units.length > 1 && (
          <SelectField label="Unidade" value={scope.unit_id} onChange={(e) => setScope({ ...scope, unit_id: e.target.value })} error={fields.unit_id}>
            <option value="">Todas as unidades</option>
            {meta.units.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </SelectField>
        )}
        <TextField label="Vale a partir de" type="date" min={meta.today} value={from} onChange={(e) => setFrom(e.target.value)} error={fields.valid_from} hint="Conta a data do atendimento." />
        <Switch label="Paga comissão em cortesia" description="Usa o preço cheio do serviço como base quando ele for cortesia." checked={courtesy} onChange={setCourtesy} />
      </div>
    </Sheet>
  )
}

function EndDialog({ orgId, rule, today, onClose, onDone }: { orgId: string; rule: CommissionRuleView; today: string; onClose: () => void; onDone: () => void }) {
  const [until, setUntil] = useState(today)
  const end = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/commission-rules/${rule.id}/end`, { valid_until: until }),
    onSuccess: () => { toast.success('Regra encerrada.'); onDone() },
  })
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Encerrar regra" description={rule.label}>
      <div className="flex flex-col gap-4">
        <ErrorAlert error={end.error} />
        <TextField label="Último dia de validade" type="date" min={today} value={until} onChange={(e) => setUntil(e.target.value)} />
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Voltar</Button><Button loading={end.isPending} onClick={() => end.mutate()}>Encerrar</Button></div>
      </div>
    </Modal>
  )
}
