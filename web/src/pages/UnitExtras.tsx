import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Armchair, Plus } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { CollectionMeta, Station, Unit, UnitHoursDay } from '../api/types'
import { Switch } from '../components/ui'
import { WeekEditor, type WeekDayValue } from '../components/forms'
import { Sheet } from '../components/overlay'
import { Badge, Button, ErrorAlert, Loading, TextField } from '../components/ui'
import { errorMessage, fieldErrors } from '../lib/errors'

type HoursResponse = { data: { days: UnitHoursDay[]; allowed_actions: string[] }; meta: { warnings: string[] } }

export function UnitHoursSheet({ orgId, unit, onClose }: { orgId: string; unit: Unit; onClose: () => void }) {
  const hours = useQuery({ queryKey: ['unit-hours', orgId, unit.id], queryFn: () => api.get<HoursResponse>(`/organizations/${orgId}/units/${unit.id}/hours`) })
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={`Funcionamento de ${unit.name}`}
      description="A agenda só oferece horários dentro destes intervalos.">
      {hours.isPending ? <Loading /> : hours.error ? <ErrorAlert error={hours.error} /> : (
        <HoursForm key={hours.dataUpdatedAt} orgId={orgId} unit={unit} data={hours.data.data} onSaved={onClose} />
      )}
    </Sheet>
  )
}

function HoursForm({ orgId, unit, data, onSaved }: { orgId: string; unit: Unit; data: HoursResponse['data']; onSaved: () => void }) {
  const client = useQueryClient()
  const [days, setDays] = useState<WeekDayValue[]>(data.days.map((d) => ({ weekday: d.weekday, label: d.label, work: d.intervals, breaks: [] })))
  const [warnings, setWarnings] = useState<string[]>([])
  const canEdit = data.allowed_actions.includes('update')
  const save = useMutation({
    mutationFn: () => api.put<HoursResponse>(`/organizations/${orgId}/units/${unit.id}/hours`, {
      days: days.map((d) => ({ weekday: d.weekday, intervals: d.work })),
    }),
    onSuccess: (res) => {
      client.setQueryData(['unit-hours', orgId, unit.id], res)
      void client.invalidateQueries({ queryKey: ['home', orgId] })
      if (res.meta.warnings.length) {
        setWarnings(res.meta.warnings)
        toast.warning('Horário salvo. Confira os expedientes indicados.')
      } else {
        toast.success('Horário salvo.')
        onSaved()
      }
    },
  })
  return (
    <div className="flex flex-col gap-4">
      <ErrorAlert error={save.error} />
      {warnings.length > 0 && (
        <div role="status" className="rounded-xl bg-warn-soft p-3 text-sm text-warn">
          <p className="font-semibold">Expedientes fora do novo horário:</p>
          <ul className="mt-1 list-disc pl-5">{warnings.map((w) => <li key={w}>{w}</li>)}</ul>
        </div>
      )}
      <WeekEditor days={days} onChange={setDays} emptyLabel="Fechado" defaultInterval={{ start: '09:00', end: '19:00' }} />
      {canEdit && <Button loading={save.isPending} onClick={() => save.mutate()}>Salvar horário</Button>}
    </div>
  )
}

type StationsResponse = { data: Station[]; meta: CollectionMeta }

export function StationsSheet({ orgId, unit, onClose }: { orgId: string; unit: Unit; onClose: () => void }) {
  const client = useQueryClient()
  const key = ['stations', orgId, unit.id]
  const stations = useQuery({ queryKey: key, queryFn: () => api.get<StationsResponse>(`/organizations/${orgId}/units/${unit.id}/stations`) })
  const [name, setName] = useState('')
  const [sector, setSector] = useState('')
  const canCreate = stations.data?.meta.allowed_actions.includes('create')

  const create = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/units/${unit.id}/stations`, { name, sector: sector || null }),
    onSuccess: () => { setName(''); void client.invalidateQueries({ queryKey: key }); toast.success('Cadeira adicionada.') },
  })
  const toggle = useMutation({
    mutationFn: (s: Station) => api.patch(`/organizations/${orgId}/units/${unit.id}/stations/${s.id}`, { status: s.status === 'active' ? 'inactive' : 'active' }),
    onSuccess: () => void client.invalidateQueries({ queryKey: key }),
    onError: (e) => toast.error(errorMessage(e)),
  })
  const errors = fieldErrors(create.error)
  const submit = (e: FormEvent) => { e.preventDefault(); create.mutate() }
  const suggestion = `Cadeira ${(stations.data?.data.length ?? 0) + 1}`

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={`Cadeiras de ${unit.name}`}
      description="Onde o atendimento acontece. Aparecem no painel de chamadas.">
      <div className="flex flex-col gap-5">
        {stations.isPending ? <Loading /> : stations.error ? <ErrorAlert error={stations.error} /> : (
          stations.data.data.length === 0 ? <p className="text-muted">Nenhuma cadeira cadastrada.</p> : (
            <ul className="flex flex-col gap-2">
              {stations.data.data.map((s) => (
                <li key={s.id} className="flex items-center gap-3 rounded-xl border border-line p-3">
                  <Armchair className="size-5 text-brand-text" aria-hidden />
                  <span className="flex-1">
                    <span className="font-medium text-ink">{s.name}</span>
                    {s.sector && <span className="text-sm text-muted"> · {s.sector}</span>}
                  </span>
                  {s.status === 'inactive' && <Badge>Fora de uso</Badge>}
                  {s.allowed_actions.includes('update') && (
                    <Button variant="ghost" size="sm" onClick={() => toggle.mutate(s)}>{s.status === 'active' ? 'Tirar de uso' : 'Voltar a usar'}</Button>
                  )}
                </li>
              ))}
            </ul>
          )
        )}
        {canCreate && (
          <form onSubmit={submit} className="flex flex-col gap-3 rounded-2xl bg-surface-2 p-4">
            <ErrorAlert error={create.error} />
            <div className="grid grid-cols-2 gap-3">
              <TextField label="Nome" placeholder={suggestion} value={name} onChange={(e) => setName(e.target.value)} error={errors.name} required />
              <TextField label="Setor (opcional)" placeholder="Ex.: Salão" value={sector} onChange={(e) => setSector(e.target.value)} error={errors.sector} />
            </div>
            <Button type="submit" variant="secondary" icon={<Plus className="size-4" aria-hidden />} loading={create.isPending}>Adicionar cadeira</Button>
          </form>
        )}
      </div>
    </Sheet>
  )
}

type MethodRow = { id: string; name: string; kind: string; kind_label: string; active: boolean; settle_days: number; fee_bp: number; fee_label: string; defers_cash: boolean; allowed_actions: string[] }
type MethodsResponse = { data: MethodRow[]; meta: { kinds: { value: string; label: string }[]; allowed_actions: string[]; notice: string } }

/** Prazo e taxa do cartão (1.24, F20): valem para as vendas daqui em diante. */
function CardFees({ method, saving, onSave }: { method: MethodRow; saving: boolean; onSave: (body: { settle_days: number; fee_bp: number }) => void }) {
  const [days, setDays] = useState(String(method.settle_days))
  const [fee, setFee] = useState((method.fee_bp / 100).toFixed(2).replace('.', ','))
  const feeBp = Math.round(Number(fee.replace(',', '.')) * 100)
  const changed = Number(days) !== method.settle_days || feeBp !== method.fee_bp
  return (
    <div className="flex flex-wrap items-end gap-2">
      <div className="w-32"><TextField label="Cai em (dias)" inputMode="numeric" value={days} onChange={(e) => setDays(e.target.value.replace(/\D/g, '').slice(0, 2))} /></div>
      <div className="w-32"><TextField label="Taxa (%)" inputMode="decimal" value={fee} onChange={(e) => setFee(e.target.value.replace(/[^\d,]/g, '').slice(0, 5))} /></div>
      <Button size="sm" variant="secondary" disabled={!changed || Number.isNaN(feeBp)} loading={saving} onClick={() => onSave({ settle_days: Number(days || 0), fee_bp: feeBp })}>Salvar prazo e taxa</Button>
    </div>
  )
}

/** Formas de pagamento da unidade (1.7): só registro, sem integração. */
export function PaymentMethodsSheet({ orgId, unit, onClose }: { orgId: string; unit: Unit; onClose: () => void }) {
  const client = useQueryClient()
  const key = ['payment-methods', orgId, unit.id]
  const list = useQuery({ queryKey: key, queryFn: () => api.get<MethodsResponse>(`/organizations/${orgId}/units/${unit.id}/payment-methods`) })
  const [name, setName] = useState('')
  const refresh = () => { void client.invalidateQueries({ queryKey: key }); void client.invalidateQueries({ queryKey: ['cash', orgId] }) }
  const add = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/units/${unit.id}/payment-methods`, { name, kind: 'other' }),
    onSuccess: () => { setName(''); refresh(); toast.success('Forma incluída.') },
  })
  const update = useMutation({
    mutationFn: ({ id, body }: { id: string; body: Record<string, unknown> }) => api.patch(`/organizations/${orgId}/units/${unit.id}/payment-methods/${id}`, body),
    onSuccess: refresh,
    onError: (e) => toast.error(errorMessage(e)),
  })
  const submit = (e: FormEvent) => { e.preventDefault(); add.mutate() }
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={`Formas de pagamento · ${unit.name}`} description={list.data?.meta.notice}>
      {list.isPending ? <Loading /> : list.error ? <ErrorAlert error={list.error} /> : (
        <div className="flex flex-col gap-5">
          <ul className="flex flex-col gap-2">
            {list.data.data.map((m) => (
              <li key={m.id} className="flex flex-col gap-3 rounded-2xl border border-line p-3">
                <div className="flex items-center gap-3">
                  <div className="min-w-0 flex-1">
                    <p className="font-medium text-ink">{m.name}</p>
                    <p className="text-sm text-muted">
                      {m.kind_label}
                      {m.kind === 'account' && ' · vira conta a receber do cliente; não entra no caixa'}
                      {m.defers_cash && m.kind !== 'account' && ` · cai em ${m.settle_days} dia(s), taxa ${m.fee_label}`}
                    </p>
                  </div>
                  {m.allowed_actions.includes('toggle')
                    ? <Switch label={m.active ? 'Ativa' : 'Inativa'} checked={m.active} onChange={(v) => update.mutate({ id: m.id, body: { active: v } })} />
                    : <Badge>{m.active ? 'Sempre ativa' : 'Inativa'}</Badge>}
                </div>
                {m.allowed_actions.includes('fees') && <CardFees method={m} saving={update.isPending} onSave={(body) => update.mutate({ id: m.id, body })} />}
              </li>
            ))}
          </ul>
          {list.data.meta.allowed_actions.includes('create') && (
            <form onSubmit={submit} className="flex items-end gap-2">
              <div className="flex-1"><TextField label="Outra forma" placeholder="Ex.: Vale-presente" maxLength={30} value={name} onChange={(e) => setName(e.target.value)} error={fieldErrors(add.error).name} /></div>
              <Button type="submit" icon={<Plus className="size-4" aria-hidden />} loading={add.isPending} disabled={name.trim().length < 2}>Incluir</Button>
            </form>
          )}
        </div>
      )}
    </Sheet>
  )
}
