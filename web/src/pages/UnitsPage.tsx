import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Armchair, Building2, Clock, Crosshair, MapPin, MapPinOff, MoreHorizontal, Pencil, Phone, Plus, Power, Wallet } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { CollectionMeta, Unit, UnitFormOptions } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { ConfirmDialog, Menu, MenuItem, Sheet } from '../components/overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, SelectField, TextField } from '../components/ui'
import { errorMessage, fieldErrors } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'
import { PaymentMethodsSheet, StationsSheet, UnitHoursSheet } from './UnitExtras'

type UnitsResponse = { data: Unit[]; meta: CollectionMeta & { form_options: UnitFormOptions } }

type FormState = {
  name: string; timezone: string; phone: string; address_line: string; city: string; state: string
  latitude: string; longitude: string; checkin_radius_m: string; slot_interval_min: string; late_tolerance_min: string; panel_name_format: string
  checkin_deadline_min: string; appointment_priority: string
}

const toForm = (u: Unit | null, o: UnitFormOptions): FormState => ({
  name: u?.name ?? '', timezone: u?.timezone ?? o.timezones[0]?.key ?? '', phone: u?.phone ?? '',
  address_line: u?.address_line ?? '', city: u?.city ?? '', state: u?.state ?? '',
  latitude: u?.latitude?.toString() ?? '', longitude: u?.longitude?.toString() ?? '',
  checkin_radius_m: String(u?.checkin_radius_m ?? o.checkin_radius.default),
  slot_interval_min: String(u?.slot_interval_min ?? o.slot_interval_default),
  late_tolerance_min: String(u?.late_tolerance_min ?? o.late_tolerance_default),
  panel_name_format: u?.panel_name_format ?? 'first_initial',
  checkin_deadline_min: String(u?.checkin_deadline_min ?? o.checkin_deadline_default),
  appointment_priority: u?.appointment_priority ?? 'from_check_in',
})

/** Converte o formulário para o corpo da requisição (sem validar: quem valida é o servidor). */
const toPayload = (f: FormState) => ({
  name: f.name, timezone: f.timezone, phone: f.phone || null, address_line: f.address_line || null,
  city: f.city || null, state: f.state || null,
  latitude: f.latitude === '' ? null : Number(f.latitude.replace(',', '.')),
  longitude: f.longitude === '' ? null : Number(f.longitude.replace(',', '.')),
  checkin_radius_m: Number(f.checkin_radius_m),
  slot_interval_min: Number(f.slot_interval_min),
  late_tolerance_min: Number(f.late_tolerance_min),
  panel_name_format: f.panel_name_format,
  checkin_deadline_min: Number(f.checkin_deadline_min),
  appointment_priority: f.appointment_priority,
})

export function UnitsPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const [params, setParams] = useSearchParams()
  const [editing, setEditing] = useState<Unit | 'new' | null>(null)
  const [confirming, setConfirming] = useState<Unit | null>(null)
  const [extra, setExtra] = useState<{ unit: Unit; kind: 'hours' | 'stations' | 'payments' } | null>(null)
  useDocumentTitle('Unidades')

  const key = ['units', org.id]
  const units = useQuery({ queryKey: key, queryFn: () => api.get<UnitsResponse>(`/organizations/${org.id}/units`) })
  const canCreate = units.data?.meta.allowed_actions.includes('create')

  // Atalho vindo do Início / busca rápida: ?novo=1 abre o cadastro.
  const target = editing ?? (params.get('novo') && canCreate ? 'new' : null)
  const closeSheet = () => {
    setEditing(null)
    if (params.has('novo')) setParams({}, { replace: true })
  }

  const refresh = () => {
    void client.invalidateQueries({ queryKey: key })
    void client.invalidateQueries({ queryKey: ['me'] })
    void client.invalidateQueries({ queryKey: ['home', org.id] })
  }

  const setStatus = useMutation({
    mutationFn: ({ unit, status }: { unit: Unit; status: Unit['status'] }) =>
      api.patch(`/organizations/${org.id}/units/${unit.id}`, { status }),
    onSuccess: (_r, { unit, status }) => {
      setConfirming(null)
      refresh()
      if (status === 'inactive') {
        toast.success(`${unit.name} foi desativada.`, {
          action: { label: 'Desfazer', onClick: () => setStatus.mutate({ unit, status: 'active' }) },
        })
      } else {
        toast.success(`${unit.name} está ativa.`)
      }
    },
    onError: (e) => toast.error(errorMessage(e)),
  })

  return (
    <>
      <PageHeader
        title="Unidades"
        description="Onde sua barbearia atende. A localização libera o check-in pelo celular do cliente."
        action={canCreate && <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')}>Nova unidade</Button>}
      />

      {units.isPending ? <ListSkeleton /> : units.error ? <ErrorAlert error={units.error} /> : units.data.data.length === 0 ? (
        <EmptyState
          icon={<Building2 className="size-6" />}
          title="Nenhuma unidade ainda"
          description="Cadastre o endereço onde você atende para começar."
          action={canCreate && <Button onClick={() => setEditing('new')}>Cadastrar unidade</Button>}
        />
      ) : (
        <ul className="grid gap-4 md:grid-cols-2">
          {units.data.data.map((u) => {
            const canEdit = u.allowed_actions.includes('update')
            const address = [u.address_line, u.city, u.state].filter(Boolean).join(', ')
            return (
              <Card as="li" key={u.id} className={u.status === 'inactive' ? 'opacity-70' : undefined}>
                <div className="flex items-start gap-4 p-5">
                  <div className="grid size-12 shrink-0 place-items-center rounded-2xl bg-brand-soft text-brand-text"><Building2 className="size-6" aria-hidden /></div>
                  <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                      <h2 className="text-lg font-semibold text-ink">{u.name}</h2>
                      {u.status === 'inactive' && <Badge>Desativada</Badge>}
                    </div>
                    <p className="mt-0.5 truncate text-muted">{address || 'Endereço não informado'}</p>
                  </div>
                  {(
                    <Menu
                      label={`Opções de ${u.name}`}
                      trigger={(p) => <Button {...p} variant="ghost" size="icon"><MoreHorizontal className="size-5" /></Button>}
                    >
                      {(close) => (
                        <>
                          <MenuItem icon={<Clock className="size-4" />} onSelect={() => { close(); setExtra({ unit: u, kind: 'hours' }) }}>Horário de funcionamento</MenuItem>
                          <MenuItem icon={<Armchair className="size-4" />} onSelect={() => { close(); setExtra({ unit: u, kind: 'stations' }) }}>Cadeiras</MenuItem>
                          <MenuItem icon={<Wallet className="size-4" />} onSelect={() => { close(); setExtra({ unit: u, kind: 'payments' }) }}>Formas de pagamento</MenuItem>
                          {canEdit && <MenuItem icon={<Pencil className="size-4" />} onSelect={() => { close(); setEditing(u) }}>Editar dados</MenuItem>}
                          {canEdit && (u.status === 'active'
                            ? <MenuItem icon={<Power className="size-4" />} tone="danger" onSelect={() => { close(); setConfirming(u) }}>Desativar</MenuItem>
                            : <MenuItem icon={<Power className="size-4" />} onSelect={() => { close(); setStatus.mutate({ unit: u, status: 'active' }) }}>Reativar</MenuItem>)}
                        </>
                      )}
                    </Menu>
                  )}
                </div>
                <div className="flex flex-wrap gap-2 border-t border-line px-5 py-3">
                  {u.latitude === null ? (
                    <button type="button" disabled={!canEdit} onClick={() => setEditing(u)} className="disabled:cursor-default">
                      <Badge tone="warn"><MapPinOff className="size-3.5" aria-hidden /> Sem localização: check-in só na recepção</Badge>
                    </button>
                  ) : (
                    <Badge tone="success"><MapPin className="size-3.5" aria-hidden /> Check-in num raio de {u.checkin_radius_m} m</Badge>
                  )}
                  {u.phone && <Badge><Phone className="size-3.5" aria-hidden /> {u.phone}</Badge>}
                </div>
              </Card>
            )
          })}
        </ul>
      )}

      {units.data && target && (
        <UnitSheet
          orgId={org.id}
          unit={target === 'new' ? null : target}
          options={units.data.meta.form_options}
          onClose={closeSheet}
          onSaved={(name, created) => {
            closeSheet()
            refresh()
            toast.success(created ? `${name} cadastrada.` : 'Alterações salvas.')
          }}
        />
      )}

      {extra?.kind === 'hours' && <UnitHoursSheet orgId={org.id} unit={extra.unit} onClose={() => setExtra(null)} />}
      {extra?.kind === 'stations' && <StationsSheet orgId={org.id} unit={extra.unit} onClose={() => setExtra(null)} />}
      {extra?.kind === 'payments' && <PaymentMethodsSheet orgId={org.id} unit={extra.unit} onClose={() => setExtra(null)} />}

      <ConfirmDialog
        open={!!confirming}
        onOpenChange={(o) => !o && setConfirming(null)}
        title={`Desativar ${confirming?.name ?? ''}?`}
        description="A unidade some das escolhas da equipe e dos clientes. O histórico continua guardado e dá para reativar quando quiser."
        confirmLabel="Desativar"
        loading={setStatus.isPending}
        onConfirm={() => confirming && setStatus.mutate({ unit: confirming, status: 'inactive' })}
      />
    </>
  )
}

function UnitSheet({ orgId, unit, options, onClose, onSaved }: {
  orgId: string
  unit: Unit | null
  options: UnitFormOptions
  onClose: () => void
  onSaved: (name: string, created: boolean) => void
}) {
  const [form, setForm] = useState<FormState>(() => toForm(unit, options))
  const [locating, setLocating] = useState(false)
  const save = useMutation({
    mutationFn: () =>
      unit
        ? api.patch(`/organizations/${orgId}/units/${unit.id}`, toPayload(form))
        : api.post(`/organizations/${orgId}/units`, toPayload(form)),
    onSuccess: () => onSaved(form.name, !unit),
  })
  const errors = fieldErrors(save.error)
  const set = (key: keyof FormState) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) =>
    setForm({ ...form, [key]: e.target.value })

  // Só preenche o formulário com a posição atual do aparelho; nada é guardado sem salvar.
  const useMyLocation = () => {
    if (!('geolocation' in navigator)) return toast.error('Este aparelho não informa a localização.')
    setLocating(true)
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        setLocating(false)
        setForm((f) => ({ ...f, latitude: pos.coords.latitude.toFixed(6), longitude: pos.coords.longitude.toFixed(6) }))
        toast.success('Localização preenchida. Confira e salve.')
      },
      () => {
        setLocating(false)
        toast.error('Não foi possível obter a localização. Verifique a permissão do navegador.')
      },
      { enableHighAccuracy: true, timeout: 15000 },
    )
  }

  const submit = (e: FormEvent) => {
    e.preventDefault()
    save.mutate()
  }

  return (
    <Sheet
      open
      onOpenChange={(o) => !o && onClose()}
      title={unit ? `Editar ${unit.name}` : 'Nova unidade'}
      description={unit ? undefined : 'Você pode completar os dados depois.'}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancelar</Button>
          <Button type="submit" form="unit-form" loading={save.isPending}>{unit ? 'Salvar alterações' : 'Cadastrar'}</Button>
        </>
      }
    >
      <form id="unit-form" onSubmit={submit} className="flex flex-col gap-[calc(var(--gap)*1.5)]">
        <ErrorAlert error={save.error} />
        <section className="flex flex-col gap-[var(--gap)]">
          <TextField label="Nome da unidade" placeholder="Ex.: Centro" required value={form.name} onChange={set('name')} error={errors.name} />
          <TextField label="Telefone" type="tel" placeholder="(27) 99999-0000" value={form.phone} onChange={set('phone')} error={errors.phone} />
        </section>

        <section className="flex flex-col gap-[var(--gap)]">
          <h3 className="font-semibold text-ink">Endereço</h3>
          <TextField label="Rua e número" value={form.address_line} onChange={set('address_line')} error={errors.address_line} />
          <div className="grid grid-cols-[1fr_7rem] gap-3">
            <TextField label="Cidade" value={form.city} onChange={set('city')} error={errors.city} />
            <SelectField label="UF" value={form.state} onChange={set('state')} error={errors.state}>
              <option value="">—</option>
              {options.states.map((s) => <option key={s} value={s}>{s}</option>)}
            </SelectField>
          </div>
          <SelectField label="Fuso horário" value={form.timezone} onChange={set('timezone')} error={errors.timezone}>
            {options.timezones.map((tz) => <option key={tz.key} value={tz.key}>{tz.label}</option>)}
          </SelectField>
          <SelectField label="Horários da agenda" hint="De quanto em quanto tempo a agenda oferece horários." value={form.slot_interval_min}
            onChange={set('slot_interval_min')} error={errors.slot_interval_min}>
            {options.slot_intervals.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </SelectField>
          <SelectField label="Tolerância de atraso" hint="Depois disso, a recepção pode marcar “não compareceu” e liberar o horário." value={form.late_tolerance_min}
            onChange={set('late_tolerance_min')} error={errors.late_tolerance_min}>
            {options.late_tolerances.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </SelectField>
          <SelectField label="Prazo do check-in do agendado" hint="Fez o check-in no prazo: entra na fila com a prioridade do horário. Depois do prazo: entra no fim da fila."
            value={form.checkin_deadline_min} onChange={set('checkin_deadline_min')} error={errors.checkin_deadline_min}>
            {options.checkin_deadlines.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </SelectField>
          <SelectField label="Prioridade do agendado vale" hint={form.appointment_priority === 'from_start'
              ? 'Antes do horário, o agendado espera pela ordem de chegada. A partir do horário, passa à frente dos encaixes.'
              : 'O agendado no prazo passa à frente dos encaixes assim que chega. Se o barbeiro estiver livre, pode ser atendido antes do horário.'} value={form.appointment_priority}
            onChange={set('appointment_priority')} error={errors.appointment_priority}>
            {options.appointment_priorities.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </SelectField>
          <SelectField label="Nome no painel da TV" hint="Telefone e serviço nunca aparecem na TV." value={form.panel_name_format}
            onChange={set('panel_name_format')} error={errors.panel_name_format}>
            {options.panel_name_formats.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </SelectField>
        </section>

        <section className="flex flex-col gap-[var(--gap)] rounded-2xl bg-surface-2 p-4">
          <div>
            <h3 className="font-semibold text-ink">Check-in pelo celular</h3>
            <p className="text-sm text-muted">
              O cliente só consegue avisar que chegou quando está perto daqui. Sem localização, o check-in fica só na recepção.
            </p>
          </div>
          <Button type="button" variant="secondary" icon={<Crosshair className="size-4" aria-hidden />} loading={locating} onClick={useMyLocation}>
            Usar minha localização atual
          </Button>
          <div className="grid grid-cols-2 gap-3">
            <TextField label="Latitude" inputMode="decimal" value={form.latitude} onChange={set('latitude')} error={errors.latitude} />
            <TextField label="Longitude" inputMode="decimal" value={form.longitude} onChange={set('longitude')} error={errors.longitude} />
          </div>
          <div className="flex flex-col gap-1.5">
            <label htmlFor="radius" className="flex justify-between text-sm font-medium text-ink">
              Distância máxima <span className="tabular-nums text-brand-text">{form.checkin_radius_m} m</span>
            </label>
            <input
              id="radius"
              type="range"
              min={options.checkin_radius.min}
              max={options.checkin_radius.max}
              step={10}
              value={form.checkin_radius_m}
              onChange={set('checkin_radius_m')}
              className="accent-[var(--brand)]"
            />
            {errors.checkin_radius_m && <p className="text-sm text-danger">{errors.checkin_radius_m.join(' ')}</p>}
          </div>
        </section>
      </form>
    </Sheet>
  )
}
