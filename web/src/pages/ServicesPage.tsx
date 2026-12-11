import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ClipboardList, Clock, MoreHorizontal, Pencil, Plus, Power, Scissors, Search } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { CollectionMeta, Option, Service } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { MoneyField } from '../components/forms'
import { SupplySheet } from '../components/services/SupplySheet'
import { ConfirmDialog, Menu, MenuItem, Modal } from '../components/overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, SelectField, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { errorMessage, fieldErrors } from '../lib/errors'
import { useDocumentTitle } from '../lib/hooks'

type ServicesResponse = { data: Service[]; meta: CollectionMeta & { units: Option[] } }

export function ServicesPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const [params, setParams] = useSearchParams()
  const [editing, setEditing] = useState<Service | 'new' | null>(null)
  const [confirming, setConfirming] = useState<Service | null>(null)
  const [kit, setKit] = useState<Service | null>(null)
  const [search, setSearch] = useState('')
  useDocumentTitle('Serviços')

  const key = ['services', org.id]
  const services = useQuery({ queryKey: key, queryFn: () => api.get<ServicesResponse>(`/organizations/${org.id}/services`) })
  const canCreate = services.data?.meta.allowed_actions.includes('create')
  const target = editing ?? (params.get('novo') && canCreate ? 'new' : null)
  const closeSheet = () => {
    setEditing(null)
    if (params.has('novo')) setParams({}, { replace: true })
  }
  const refresh = () => {
    void client.invalidateQueries({ queryKey: key })
    void client.invalidateQueries({ queryKey: ['home', org.id] })
  }

  const setStatus = useMutation({
    mutationFn: ({ service, status }: { service: Service; status: Service['status'] }) => api.patch(`/organizations/${org.id}/services/${service.id}`, { status }),
    onSuccess: (_r, { service, status }) => {
      setConfirming(null)
      refresh()
      if (status === 'inactive') {
        toast.success(`${service.name} saiu do cardápio.`, { action: { label: 'Desfazer', onClick: () => setStatus.mutate({ service, status: 'active' }) } })
      } else toast.success(`${service.name} voltou ao cardápio.`)
    },
    onError: (e) => toast.error(errorMessage(e)),
  })

  // Filtro de texto na lista já carregada (só exibição).
  const term = search.trim().toLowerCase()
  const list = (services.data?.data ?? []).filter((s) => !term || s.name.toLowerCase().includes(term))
  const active = list.filter((s) => s.status === 'active')
  const inactive = list.filter((s) => s.status === 'inactive')

  return (
    <>
      <PageHeader
        title="Serviços"
        description="O que sua barbearia oferece, quanto custa e quanto tempo leva."
        action={canCreate && <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')}>Novo serviço</Button>}
      />
      {(services.data?.data.length ?? 0) > 6 && (
        <div className="relative mb-5 max-w-md">
          <Search className="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted" aria-hidden />
          <input type="search" aria-label="Buscar serviço" placeholder="Buscar serviço" value={search} onChange={(e) => setSearch(e.target.value)}
            className="min-h-[var(--control-h)] w-full rounded-xl border border-line bg-surface pl-10 pr-3 text-ink placeholder:text-muted" />
        </div>
      )}

      {services.isPending ? <ListSkeleton /> : services.error ? <ErrorAlert error={services.error} /> : services.data.data.length === 0 ? (
        <EmptyState icon={<Scissors className="size-6" />} title="Monte seu cardápio de serviços"
          description="Corte, barba, sobrancelha, pigmentação… cada um com preço e duração."
          action={canCreate && <Button onClick={() => setEditing('new')}>Cadastrar o primeiro</Button>} />
      ) : (
        <div className="flex flex-col gap-8">
          <ServiceGrid items={active} onKit={setKit} onEdit={setEditing} onDisable={setConfirming} onEnable={(s) => setStatus.mutate({ service: s, status: 'active' })} />
          {inactive.length > 0 && (
            <section>
              <h2 className="mb-3 text-sm font-semibold text-muted">Fora do cardápio</h2>
              <ServiceGrid items={inactive} onKit={setKit} onEdit={setEditing} onDisable={setConfirming} onEnable={(s) => setStatus.mutate({ service: s, status: 'active' })} />
            </section>
          )}
        </div>
      )}

      {services.data && target && (
        <ServiceSheet orgId={org.id} service={target === 'new' ? null : target} units={services.data.meta.units}
          onClose={closeSheet}
          onSaved={(created) => { closeSheet(); refresh(); toast.success(created ? 'Serviço cadastrado.' : 'Alterações salvas.') }} />
      )}
      {kit && <SupplySheet orgId={org.id} service={kit} onClose={() => setKit(null)} />}
      <ConfirmDialog open={!!confirming} onOpenChange={(o) => !o && setConfirming(null)}
        title={`Tirar ${confirming?.name ?? ''} do cardápio?`}
        description="Ele deixa de aparecer para novos agendamentos. O que já foi feito continua no histórico."
        confirmLabel="Tirar do cardápio" loading={setStatus.isPending}
        onConfirm={() => confirming && setStatus.mutate({ service: confirming, status: 'inactive' })} />
    </>
  )
}

function ServiceGrid({ items, onKit, onEdit, onDisable, onEnable }: {
  items: Service[]; onKit: (s: Service) => void; onEdit: (s: Service) => void; onDisable: (s: Service) => void; onEnable: (s: Service) => void
}) {
  return (
    <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
      {items.map((s) => {
        const prices = new Set(s.units.map((u) => u.effective_price_label))
        return (
          <Card as="li" key={s.id} className={cx('flex flex-col gap-3 p-4', s.status === 'inactive' && 'opacity-60')}>
            <div className="flex items-start gap-3">
              <div className="min-w-0 flex-1">
                <h3 className="truncate font-semibold text-ink">{s.name}</h3>
                {s.description && <p className="line-clamp-2 text-sm text-muted">{s.description}</p>}
              </div>
              {s.allowed_actions.includes('update') && (
                <Menu label={`Opções de ${s.name}`} trigger={(p) => <Button {...p} variant="ghost" size="icon"><MoreHorizontal className="size-5" /></Button>}>
                  {(close) => (
                    <>
                      <MenuItem icon={<Pencil className="size-4" />} onSelect={() => { close(); onEdit(s) }}>Editar</MenuItem>
                      <MenuItem icon={<ClipboardList className="size-4" />} onSelect={() => { close(); onKit(s) }}>Ficha técnica e margem</MenuItem>
                      {s.status === 'active'
                        ? <MenuItem icon={<Power className="size-4" />} tone="danger" onSelect={() => { close(); onDisable(s) }}>Tirar do cardápio</MenuItem>
                        : <MenuItem icon={<Power className="size-4" />} onSelect={() => { close(); onEnable(s) }}>Voltar ao cardápio</MenuItem>}
                    </>
                  )}
                </Menu>
              )}
            </div>
            <div className="mt-auto flex items-end justify-between gap-2">
              <span className="flex items-center gap-1 text-sm text-muted"><Clock className="size-4" aria-hidden /> {s.duration_min} min</span>
              <span className="font-display text-xl font-semibold tabular-nums text-ink">
                {prices.size > 1 ? `a partir de ${[...s.units].sort((a, b) => a.effective_price_cents - b.effective_price_cents)[0].effective_price_label}` : s.price_label}
              </span>
            </div>
            {s.units.length === 0 && <Badge tone="warn">Não oferecido em nenhuma unidade</Badge>}
          </Card>
        )
      })}
    </ul>
  )
}

function ServiceSheet({ orgId, service, units, onClose, onSaved }: {
  orgId: string; service: Service | null; units: Option[]; onClose: () => void; onSaved: (created: boolean) => void
}) {
  const [form, setForm] = useState({
    name: service?.name ?? '',
    description: service?.description ?? '',
    duration_min: service?.duration_min ?? 30,
    buffer_min: service?.buffer_min ?? 0,
    price_cents: service?.price_cents ?? null as number | null,
  })
  // Unidades onde é oferecido, com preço próprio opcional (nulo = preço padrão).
  const [offered, setOffered] = useState<Record<string, number | null>>(() =>
    service ? Object.fromEntries(service.units.map((u) => [u.id, u.price_cents])) : Object.fromEntries(units.map((u) => [u.id, null])))
  const [customPrice, setCustomPrice] = useState(() => Object.values(offered).some((p) => p !== null))

  const save = useMutation({
    mutationFn: () => {
      const body = {
        ...form,
        description: form.description || null,
        price_cents: form.price_cents ?? 0,
        units: Object.entries(offered).map(([unit_id, price_cents]) => ({ unit_id, price_cents: customPrice ? price_cents : null })),
      }
      return service ? api.patch(`/organizations/${orgId}/services/${service.id}`, body) : api.post(`/organizations/${orgId}/services`, body)
    },
    onSuccess: () => onSaved(!service),
  })
  const errors = fieldErrors(save.error)
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }
  const toggleUnit = (id: string) => setOffered((o) => {
    const next = { ...o }
    if (id in next) delete next[id]
    else next[id] = null
    return next
  })

  return (
    <Modal open size="lg" onOpenChange={(o) => !o && onClose()} title={service ? `Editar ${service.name}` : 'Novo serviço'}
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button type="submit" form="service-form" loading={save.isPending}>{service ? 'Salvar' : 'Cadastrar'}</Button></>}>
      <form id="service-form" onSubmit={submit} className="grid gap-[calc(var(--gap)*1.5)] md:grid-cols-2 md:gap-x-6">
        <div className="flex flex-col gap-[calc(var(--gap)*1.5)]">
        <ErrorAlert error={save.error} />
        <TextField label="Nome" placeholder="Ex.: Corte masculino" required autoFocus value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} error={errors.name} />
        <TextField label="Descrição (opcional)" placeholder="Aparece para o cliente ao agendar" maxLength={300} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} error={errors.description} />
        <div className="grid grid-cols-2 gap-3">
          <MoneyField label="Preço" cents={form.price_cents} onChange={(price_cents) => setForm({ ...form, price_cents })} error={errors.price_cents} />
          <SelectField label="Duração" value={form.duration_min} onChange={(e) => setForm({ ...form, duration_min: Number(e.target.value) })} error={errors.duration_min}>
            {[10, 15, 20, 25, 30, 35, 40, 45, 50, 60, 75, 90, 105, 120, 150, 180, 240].map((m) => <option key={m} value={m}>{m < 60 ? `${m} min` : `${Math.floor(m / 60)}h${m % 60 ? ` ${m % 60}min` : ''}`}</option>)}
          </SelectField>
        </div>
        <SelectField label="Intervalo depois do serviço" hint="Tempo para limpar a cadeira antes do próximo cliente." value={form.buffer_min}
          onChange={(e) => setForm({ ...form, buffer_min: Number(e.target.value) })} error={errors.buffer_min}>
          {[0, 5, 10, 15, 20, 30].map((m) => <option key={m} value={m}>{m === 0 ? 'Sem intervalo' : `${m} min`}</option>)}
        </SelectField>
        </div>

        <section className="flex flex-col gap-3 self-start rounded-2xl bg-surface-2 p-4">
          <h3 className="font-semibold text-ink">Onde é oferecido</h3>
          <div className="flex flex-wrap gap-2">
            {units.map((u) => (
              <label key={u.id} className={cx('flex min-h-10 cursor-pointer items-center rounded-full border px-4 text-sm font-medium has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-brand-text',
                u.id in offered ? 'border-transparent bg-brand text-on-brand' : 'border-line bg-surface text-ink')}>
                <input type="checkbox" className="sr-only" checked={u.id in offered} onChange={() => toggleUnit(u.id)} />
                {u.name}
              </label>
            ))}
          </div>
          {units.length > 1 && Object.keys(offered).length > 0 && (
            <label className="flex items-center gap-2 text-sm text-ink">
              <input type="checkbox" className="size-5 accent-[var(--brand)]" checked={customPrice} onChange={(e) => setCustomPrice(e.target.checked)} />
              Preço diferente em alguma unidade
            </label>
          )}
          {customPrice && units.filter((u) => u.id in offered).map((u) => (
            <MoneyField key={u.id} label={`Preço em ${u.name}`} placeholder="Padrão" cents={offered[u.id]}
              onChange={(c) => setOffered((o) => ({ ...o, [u.id]: c }))} hint="Deixe vazio para usar o preço padrão." />
          ))}
          {errors.units && <p className="text-sm text-danger">{errors.units.join(' ')}</p>}
        </section>
      </form>
    </Modal>
  )
}
