import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Copy, MoreHorizontal, Pencil, Plus, Power, Search, UserPlus, Users } from 'lucide-react'
import { type FormEvent, useRef, useState } from 'react'
import { useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { Member, Paginated, Role, Unit } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { ConfirmDialog, Menu, MenuItem, Modal, Sheet } from '../components/overlay'
import { Avatar, Badge, Button, Card, EmptyState, ErrorAlert, Kbd, ListSkeleton, PageHeader, SelectField, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { errorMessage, fieldErrors } from '../lib/errors'
import { useDebounced, useDocumentTitle, useShortcut } from '../lib/hooks'

type MembersResponse = Paginated<Member> & {
  meta: Paginated<Member>['meta'] & { allowed_actions: string[]; can_grant_all_units: boolean }
}
type Created = { name: string; password: string | null }

export function MembersPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const [params, setParams] = useSearchParams()
  const [search, setSearch] = useState('')
  const q = useDebounced(search.trim(), 250)
  const [editing, setEditing] = useState<Member | 'new' | null>(null)
  const [created, setCreated] = useState<Created | null>(null)
  const [confirming, setConfirming] = useState<Member | null>(null)
  const searchRef = useRef<HTMLInputElement>(null)
  useDocumentTitle('Equipe')
  useShortcut((e) => e.key === '/', () => searchRef.current?.focus())

  const members = useInfiniteQuery({
    queryKey: ['members', org.id, q],
    queryFn: ({ pageParam }) =>
      api.get<MembersResponse>(`/organizations/${org.id}/members?page=${pageParam}&q=${encodeURIComponent(q)}`),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined),
    placeholderData: (prev) => prev,
  })
  const first = members.data?.pages[0]
  const list = members.data?.pages.flatMap((p) => p.data) ?? []
  const canCreate = first?.meta.allowed_actions.includes('create')

  // Atalho vindo do Início / busca rápida: ?novo=1 abre o cadastro.
  const target = editing ?? (params.get('novo') && canCreate ? 'new' : null)
  const closeSheet = () => {
    setEditing(null)
    if (params.has('novo')) setParams({}, { replace: true })
  }

  const refresh = () => {
    void client.invalidateQueries({ queryKey: ['members', org.id] })
    void client.invalidateQueries({ queryKey: ['home', org.id] })
  }

  const setStatus = useMutation({
    mutationFn: ({ member, status }: { member: Member; status: Member['status'] }) =>
      api.patch(`/organizations/${org.id}/members/${member.id}`, { status }),
    onSuccess: (_r, { member, status }) => {
      setConfirming(null)
      refresh()
      if (status === 'disabled') {
        toast.success(`O acesso de ${member.user.name} foi desativado.`, {
          action: { label: 'Desfazer', onClick: () => setStatus.mutate({ member, status: 'active' }) },
        })
      } else {
        toast.success(`${member.user.name} voltou a ter acesso.`)
      }
    },
    onError: (e) => toast.error(errorMessage(e)),
  })

  return (
    <>
      <PageHeader
        title="Equipe"
        description="Quem trabalha com você e o que cada pessoa pode fazer."
        action={canCreate && <Button icon={<UserPlus className="size-4" aria-hidden />} onClick={() => setEditing('new')}>Adicionar pessoa</Button>}
      />

      <div className="relative mb-5 max-w-md">
        <Search className="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted" aria-hidden />
        <input
          ref={searchRef}
          type="search"
          aria-label="Buscar na equipe"
          placeholder={canCreate ? 'Buscar por nome ou e-mail' : 'Buscar por nome'}
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="min-h-[var(--control-h)] w-full rounded-xl border border-line bg-surface pl-10 pr-12 text-ink placeholder:text-muted"
        />
        <span className="absolute right-3 top-1/2 hidden -translate-y-1/2 sm:block"><Kbd>/</Kbd></span>
      </div>

      {members.isPending ? <ListSkeleton rows={4} /> : members.error ? <ErrorAlert error={members.error} /> : list.length === 0 ? (
        q ? (
          <EmptyState icon={<Search className="size-6" />} title={`Ninguém encontrado para "${q}"`} description="Confira a grafia ou busque pelo e-mail completo." />
        ) : (
          <EmptyState icon={<Users className="size-6" />} title="Sua equipe aparece aqui" action={canCreate && <Button onClick={() => setEditing('new')}>Adicionar pessoa</Button>} />
        )
      ) : (
        <Card className={cx('divide-y divide-line', members.isFetching && !members.isFetchingNextPage && 'opacity-70 transition')}>
          <ul className="divide-y divide-line">
            {list.map((m) => (
              <li key={m.id} className={cx('flex items-center gap-4 p-4 sm:px-5', m.status === 'disabled' && 'opacity-60')}>
                <Avatar name={m.user.name} />
                <div className="min-w-0 flex-1">
                  <p className="flex flex-wrap items-center gap-2 font-semibold text-ink">
                    <span className="truncate">{m.user.name}</span>
                    {m.is_me && <Badge tone="brand">Você</Badge>}
                    {m.status === 'disabled' && <Badge>Sem acesso</Badge>}
                  </p>
                  <p className="truncate text-sm text-muted">
                    {m.role.name} · {m.all_units ? 'Todas as unidades' : m.units.map((u) => u.name).join(', ') || 'Nenhuma unidade'}
                  </p>
                  {m.user.email && <p className="truncate text-sm text-muted">{m.user.email}</p>}
                </div>
                {m.allowed_actions.length > 0 && (
                  <Menu label={`Opções de ${m.user.name}`} trigger={(p) => <Button {...p} variant="ghost" size="icon"><MoreHorizontal className="size-5" /></Button>}>
                    {(close) => (
                      <>
                        {m.allowed_actions.includes('update') && (
                          <MenuItem icon={<Pencil className="size-4" />} onSelect={() => { close(); setEditing(m) }}>Alterar acesso</MenuItem>
                        )}
                        {m.allowed_actions.includes('disable') && (
                          <MenuItem icon={<Power className="size-4" />} tone="danger" onSelect={() => { close(); setConfirming(m) }}>Desativar acesso</MenuItem>
                        )}
                        {m.allowed_actions.includes('enable') && (
                          <MenuItem icon={<Power className="size-4" />} onSelect={() => { close(); setStatus.mutate({ member: m, status: 'active' }) }}>Reativar acesso</MenuItem>
                        )}
                      </>
                    )}
                  </Menu>
                )}
              </li>
            ))}
          </ul>
          {members.hasNextPage && (
            <div className="p-3 text-center">
              <Button variant="ghost" loading={members.isFetchingNextPage} onClick={() => members.fetchNextPage()}>Carregar mais</Button>
            </div>
          )}
        </Card>
      )}

      {first && target && (
        <MemberSheet
          orgId={org.id}
          member={target === 'new' ? null : target}
          canGrantAllUnits={first.meta.can_grant_all_units}
          onClose={closeSheet}
          onSaved={(result) => {
            closeSheet()
            refresh()
            if (result) setCreated(result)
            else toast.success('Acesso atualizado.')
          }}
        />
      )}

      <CreatedDialog created={created} onClose={() => setCreated(null)} />

      <ConfirmDialog
        open={!!confirming}
        onOpenChange={(o) => !o && setConfirming(null)}
        title={`Desativar o acesso de ${confirming?.user.name ?? ''}?`}
        description="A pessoa sai do sistema na hora e não consegue mais entrar. O histórico dela continua guardado."
        confirmLabel="Desativar acesso"
        loading={setStatus.isPending}
        onConfirm={() => confirming && setStatus.mutate({ member: confirming, status: 'disabled' })}
      />
    </>
  )
}

function CreatedDialog({ created, onClose }: { created: Created | null; onClose: () => void }) {
  const [copied, setCopied] = useState(false)
  const copy = async () => {
    if (!created?.password) return
    await navigator.clipboard.writeText(created.password)
    setCopied(true)
    setTimeout(() => setCopied(false), 2000)
  }
  return (
    <Modal
      open={!!created}
      onOpenChange={(o) => !o && onClose()}
      title={created?.password ? `${created.name} já está na equipe` : `${created?.name ?? ''} foi incluído(a)`}
      description={created?.password
        ? 'Entregue esta senha provisória pessoalmente. Ela aparece só agora e precisa ser trocada no primeiro acesso.'
        : 'Essa pessoa já usava o BarberVix e entra com a senha que já tem.'}
    >
      {created?.password && (
        <div className="mb-5 flex items-center gap-2 rounded-2xl bg-surface-2 p-2 pl-4">
          <code className="flex-1 select-all font-mono text-xl tracking-wider text-ink">{created.password}</code>
          <Button variant="secondary" size="sm" onClick={copy} icon={copied ? <Check className="size-4" /> : <Copy className="size-4" />}>
            {copied ? 'Copiada' : 'Copiar'}
          </Button>
        </div>
      )}
      <Button className="w-full" onClick={onClose}>Entendi</Button>
    </Modal>
  )
}

type CreateResult = { data: Member; meta: { temporary_password: string | null } }

function MemberSheet({ orgId, member, canGrantAllUnits, onClose, onSaved }: {
  orgId: string
  member: Member | null
  canGrantAllUnits: boolean
  onClose: () => void
  onSaved: (created?: Created) => void
}) {
  const roles = useQuery({ queryKey: ['roles', orgId], queryFn: () => api.get<{ data: Role[] }>(`/organizations/${orgId}/roles`) })
  const units = useQuery({ queryKey: ['units', orgId], queryFn: () => api.get<{ data: Unit[] }>(`/organizations/${orgId}/units`) })
  const [form, setForm] = useState({
    name: '',
    email: '',
    role_id: member?.role.id ?? '',
    all_units: member?.all_units ?? false,
    unit_ids: member?.units.map((u) => u.id) ?? [],
    units_touched: !!member,
  })

  const save = useMutation({
    mutationFn: async (): Promise<Created | undefined> => {
      if (member) {
        await api.patch(`/organizations/${orgId}/members/${member.id}`, { role_id: form.role_id, all_units: form.all_units, unit_ids: unitIds })
        return undefined
      }
      const { name, email, role_id, all_units } = form
      const res = await api.post<CreateResult>(`/organizations/${orgId}/members`, { name, email, role_id, all_units, unit_ids: unitIds })
      return { name: res.data.user.name, password: res.meta.temporary_password }
    },
    onSuccess: (result) => onSaved(result),
  })
  const errors = fieldErrors(save.error)
  const assignable = roles.data?.data.filter((r) => r.assignable || r.id === form.role_id) ?? []
  const selectedRole = roles.data?.data.find((r) => r.id === form.role_id)
  const activeUnits = units.data?.data.filter((u) => u.status === 'active') ?? []
  // Comodidade: com uma única unidade, ela já vem marcada (o servidor valida de qualquer forma).
  const unitIds = form.units_touched || activeUnits.length !== 1 ? form.unit_ids : [activeUnits[0].id]

  const toggleUnit = (id: string) =>
    setForm({ ...form, units_touched: true, unit_ids: unitIds.includes(id) ? unitIds.filter((u) => u !== id) : [...unitIds, id] })

  const submit = (e: FormEvent) => {
    e.preventDefault()
    save.mutate()
  }

  return (
    <Sheet
      open
      onOpenChange={(o) => !o && onClose()}
      title={member ? `Acesso de ${member.user.name}` : 'Adicionar pessoa'}
      description={member ? undefined : 'Ela recebe uma senha provisória para o primeiro acesso.'}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancelar</Button>
          <Button type="submit" form="member-form" loading={save.isPending} icon={member ? undefined : <Plus className="size-4" aria-hidden />}>
            {member ? 'Salvar' : 'Adicionar'}
          </Button>
        </>
      }
    >
      <form id="member-form" onSubmit={submit} className="flex flex-col gap-[calc(var(--gap)*1.5)]">
        <ErrorAlert error={save.error} />
        {!member && (
          <section className="flex flex-col gap-[var(--gap)]">
            <TextField label="Nome" required autoFocus value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} error={errors.name} />
            <TextField label="E-mail de acesso" type="email" required value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} error={errors.email} hint="Usado só para entrar no sistema." />
          </section>
        )}

        <section className="flex flex-col gap-2">
          <SelectField label="Função" required value={form.role_id} onChange={(e) => setForm({ ...form, role_id: e.target.value })} error={errors.role_id}>
            <option value="" disabled>Escolha…</option>
            {assignable.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
          </SelectField>
          {selectedRole && (
            <ul className="flex flex-wrap gap-1.5" aria-label={`O que ${selectedRole.name} pode fazer`}>
              {selectedRole.permissions.map((p) => <li key={p.key}><Badge tone="brand">{p.label}</Badge></li>)}
            </ul>
          )}
        </section>

        <fieldset className="flex flex-col gap-2">
          <legend className="mb-2 text-sm font-medium text-ink">Onde trabalha</legend>
          {canGrantAllUnits && (
            <ChoiceRow checked={form.all_units} onChange={() => setForm({ ...form, all_units: !form.all_units })} label="Todas as unidades" description="Inclui as que forem abertas depois." />
          )}
          {!form.all_units && activeUnits.map((u) => (
            <ChoiceRow key={u.id} checked={unitIds.includes(u.id)} onChange={() => toggleUnit(u.id)} label={u.name} />
          ))}
          {errors.unit_ids && <p className="text-sm text-danger">{errors.unit_ids.join(' ')}</p>}
        </fieldset>
      </form>
    </Sheet>
  )
}

function ChoiceRow({ checked, onChange, label, description }: { checked: boolean; onChange: () => void; label: string; description?: string }) {
  return (
    <label className={cx(
      'flex min-h-[var(--control-h)] cursor-pointer items-center gap-3 rounded-xl border px-3 py-2 transition',
      checked ? 'border-brand-text bg-brand-soft' : 'border-line hover:bg-surface-2',
    )}>
      <input type="checkbox" className="size-5 accent-[var(--brand)]" checked={checked} onChange={onChange} />
      <span>
        <span className="block font-medium text-ink">{label}</span>
        {description && <span className="block text-sm text-muted">{description}</span>}
      </span>
    </label>
  )
}
