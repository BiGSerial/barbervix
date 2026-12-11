import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Eye, Plus, Users } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '../api/client'
import { useCurrentOrg } from '../auth/session'
import { ChipSelect } from '../components/forms'
import { type CounterpartyRow, KeyValues, Notice } from '../components/erp/common'
import { Modal, Sheet, useConfirm } from '../components/overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, SelectField, TextField } from '../components/ui'
import { fieldErrors } from '../lib/errors'
import { cx } from '../lib/cx'
import { useDebounced } from '../lib/hooks'

type Option = { key: string; label: string }
type Address = { street: string | null; number: string | null; complement: string | null; district: string | null; city: string | null; state: string | null; postal_code: string | null; city_ibge: string | null }
type Detail = CounterpartyRow & {
  municipal_registration: string | null; state_registration: string | null; address: Address; fiscal_address_complete: boolean
  email: string | null; phone: string | null; notes: string | null; client: { id: string; name: string } | null; professional: { id: string; name: string } | null
  allowed_actions: ('edit' | 'reveal_tax_id')[]
}
type ListResponse = { data: CounterpartyRow[]; meta: { roles: Option[]; allowed_actions: string[]; total: number } }

/** Contrapartes (1.24a): clientes, pagadores, tomadores, fornecedores, sócios… com documento mascarado. */
export function CounterpartiesPage() {
  const org = useCurrentOrg()!
  const [q, setQ] = useState('')
  const [role, setRole] = useState('')
  const [open, setOpen] = useState<string | null>(null)
  const [creating, setCreating] = useState(false)
  const search = useDebounced(q.trim(), 300)
  const list = useQuery({
    queryKey: ['counterparties', org.id, search, role],
    queryFn: () => api.get<ListResponse>(`/organizations/${org.id}/counterparties?status=all${search ? `&q=${encodeURIComponent(search)}` : ''}${role ? `&role=${role}` : ''}`),
  })
  const meta = list.data?.meta
  return (
    <div className="flex flex-col gap-6">
      <PageHeader title="Contrapartes" description="Quem a barbearia atende, quem paga, quem consta na nota, fornecedores e sócios. CPF e CNPJ ficam cifrados e aparecem mascarados."
        action={meta?.allowed_actions.includes('create') && <Button icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>Nova contraparte</Button>} />
      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full max-w-sm"><TextField label="Buscar" value={q} placeholder="Nome ou documento completo" onChange={(e) => setQ(e.target.value)} /></div>
        <div className="w-56">
          <SelectField label="Papel" value={role} onChange={(e) => setRole(e.target.value)}>
            <option value="">Todos</option>
            {meta?.roles.map((r) => <option key={r.key} value={r.key}>{r.label}</option>)}
          </SelectField>
        </div>
      </div>
      {list.error && <ErrorAlert error={list.error} />}
      <Card>
        {list.isPending ? <ListSkeleton /> : !list.data || list.data.data.length === 0 ? (
          <EmptyState icon={<Users className="size-6" aria-hidden />} title="Ninguém encontrado" description="Clientes e profissionais aparecem aqui automaticamente." />
        ) : (
          <ul className="divide-y divide-line">
            {list.data.data.map((c) => (
              <li key={c.id}>
                <button type="button" onClick={() => setOpen(c.id)} className="grid w-full grid-cols-[1fr_auto] items-center gap-3 p-3 text-left hover:bg-surface-2 sm:px-4">
                  <span className="min-w-0">
                    <span className="block truncate font-medium text-ink">{c.name}{c.trade_name ? <span className="text-muted"> · {c.trade_name}</span> : null}</span>
                    <span className="block truncate text-xs text-muted">{c.kind === 'company' ? 'Pessoa jurídica' : 'Pessoa física'}{c.tax_id_masked ? ` · ${c.tax_id_masked}` : ' · sem documento'}{c.city ? ` · ${c.city}/${c.state ?? ''}` : ''}</span>
                  </span>
                  <span className="flex flex-wrap justify-end gap-1">
                    {c.status === 'inactive' && <Badge>Inativa</Badge>}
                    {c.roles_label && <Badge tone="brand">{c.roles_label}</Badge>}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        )}
      </Card>
      {open && meta && <CounterpartySheet orgId={org.id} id={open} roles={meta.roles} onClose={() => setOpen(null)} />}
      {creating && meta && <CounterpartyForm orgId={org.id} roles={meta.roles} onClose={() => setCreating(false)} />}
    </div>
  )
}

function CounterpartySheet({ orgId, id, roles, onClose }: { orgId: string; id: string; roles: Option[]; onClose: () => void }) {
  const q = useQuery({ queryKey: ['counterparty', orgId, id], queryFn: () => api.get<{ data: Detail }>(`/organizations/${orgId}/counterparties/${id}`) })
  const c = q.data?.data
  const [editing, setEditing] = useState(false)
  const [revealed, setRevealed] = useState<string | null>(null)
  const reveal = useMutation({
    mutationFn: () => api.post<{ data: { tax_id: string | null } }>(`/organizations/${orgId}/counterparties/${id}/reveal`),
    onSuccess: (r) => setRevealed(r.data.tax_id),
  })
  const [confirm, confirmElement] = useConfirm()
  const askReveal = async () => {
    if (await confirm({ title: `Ver o ${c?.kind === 'company' ? 'CNPJ' : 'CPF'} completo?`, tone: 'primary', confirmLabel: 'Ver completo',
      description: 'É um dado protegido: fica registrado no histórico que você viu, com data e hora. Mostre só se precisar (por exemplo, para emitir a nota).' })) reveal.mutate()
  }
  const a = c?.address
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={c?.name ?? 'Contraparte'} description={c ? (c.kind === 'company' ? 'Pessoa jurídica' : 'Pessoa física') : undefined}
      footer={c?.allowed_actions.includes('edit') ? <div className="flex justify-end"><Button onClick={() => setEditing(true)}>Editar</Button></div> : undefined}>
      {confirmElement}
      {q.error && <ErrorAlert error={q.error} />}
      {c && (
        <div className="flex flex-col gap-4 text-sm">
          <KeyValues items={[
            [c.kind === 'company' ? 'CNPJ' : 'CPF', (
              <span key="tax-id" className="flex flex-wrap items-center gap-2 tabular-nums">
                {revealed ?? c.tax_id_masked ?? 'Não informado'}
                {!revealed && c.allowed_actions.includes('reveal_tax_id') && (
                  <Button size="sm" variant="ghost" icon={<Eye className="size-4" aria-hidden />} loading={reveal.isPending} onClick={() => void askReveal()}>Ver completo</Button>
                )}
              </span>
            )],
            ['Papéis', c.roles_label || '—'],
            ['Inscrição municipal', c.municipal_registration], ['Inscrição estadual', c.state_registration],
            ['Telefone', c.phone], ['E-mail', c.email],
            ['Endereço', a?.street ? `${a.street}${a.number ? `, ${a.number}` : ''}${a.complement ? ` · ${a.complement}` : ''}${a.district ? ` · ${a.district}` : ''}` : null],
            ['Município', a?.city ? `${a.city}/${a.state ?? ''}${a.city_ibge ? ` · IBGE ${a.city_ibge}` : ''}` : null],
            ['CEP', a?.postal_code], ['Cadastro ligado', c.client ? `Cliente: ${c.client.name}` : c.professional ? `Profissional: ${c.professional.name}` : null],
          ]} />
          {revealed && <Notice tone="info">A leitura do documento completo ficou registrada no histórico.</Notice>}
          {reveal.error && <ErrorAlert error={reveal.error} />}
          {!c.fiscal_address_complete && <Notice>Endereço fiscal incompleto (logradouro, município com código IBGE, UF e CEP). Necessário só para tomador de nota fiscal quando exigido.</Notice>}
          {c.notes && <p className="text-muted">{c.notes}</p>}
        </div>
      )}
      {editing && c && <CounterpartyForm orgId={orgId} roles={roles} current={c} onClose={() => setEditing(false)} />}
    </Sheet>
  )
}

function CounterpartyForm({ orgId, roles, current, onClose }: { orgId: string; roles: Option[]; current?: Detail; onClose: () => void }) {
  const qc = useQueryClient()
  const a = current?.address
  const [form, setForm] = useState({
    kind: current?.kind ?? 'person', name: current?.name ?? '', trade_name: current?.trade_name ?? '', tax_id: '',
    roles: current?.roles ?? [] as string[], municipal_registration: current?.municipal_registration ?? '', state_registration: current?.state_registration ?? '',
    street: a?.street ?? '', number: a?.number ?? '', complement: a?.complement ?? '', district: a?.district ?? '', city: a?.city ?? '', state: a?.state ?? '',
    postal_code: a?.postal_code ?? '', city_ibge: a?.city_ibge ?? '', phone: current?.phone ?? '', email: current?.email ?? '', notes: current?.notes ?? '',
    status: current?.status ?? 'active',
  })
  const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) => setForm((f) => ({ ...f, [k]: v }))
  const save = useMutation({
    mutationFn: () => {
      const body: Record<string, unknown> = { ...form }
      for (const k of Object.keys(body)) if (body[k] === '') body[k] = null
      if (current && form.tax_id === '') delete body.tax_id // vazio na edição = manter o documento
      return current ? api.patch(`/organizations/${orgId}/counterparties/${current.id}`, body) : api.post(`/organizations/${orgId}/counterparties`, body)
    },
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ['counterparties', orgId] }); void qc.invalidateQueries({ queryKey: ['counterparty', orgId] }); toast.success('Cadastro salvo.'); onClose() },
  })
  const errs = fieldErrors(save.error)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={current ? 'Editar contraparte' : 'Nova contraparte'} size="xl"
      description="Documento e endereço só quando necessários. Validar o documento não comprova a identidade."
      footer={<>
        <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
        <Button type="submit" form="counterparty-form" loading={save.isPending}>Salvar</Button>
      </>}>
      <form id="counterparty-form" className="grid gap-x-8 gap-y-5 lg:grid-cols-2" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <section className="flex flex-col gap-4" aria-labelledby="cp-ident">
          <h3 id="cp-ident" className="text-sm font-semibold uppercase tracking-wide text-muted">Identificação</h3>
          <div className="grid gap-4 sm:grid-cols-2">
            <SelectField label="Tipo" value={form.kind} onChange={(e) => set('kind', e.target.value as 'person' | 'company')}>
              <option value="person">Pessoa física</option><option value="company">Pessoa jurídica</option>
            </SelectField>
            <TextField label={form.kind === 'company' ? 'CNPJ' : 'CPF'} value={form.tax_id} maxLength={20} autoComplete="off" error={errs.tax_id}
              placeholder={current?.tax_id_masked ?? 'Opcional'} hint={current?.tax_id_masked ? 'Deixe vazio para manter o atual.' : form.kind === 'company' ? 'Aceita CNPJ alfanumérico.' : undefined}
              onChange={(e) => set('tax_id', e.target.value)} />
          </div>
          <TextField label={form.kind === 'company' ? 'Razão social' : 'Nome completo'} value={form.name} required maxLength={120} onChange={(e) => set('name', e.target.value)} error={errs.name} />
          {form.kind === 'company' && <TextField label="Nome fantasia" value={form.trade_name} maxLength={80} onChange={(e) => set('trade_name', e.target.value)} error={errs.trade_name} />}
          <div className="grid gap-4 sm:grid-cols-2">
            <TextField label="Telefone" value={form.phone} onChange={(e) => set('phone', e.target.value)} error={errs.phone} />
            <TextField label="E-mail" type="email" value={form.email} onChange={(e) => set('email', e.target.value)} error={errs.email} />
          </div>
          <ChipSelect legend="Papéis" options={roles.map((r) => ({ id: r.key, name: r.label }))} selected={form.roles}
            onToggle={(v) => set('roles', form.roles.includes(v) ? form.roles.filter((x) => x !== v) : [...form.roles, v])} error={errs.roles} />
        </section>
        <section className="flex flex-col gap-4" aria-labelledby="cp-fiscal">
          <h3 id="cp-fiscal" className="text-sm font-semibold uppercase tracking-wide text-muted">Dados fiscais</h3>
          <div className="grid gap-4 sm:grid-cols-2">
            <TextField label="Inscrição municipal" value={form.municipal_registration} maxLength={20} onChange={(e) => set('municipal_registration', e.target.value)} />
            <TextField label="Inscrição estadual" value={form.state_registration} maxLength={20} onChange={(e) => set('state_registration', e.target.value)} />
          </div>
          <div className="grid gap-4 sm:grid-cols-6">
            <div className="sm:col-span-4"><TextField label="Logradouro" value={form.street} maxLength={120} onChange={(e) => set('street', e.target.value)} /></div>
            <div className="sm:col-span-2"><TextField label="Número" value={form.number} maxLength={10} onChange={(e) => set('number', e.target.value)} /></div>
            <div className="sm:col-span-3"><TextField label="Complemento" value={form.complement} maxLength={60} onChange={(e) => set('complement', e.target.value)} /></div>
            <div className="sm:col-span-3"><TextField label="Bairro" value={form.district} maxLength={60} onChange={(e) => set('district', e.target.value)} /></div>
            <div className="sm:col-span-4"><TextField label="Município" value={form.city} maxLength={60} onChange={(e) => set('city', e.target.value)} /></div>
            <div className="sm:col-span-2"><TextField label="UF" value={form.state} maxLength={2} onChange={(e) => set('state', e.target.value.toUpperCase())} error={errs.state} /></div>
            <div className="sm:col-span-3"><TextField label="CEP" value={form.postal_code} maxLength={9} inputMode="numeric" onChange={(e) => set('postal_code', e.target.value)} error={errs.postal_code} /></div>
            <div className="sm:col-span-3"><TextField label="Código IBGE" value={form.city_ibge} maxLength={7} inputMode="numeric" onChange={(e) => set('city_ibge', e.target.value)} error={errs.city_ibge} hint="Do município, 7 dígitos." /></div>
          </div>
        </section>
        <div className={cx('grid gap-4 lg:col-span-2', current && 'sm:grid-cols-[1fr_14rem]')}>
          <TextField label="Observação" value={form.notes} maxLength={300} onChange={(e) => set('notes', e.target.value)} />
          {current && (
            <SelectField label="Situação" value={form.status} onChange={(e) => set('status', e.target.value as 'active' | 'inactive')}>
              <option value="active">Ativa</option><option value="inactive">Inativa</option>
            </SelectField>
          )}
        </div>
        {save.error && Object.keys(errs).length === 0 && <div className="lg:col-span-2"><ErrorAlert error={save.error} /></div>}
      </form>
    </Modal>
  )
}
