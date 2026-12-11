import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Hand, Info, Mail, MoreHorizontal, Pencil, Power, RotateCw, Search, Send, UserPlus, Users, X } from 'lucide-react'
import { type FormEvent, useRef, useState } from 'react'
import { useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { api } from '../api/client'
import type { Invitation, JoinRequestRow, Member, Paginated, Role, Unit } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { ConfirmDialog, Menu, MenuItem, Modal, useConfirm } from '../components/overlay'
import { Avatar, Badge, Button, Card, EmptyState, ErrorAlert, Kbd, ListSkeleton, PageHeader, Switch, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { errorMessage, fieldErrors } from '../lib/errors'
import { useDebounced, useDocumentTitle, useShortcut } from '../lib/hooks'

type MembersResponse = Paginated<Member> & {
  meta: Paginated<Member>['meta'] & { allowed_actions: string[]; can_grant_all_units: boolean }
}

export function MembersPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const [params, setParams] = useSearchParams()
  const [search, setSearch] = useState('')
  const q = useDebounced(search.trim(), 250)
  const [editing, setEditing] = useState<Member | 'new' | null>(null)
  const [revoking, setRevoking] = useState<Invitation | null>(null)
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

  // Convites pendentes e vencidos (1.1c): só quem administra a equipe.
  const invitations = useQuery({
    queryKey: ['invitations', org.id],
    queryFn: () => api.get<{ data: Invitation[] }>(`/organizations/${org.id}/invitations`),
    enabled: !!canCreate,
  })
  // Pedidos de quem tem conta própria (1.37). Sem permissão, o servidor recusa e a seção some.
  const joinRequests = useQuery({
    queryKey: ['join-requests', org.id],
    queryFn: () => api.get<{ data: JoinRequestRow[] }>(`/organizations/${org.id}/join-requests`),
    enabled: !!canCreate,
    retry: false,
  })
  const [accepting, setAccepting] = useState<JoinRequestRow | null>(null)
  const [confirm, confirmElement] = useConfirm()
  const rejectJoin = useMutation({
    mutationFn: (j: JoinRequestRow) => api.post(`/organizations/${org.id}/join-requests/${j.id}/reject`),
    onSuccess: (_r, j) => {
      void client.invalidateQueries({ queryKey: ['join-requests', org.id] })
      toast.success(`Pedido de ${j.name} recusado.`)
    },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const askReject = async (j: JoinRequestRow) => {
    if (await confirm({ title: `Recusar o pedido de ${j.name}?`, confirmLabel: 'Recusar pedido',
      description: 'A pessoa recebe um e-mail avisando. Ela pode pedir de novo depois, ou você pode convidar.' })) rejectJoin.mutate(j)
  }

  const resend = useMutation({
    mutationFn: (i: Invitation) => api.post(`/organizations/${org.id}/invitations/${i.id}/resend`),
    onSuccess: (_r, i) => {
      void client.invalidateQueries({ queryKey: ['invitations', org.id] })
      toast.success(`Convite reenviado para ${i.email}. O link anterior deixou de valer.`)
    },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const revoke = useMutation({
    mutationFn: (i: Invitation) => api.post(`/organizations/${org.id}/invitations/${i.id}/revoke`),
    onSuccess: (_r, i) => {
      setRevoking(null)
      void client.invalidateQueries({ queryKey: ['invitations', org.id] })
      toast.success(`Convite de ${i.name} cancelado.`)
    },
    onError: (e) => toast.error(errorMessage(e)),
  })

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
        action={canCreate && <Button icon={<UserPlus className="size-4" aria-hidden />} onClick={() => setEditing('new')}>Convidar pessoa</Button>}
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

      {confirmElement}
      {(joinRequests.data?.data.length ?? 0) > 0 && (
        <section aria-labelledby="pedidos" className="mb-6">
          <h2 id="pedidos" className="mb-2 text-sm font-semibold uppercase tracking-wide text-muted">Pedidos para entrar</h2>
          <Card>
            <ul className="divide-y divide-line">
              {joinRequests.data!.data.map((j) => (
                <li key={j.id} className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:px-5">
                  <div className="flex min-w-0 flex-1 items-center gap-4">
                    <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand-text"><Hand className="size-5" aria-hidden /></span>
                    <span className="min-w-0">
                      <span className="block truncate font-semibold text-ink">{j.name}</span>
                      <span className="block truncate text-sm text-muted">{j.email} · pediu em {new Date(j.created_at).toLocaleDateString('pt-BR')}</span>
                      {j.message && <span className="mt-0.5 block text-sm text-ink">“{j.message}”</span>}
                    </span>
                  </div>
                  <div className="flex gap-2">
                    <Button size="sm" onClick={() => setAccepting(j)}>Aceitar</Button>
                    <Button size="sm" variant="secondary" disabled={rejectJoin.isPending} onClick={() => void askReject(j)}>Recusar</Button>
                  </div>
                </li>
              ))}
            </ul>
          </Card>
        </section>
      )}

      {first && accepting && (
        <AcceptJoinModal
          orgId={org.id}
          request={accepting}
          canGrantAllUnits={first.meta.can_grant_all_units}
          onClose={() => setAccepting(null)}
          onDone={() => {
            setAccepting(null)
            void client.invalidateQueries({ queryKey: ['join-requests', org.id] })
            void client.invalidateQueries({ queryKey: ['professionals', org.id] })
            refresh()
          }}
        />
      )}

      {(invitations.data?.data.length ?? 0) > 0 && (
        <section aria-labelledby="convites" className="mb-6">
          <h2 id="convites" className="mb-2 text-sm font-semibold uppercase tracking-wide text-muted">Convites</h2>
          <Card>
            <ul className="divide-y divide-line">
              {invitations.data!.data.map((i) => (
                <li key={i.id} className="flex items-center gap-4 p-4 sm:px-5">
                  <span className="grid size-10 shrink-0 place-items-center rounded-full bg-surface-2 text-muted"><Mail className="size-5" aria-hidden /></span>
                  <div className="min-w-0 flex-1">
                    <p className="flex flex-wrap items-center gap-2 font-semibold text-ink">
                      <span className="truncate">{i.name}</span>
                      {i.status === 'expired' ? <Badge tone="warn">Vencido</Badge> : <Badge>Aguardando aceite</Badge>}
                    </p>
                    <p className="truncate text-sm text-muted">
                      {i.role.name} · {i.all_units ? 'Todas as unidades' : i.units.map((u) => u.name).join(', ')}
                    </p>
                    <p className="truncate text-sm text-muted">
                      {i.email}{i.status === 'pending' && ` · vale até ${new Date(i.expires_at).toLocaleDateString('pt-BR')}`}
                    </p>
                  </div>
                  {i.allowed_actions.length > 0 && (
                    <Menu label={`Opções do convite de ${i.name}`} trigger={(p) => <Button {...p} variant="ghost" size="icon"><MoreHorizontal className="size-5" /></Button>}>
                      {(close) => (
                        <>
                          {i.allowed_actions.includes('resend') && (
                            <MenuItem icon={<RotateCw className="size-4" />} onSelect={() => { close(); resend.mutate(i) }}>Reenviar convite</MenuItem>
                          )}
                          {i.allowed_actions.includes('revoke') && (
                            <MenuItem icon={<X className="size-4" />} tone="danger" onSelect={() => { close(); setRevoking(i) }}>Cancelar convite</MenuItem>
                          )}
                        </>
                      )}
                    </Menu>
                  )}
                </li>
              ))}
            </ul>
          </Card>
        </section>
      )}

      {members.isPending ? <ListSkeleton rows={4} /> : members.error ? <ErrorAlert error={members.error} /> : list.length === 0 ? (
        q ? (
          <EmptyState icon={<Search className="size-6" />} title={`Ninguém encontrado para "${q}"`} description="Confira a grafia ou busque pelo e-mail completo." />
        ) : (
          <EmptyState icon={<Users className="size-6" />} title="Sua equipe aparece aqui" action={canCreate && <Button onClick={() => setEditing('new')}>Convidar pessoa</Button>} />
        )
      ) : (
        <Card className={cx('divide-y divide-line', members.isFetching && !members.isFetchingNextPage && 'opacity-70 transition')}>
          <ul className="divide-y divide-line">
            {list.map((m) => (
              <li key={m.id} className={cx('flex items-center gap-4 p-4 sm:px-5', m.status === 'disabled' && 'opacity-60')}>
                <Avatar name={m.user.name} src={m.user.photo_url} />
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
          onSaved={(invitedEmail) => {
            closeSheet()
            refresh()
            if (invitedEmail) {
              void client.invalidateQueries({ queryKey: ['invitations', org.id] })
              toast.success(`Convite enviado para ${invitedEmail}.`)
            } else toast.success('Acesso atualizado.')
          }}
        />
      )}

      <ConfirmDialog
        open={!!revoking}
        onOpenChange={(o) => !o && setRevoking(null)}
        title={`Cancelar o convite de ${revoking?.name ?? ''}?`}
        description="O link enviado deixa de funcionar. Você pode convidar de novo depois."
        confirmLabel="Cancelar convite"
        loading={revoke.isPending}
        onConfirm={() => revoking && revoke.mutate(revoking)}
      />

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

function MemberSheet({ orgId, member, canGrantAllUnits, onClose, onSaved }: {
  orgId: string
  member: Member | null
  canGrantAllUnits: boolean
  onClose: () => void
  onSaved: (invitedEmail?: string) => void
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
    mutationFn: async (): Promise<string | undefined> => {
      if (member) {
        await api.patch(`/organizations/${orgId}/members/${member.id}`, { role_id: form.role_id, all_units: form.all_units, unit_ids: unitIds })
        return undefined
      }
      const { name, email, role_id, all_units } = form
      await api.post(`/organizations/${orgId}/invitations`, { name, email, role_id, all_units, unit_ids: unitIds })
      return email.trim()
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
    <Modal
      open
      size="xl"
      onOpenChange={(o) => !o && onClose()}
      title={member ? `Acesso de ${member.user.name}` : 'Convidar pessoa para a equipe'}
      description={member ? 'Mude a função ou as unidades. Vale a partir do próximo clique da pessoa no sistema.'
        : 'Ela recebe um convite por e-mail, aceita e cria a própria senha. Só entra na equipe depois de aceitar.'}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancelar</Button>
          <Button type="submit" form="member-form" loading={save.isPending} icon={member ? undefined : <Send className="size-4" aria-hidden />}>
            {member ? 'Salvar alterações' : 'Enviar convite'}
          </Button>
        </>
      }
    >
      <form id="member-form" onSubmit={submit} className="grid gap-6 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
        <div className="flex flex-col gap-[calc(var(--gap)*1.5)]">
          <ErrorAlert error={save.error} />
          {member ? (
            <div className="flex items-center gap-3 rounded-2xl bg-surface-2 p-4">
              <Avatar name={member.user.name} src={member.user.photo_url} size="lg" />
              <div className="min-w-0">
                <p className="truncate font-display text-lg font-semibold text-ink">{member.user.name}</p>
                {member.user.email && <p className="truncate text-sm text-muted">{member.user.email}</p>}
                <p className="text-sm text-muted">Hoje: {member.role.name}</p>
              </div>
            </div>
          ) : (
            <section aria-labelledby="who-h" className="flex flex-col gap-[var(--gap)]">
              <h3 id="who-h" className="font-semibold text-ink">Quem é</h3>
              <TextField label="Nome" required autoFocus value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} error={errors.name} />
              <TextField label="E-mail de acesso" type="email" required value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} error={errors.email} hint="O convite vai para este e-mail, que passa a ser o de acesso." />
            </section>
          )}

          <fieldset className="flex flex-col gap-2">
            <legend className="mb-2 font-semibold text-ink">Onde trabalha</legend>
            {canGrantAllUnits && (
              <ChoiceRow checked={form.all_units} onChange={() => setForm({ ...form, all_units: !form.all_units })} label="Todas as unidades" description="Inclui as que forem abertas depois." />
            )}
            {!form.all_units && activeUnits.map((u) => (
              <ChoiceRow key={u.id} checked={unitIds.includes(u.id)} onChange={() => toggleUnit(u.id)} label={u.name} />
            ))}
            {errors.unit_ids && <p className="text-sm text-danger">{errors.unit_ids.join(' ')}</p>}
          </fieldset>

          {selectedRole?.key === 'professional' && (
            <p className="flex items-start gap-2 rounded-2xl bg-brand-soft p-3 text-sm text-ink">
              <Info className="mt-0.5 size-4 shrink-0 text-brand-text" aria-hidden />
              <span>Quem atende também precisa do cadastro em <strong>Profissionais</strong>. Lá, em “Acesso ao sistema”, ligue o cadastro a esta pessoa depois que ela aceitar o convite: assim ela vê a própria agenda, fila e ganhos.</span>
            </p>
          )}
        </div>

        <fieldset className="flex flex-col gap-2">
          <legend className="mb-2 font-semibold text-ink">Função</legend>
          {roles.isPending ? <p className="text-sm text-muted">Carregando funções…</p> : (
            <RolePicker roles={assignable} value={form.role_id} onChange={(id) => setForm({ ...form, role_id: id })} />
          )}
          {errors.role_id && <p className="text-sm text-danger">{errors.role_id.join(' ')}</p>}
        </fieldset>
      </form>
    </Modal>
  )
}

function RolePicker({ roles, value, onChange }: { roles: Role[]; value: string; onChange: (id: string) => void }) {
  return (
    <div role="radiogroup" aria-label="Função" className="flex flex-col gap-2">
      {roles.map((r) => {
        const checked = value === r.id
        return (
          <label key={r.id} className={cx('flex cursor-pointer items-start gap-3 rounded-2xl border p-4 transition',
            checked ? 'border-brand-text bg-brand-soft' : 'border-line hover:bg-surface-2')}>
            <input type="radio" name="role_id" className="mt-1 size-4 accent-[var(--brand)]" checked={checked} onChange={() => onChange(r.id)} />
            <span className="min-w-0 flex-1">
              <span className="block font-semibold text-ink">{r.name}</span>
              <span className="block text-sm text-muted">{ROLE_HINTS[r.key] ?? `${r.permissions.length} permissões`}</span>
              {checked && r.permissions.length > 0 && (
                <ul className="mt-3 grid gap-1 text-sm text-ink sm:grid-cols-2" aria-label={`O que ${r.name} pode fazer`}>
                  {r.permissions.map((p) => (
                    <li key={p.key} className="flex items-start gap-1.5"><Check className="mt-0.5 size-3.5 shrink-0 text-success" aria-hidden />{p.label}</li>
                  ))}
                </ul>
              )}
            </span>
          </label>
        )
      })}
    </div>
  )
}

/** Pedido de quem tem conta própria para entrar na equipe (1.37): a gerência escolhe função e unidades. */
function AcceptJoinModal({ orgId, request, canGrantAllUnits, onClose, onDone }: {
  orgId: string
  request: JoinRequestRow
  canGrantAllUnits: boolean
  onClose: () => void
  onDone: () => void
}) {
  const roles = useQuery({ queryKey: ['roles', orgId], queryFn: () => api.get<{ data: Role[] }>(`/organizations/${orgId}/roles`) })
  const units = useQuery({ queryKey: ['units', orgId], queryFn: () => api.get<{ data: Unit[] }>(`/organizations/${orgId}/units`) })
  const assignable = roles.data?.data.filter((r) => r.assignable) ?? []
  const professional = assignable.find((r) => r.key === 'professional')
  const [roleId, setRoleId] = useState<string | null>(null)
  const effectiveRole = roleId ?? professional?.id ?? ''
  const role = assignable.find((r) => r.id === effectiveRole)
  const [allUnits, setAllUnits] = useState(false)
  const [picked, setPicked] = useState<string[] | null>(null)
  const activeUnits = units.data?.data.filter((u) => u.status === 'active') ?? []
  const unitIds = picked ?? (activeUnits.length === 1 ? [activeUnits[0].id] : [])
  const [createPro, setCreatePro] = useState<boolean | null>(null)
  const withProfile = createPro ?? role?.key === 'professional'
  const [proName, setProName] = useState(request.name)

  const accept = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/join-requests/${request.id}/accept`, {
      role_id: effectiveRole, all_units: allUnits, unit_ids: allUnits ? [] : unitIds, professional_name: withProfile ? proName.trim() : null,
    }),
    onSuccess: () => {
      toast.success(`${request.name} agora faz parte da equipe.`)
      onDone()
    },
  })
  const errors = fieldErrors(accept.error)
  const toggle = (id: string) => setPicked(unitIds.includes(id) ? unitIds.filter((u) => u !== id) : [...unitIds, id])

  return (
    <Modal
      open
      size="xl"
      onOpenChange={(o) => !o && onClose()}
      title={`Aceitar ${request.name} na equipe`}
      description="Escolha a função e onde a pessoa trabalha. Ela recebe um e-mail e já vê a barbearia ao entrar."
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancelar</Button>
          <Button type="submit" form="accept-join-form" loading={accept.isPending} icon={<Check className="size-4" aria-hidden />}>Aceitar na equipe</Button>
        </>
      }
    >
      <form id="accept-join-form" onSubmit={(e) => { e.preventDefault(); accept.mutate() }} className="grid gap-6 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
        <div className="flex flex-col gap-[calc(var(--gap)*1.5)]">
          <ErrorAlert error={accept.error} />
          <div className="flex items-center gap-3 rounded-2xl bg-surface-2 p-4">
            <Avatar name={request.name} size="lg" />
            <div className="min-w-0">
              <p className="truncate font-display text-lg font-semibold text-ink">{request.name}</p>
              <p className="truncate text-sm text-muted">{request.email}</p>
              {request.message && <p className="mt-1 text-sm text-ink">“{request.message}”</p>}
            </div>
          </div>
          <fieldset className="flex flex-col gap-2">
            <legend className="mb-2 font-semibold text-ink">Onde trabalha</legend>
            {canGrantAllUnits && (
              <ChoiceRow checked={allUnits} onChange={() => setAllUnits(!allUnits)} label="Todas as unidades" description="Inclui as que forem abertas depois." />
            )}
            {!allUnits && activeUnits.map((u) => (
              <ChoiceRow key={u.id} checked={unitIds.includes(u.id)} onChange={() => toggle(u.id)} label={u.name} />
            ))}
            {errors.unit_ids && <p className="text-sm text-danger">{errors.unit_ids.join(' ')}</p>}
          </fieldset>
          <div className="flex flex-col gap-3 rounded-2xl border border-line p-4">
            <Switch label="Criar o perfil de profissional" description="Assim a pessoa já aparece na agenda e na fila, com a própria agenda e ganhos." checked={withProfile} onChange={setCreatePro} />
            {withProfile && (
              <TextField label="Nome que aparece para os clientes" value={proName} maxLength={60} onChange={(e) => setProName(e.target.value)} error={errors.professional_name}
                hint="Depois, em Profissionais, escolha os serviços que ela faz." />
            )}
          </div>
        </div>
        <fieldset className="flex flex-col gap-2">
          <legend className="mb-2 font-semibold text-ink">Função</legend>
          {roles.isPending ? <p className="text-sm text-muted">Carregando funções…</p> : <RolePicker roles={assignable} value={effectiveRole} onChange={setRoleId} />}
          {errors.role_id && <p className="text-sm text-danger">{errors.role_id.join(' ')}</p>}
        </fieldset>
      </form>
    </Modal>
  )
}

/** O que cada função padrão vê, em uma frase. As permissões detalhadas vêm do servidor. */
const ROLE_HINTS: Record<string, string> = {
  owner: 'Tudo: dinheiro, equipe, configurações e relatórios.',
  manager: 'Cuida do dia a dia e da equipe: agenda, fila, caixa, comissões e cadastros.',
  cashier: 'Recepção: agenda, chegada dos clientes, fila, comandas e caixa. Não vê relatórios nem comissões.',
  professional: 'Só o que é dele: a própria agenda, a própria fila, as próprias comandas e os ganhos.',
  viewer: 'Só consulta: vê agenda, fila e cadastros, sem alterar nada.',
  accountant: 'Contabilidade: relatórios, documentos e o fechamento do mês. Não opera o caixa.',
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
