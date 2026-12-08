import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { type FormEvent, useState } from 'react'
import { api } from '../api/client'
import type { CollectionMeta, Unit } from '../api/types'
import { useCurrentOrg } from '../components/Layout'
import { Button, ErrorAlert, fieldErrors, Loading, PageHeader, SelectField, StatusBadge, TextField } from '../components/ui'

const TIMEZONES = [
  'America/Sao_Paulo', 'America/Bahia', 'America/Fortaleza', 'America/Recife', 'America/Belem',
  'America/Manaus', 'America/Cuiaba', 'America/Campo_Grande', 'America/Porto_Velho',
  'America/Boa_Vista', 'America/Rio_Branco', 'America/Noronha',
]

type FormState = {
  name: string; timezone: string; phone: string; address_line: string; city: string; state: string
  latitude: string; longitude: string; checkin_radius_m: string
}

const empty: FormState = {
  name: '', timezone: 'America/Sao_Paulo', phone: '', address_line: '', city: '', state: '',
  latitude: '', longitude: '', checkin_radius_m: '150',
}

const toForm = (u: Unit): FormState => ({
  name: u.name, timezone: u.timezone, phone: u.phone ?? '', address_line: u.address_line ?? '',
  city: u.city ?? '', state: u.state ?? '', latitude: u.latitude?.toString() ?? '',
  longitude: u.longitude?.toString() ?? '', checkin_radius_m: String(u.checkin_radius_m),
})

/** Converte o formulário para o corpo da requisição (sem validar: quem valida é o servidor). */
const toPayload = (f: FormState) => ({
  name: f.name, timezone: f.timezone, phone: f.phone || null, address_line: f.address_line || null,
  city: f.city || null, state: f.state || null,
  latitude: f.latitude === '' ? null : Number(f.latitude),
  longitude: f.longitude === '' ? null : Number(f.longitude),
  checkin_radius_m: Number(f.checkin_radius_m),
})

export function UnitsPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const units = useQuery({
    queryKey: ['units', org.id],
    queryFn: () => api.get<{ data: Unit[]; meta: CollectionMeta }>(`/organizations/${org.id}/units`),
  })
  const [editing, setEditing] = useState<Unit | 'new' | null>(null)

  const toggleStatus = useMutation({
    mutationFn: (u: Unit) => api.patch(`/organizations/${org.id}/units/${u.id}`, { status: u.status === 'active' ? 'inactive' : 'active' }),
    onSuccess: () => client.invalidateQueries({ queryKey: ['units', org.id] }),
  })

  if (units.isPending) return <Loading />
  if (units.error) return <ErrorAlert error={units.error} />

  return (
    <>
      <PageHeader
        title="Unidades"
        action={units.data.meta.allowed_actions.includes('create') && <Button onClick={() => setEditing('new')}>Nova unidade</Button>}
      />
      <ErrorAlert error={toggleStatus.error} />
      {editing && (
        <UnitForm
          orgId={org.id}
          unit={editing === 'new' ? null : editing}
          onDone={() => {
            setEditing(null)
            client.invalidateQueries({ queryKey: ['units', org.id] })
            client.invalidateQueries({ queryKey: ['me'] })
          }}
        />
      )}
      {units.data.data.length === 0 ? (
        <p className="rounded-xl border bg-white p-6 text-gray-700">Nenhuma unidade cadastrada ainda.</p>
      ) : (
        <ul className="grid gap-3 sm:grid-cols-2">
          {units.data.data.map((u) => (
            <li key={u.id} className="flex flex-col gap-2 rounded-xl border bg-white p-4">
              <div className="flex items-center justify-between gap-2">
                <h2 className="text-lg font-medium">{u.name}</h2>
                <StatusBadge active={u.status === 'active'} labels={['Ativa', 'Inativa']} />
              </div>
              <p className="text-sm text-gray-700">
                {[u.address_line, u.city, u.state].filter(Boolean).join(', ') || 'Endereço não informado'}
              </p>
              <p className="text-sm text-gray-700">
                Fuso: {u.timezone} · Raio de check-in: {u.checkin_radius_m} m
                {u.latitude === null && ' · sem localização (check-in só pela recepção)'}
              </p>
              {u.allowed_actions.includes('update') && (
                <div className="flex gap-2">
                  <Button variant="secondary" onClick={() => setEditing(u)}>Editar</Button>
                  <Button variant={u.status === 'active' ? 'danger' : 'secondary'} onClick={() => toggleStatus.mutate(u)}>
                    {u.status === 'active' ? 'Desativar' : 'Reativar'}
                  </Button>
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
    </>
  )
}

function UnitForm({ orgId, unit, onDone }: { orgId: string; unit: Unit | null; onDone: () => void }) {
  const [form, setForm] = useState<FormState>(unit ? toForm(unit) : empty)
  const save = useMutation({
    mutationFn: () =>
      unit
        ? api.patch(`/organizations/${orgId}/units/${unit.id}`, toPayload(form))
        : api.post(`/organizations/${orgId}/units`, toPayload(form)),
    onSuccess: onDone,
  })
  const errors = fieldErrors(save.error)
  const set = (key: keyof FormState) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) =>
    setForm({ ...form, [key]: e.target.value })

  const submit = (e: FormEvent) => {
    e.preventDefault()
    save.mutate()
  }

  return (
    <form onSubmit={submit} className="mb-6 grid gap-4 rounded-xl border bg-white p-4 sm:grid-cols-2" aria-label={unit ? 'Editar unidade' : 'Nova unidade'}>
      <h2 className="text-lg font-medium sm:col-span-2">{unit ? `Editar ${unit.name}` : 'Nova unidade'}</h2>
      <div className="sm:col-span-2"><ErrorAlert error={save.error} /></div>
      <TextField label="Nome" required value={form.name} onChange={set('name')} error={errors.name} />
      <SelectField label="Fuso horário" value={form.timezone} onChange={set('timezone')} error={errors.timezone}>
        {TIMEZONES.map((tz) => <option key={tz} value={tz}>{tz}</option>)}
      </SelectField>
      <TextField label="Telefone da unidade" type="tel" value={form.phone} onChange={set('phone')} error={errors.phone} />
      <TextField label="Endereço" value={form.address_line} onChange={set('address_line')} error={errors.address_line} />
      <TextField label="Cidade" value={form.city} onChange={set('city')} error={errors.city} />
      <TextField label="UF" maxLength={2} value={form.state} onChange={(e) => setForm({ ...form, state: e.target.value.toUpperCase() })} error={errors.state} />
      <TextField label="Latitude da unidade" inputMode="decimal" hint="Usada só para o check-in pelo app." value={form.latitude} onChange={set('latitude')} error={errors.latitude} />
      <TextField label="Longitude da unidade" inputMode="decimal" value={form.longitude} onChange={set('longitude')} error={errors.longitude} />
      <TextField label="Raio de check-in (metros)" type="number" value={form.checkin_radius_m} onChange={set('checkin_radius_m')} error={errors.checkin_radius_m} />
      <div className="flex gap-2 sm:col-span-2">
        <Button type="submit" disabled={save.isPending}>Salvar</Button>
        <Button type="button" variant="secondary" onClick={onDone}>Cancelar</Button>
      </div>
    </form>
  )
}
