import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Armchair, Plus } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { CollectionMeta, Station, Unit, UnitHoursDay } from '../api/types'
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
