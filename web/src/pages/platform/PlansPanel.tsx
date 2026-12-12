import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Layers, Plus } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../api/client'
import { MoneyField } from '../../components/forms'
import { Modal } from '../../components/overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, Switch, TextField } from '../../components/ui'
import { fieldErrors } from '../../lib/errors'
import { brl } from '../../lib/money'
import type { Plan } from './types'

const limitText = (n: number | null, unit: string) => (n === null ? `${unit} sem limite` : `até ${n.toLocaleString('pt-BR')} ${unit}`)

/** Planos da BarberVix (PL): limites copiados para as barbearias do plano; plano não se apaga, desativa. */
export function PlansPanel() {
  const plans = useQuery({ queryKey: ['platform', 'plans'], queryFn: () => api.get<{ data: Plan[] }>('/platform/plans') })
  const [editing, setEditing] = useState<Plan | 'new' | null>(null)

  return (
    <section>
      <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
        <p className="max-w-2xl text-sm text-muted">Os limites do plano valem para todas as barbearias nele. Mudar o preço só vale para as próximas cobranças.</p>
        <Button icon={<Plus className="size-4" />} onClick={() => setEditing('new')}>Novo plano</Button>
      </div>
      {plans.isLoading ? <ListSkeleton rows={3} /> : plans.error ? <ErrorAlert error={plans.error} /> : plans.data!.data.length === 0 ? (
        <EmptyState icon={<Layers className="size-6" />} title="Nenhum plano ainda" description="Crie o primeiro plano para atribuir às barbearias." />
      ) : (
        <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          {plans.data!.data.map((p) => (
            <li key={p.id}>
              <button type="button" className="block h-full w-full text-left" onClick={() => setEditing(p)}>
                <Card className="flex h-full flex-col gap-3 p-5 transition hover:border-brand-text">
                  <div className="flex items-start justify-between gap-2">
                    <span className="font-display text-lg font-semibold text-ink">{p.name}</span>
                    {!p.active && <Badge>Desativado</Badge>}
                  </div>
                  <p className="text-2xl font-semibold tabular-nums text-ink">{brl(p.monthly_price_cents)}<span className="text-sm font-normal text-muted"> /mês</span></p>
                  <ul className="flex flex-col gap-1 text-sm text-muted">
                    <li>{limitText(p.max_units, 'unidades')}</li>
                    <li>{limitText(p.max_professionals, 'profissionais')}</li>
                    <li>{limitText(p.max_storage_mb, 'MB de arquivos')}</li>
                    <li>{limitText(p.max_emails_month, 'e-mails/mês')}</li>
                    <li>{p.includes_customization ? 'Com personalização (temas e cores)' : 'Sem personalização'}</li>
                  </ul>
                  <p className="mt-auto text-sm text-ink">{p.clients ?? 0} {p.clients === 1 ? 'cliente' : 'clientes'}</p>
                </Card>
              </button>
            </li>
          ))}
        </ul>
      )}
      {editing && <PlanDialog plan={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
    </section>
  )
}

function PlanDialog({ plan, onClose }: { plan: Plan | null; onClose: () => void }) {
  const client = useQueryClient()
  const [form, setForm] = useState({
    name: plan?.name ?? '', monthly_price_cents: plan?.monthly_price_cents ?? null as number | null,
    max_units: plan?.max_units?.toString() ?? '', max_professionals: plan?.max_professionals?.toString() ?? '',
    max_storage_mb: plan?.max_storage_mb?.toString() ?? '', max_emails_month: plan?.max_emails_month?.toString() ?? '',
    includes_customization: plan?.includes_customization ?? false, active: plan?.active ?? true,
  })
  const num = (v: string) => (v.trim() === '' ? null : Number(v))
  const save = useMutation({
    mutationFn: () => {
      const body = { ...form, monthly_price_cents: form.monthly_price_cents ?? 0, max_units: num(form.max_units), max_professionals: num(form.max_professionals),
        max_storage_mb: num(form.max_storage_mb), max_emails_month: num(form.max_emails_month) }
      return plan ? api.patch(`/platform/plans/${plan.id}`, body) : api.post('/platform/plans', body)
    },
    onSuccess: () => {
      toast.success(plan ? 'Plano salvo. Os limites já valem para as barbearias dele.' : 'Plano criado.')
      void client.invalidateQueries({ queryKey: ['platform'] })
      onClose()
    },
  })
  const errs = fieldErrors(save.error)
  const field = (key: 'max_units' | 'max_professionals' | 'max_storage_mb' | 'max_emails_month', label: string) => (
    <TextField label={label} type="number" min={1} inputMode="numeric" value={form[key]} error={errs[key]} hint="Vazio = sem limite."
      onChange={(e) => setForm((f) => ({ ...f, [key]: e.target.value }))} />
  )

  return (
    <Modal open onOpenChange={(o) => !o && onClose()} size="md" title={plan ? `Plano ${plan.name}` : 'Novo plano'}
      footer={<div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button type="submit" form="plan-form" loading={save.isPending}>Salvar</Button></div>}>
      <form id="plan-form" className="grid gap-4 sm:grid-cols-2" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <TextField label="Nome" value={form.name} required maxLength={60} autoFocus error={errs.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} />
        <MoneyField label="Mensalidade" cents={form.monthly_price_cents} error={errs.monthly_price_cents} onChange={(c) => setForm((f) => ({ ...f, monthly_price_cents: c }))} />
        {field('max_units', 'Unidades')}
        {field('max_professionals', 'Profissionais ativos')}
        {field('max_storage_mb', 'Arquivos (MB)')}
        {field('max_emails_month', 'E-mails por mês')}
        <div className="sm:col-span-2 flex flex-col gap-3">
          <Switch label="Personalização (temas e cores)" checked={form.includes_customization} onChange={(v) => setForm((f) => ({ ...f, includes_customization: v }))} />
          <Switch label="Plano ativo" checked={form.active} description={form.active ? 'Pode ser escolhido para novas barbearias.' : 'Continua nas barbearias que já o usam, mas não pode ser escolhido.'}
            onChange={(v) => setForm((f) => ({ ...f, active: v }))} />
        </div>
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} className="sm:col-span-2" />}
      </form>
    </Modal>
  )
}
