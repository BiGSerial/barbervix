import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { type FormEvent, useState } from 'react'
import { api } from '../api/client'
import type { Member, Paginated, Role, Unit } from '../api/types'
import { useCurrentOrg } from '../components/Layout'
import { Button, ErrorAlert, fieldErrors, Loading, PageHeader, SelectField, StatusBadge, TextField } from '../components/ui'

type MembersResponse = Paginated<Member> & { meta: { allowed_actions: string[]; can_grant_all_units: boolean } }

export function MembersPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<Member | 'new' | null>(null)
  const [created, setCreated] = useState<{ name: string; password: string | null } | null>(null)

  const members = useQuery({
    queryKey: ['members', org.id, page],
    queryFn: () => api.get<MembersResponse>(`/organizations/${org.id}/members?page=${page}`),
  })
  const refresh = () => client.invalidateQueries({ queryKey: ['members', org.id] })

  const toggle = useMutation({
    mutationFn: (m: Member) =>
      api.patch(`/organizations/${org.id}/members/${m.id}`, { status: m.status === 'active' ? 'disabled' : 'active' }),
    onSuccess: refresh,
  })

  if (members.isPending) return <Loading />
  if (members.error) return <ErrorAlert error={members.error} />
  const meta = members.data.meta

  return (
    <>
      <PageHeader
        title="Equipe"
        action={meta.allowed_actions.includes('create') && <Button onClick={() => setEditing('new')}>Adicionar pessoa</Button>}
      />
      {created && (
        <div role="status" className="mb-4 rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-950">
          {created.password ? (
            <>
              <p><strong>{created.name}</strong> foi cadastrado(a). Senha provisória (aparece só agora):</p>
              <p className="my-2 font-mono text-xl tracking-wider">{created.password}</p>
              <p className="text-sm">Entregue pessoalmente. A troca é obrigatória no primeiro acesso.</p>
            </>
          ) : (
            <p><strong>{created.name}</strong> já tinha acesso ao BarberVix e foi incluído(a) na equipe. Usa a senha atual.</p>
          )}
          <Button variant="secondary" className="mt-2" onClick={() => setCreated(null)}>Entendi</Button>
        </div>
      )}
      <ErrorAlert error={toggle.error} />
      {editing && (
        <MemberForm
          orgId={org.id}
          member={editing === 'new' ? null : editing}
          canGrantAllUnits={meta.can_grant_all_units}
          onCancel={() => setEditing(null)}
          onSaved={(result) => {
            setEditing(null)
            if (result) setCreated(result)
            refresh()
          }}
        />
      )}
      <div className="overflow-x-auto rounded-xl border bg-white">
        <table className="w-full text-left">
          <thead className="bg-gray-100 text-sm text-gray-700">
            <tr>
              <th scope="col" className="p-3">Nome</th>
              <th scope="col" className="p-3">Perfil</th>
              <th scope="col" className="p-3">Unidades</th>
              <th scope="col" className="p-3">Situação</th>
              <th scope="col" className="p-3"><span className="sr-only">Ações</span></th>
            </tr>
          </thead>
          <tbody>
            {members.data.data.map((m) => (
              <tr key={m.id} className="border-t">
                <td className="p-3">
                  {m.user.name} {m.is_me && <span className="text-sm text-gray-600">(você)</span>}
                  {m.user.email && <div className="text-sm text-gray-600">{m.user.email}</div>}
                </td>
                <td className="p-3">{m.role.name}</td>
                <td className="p-3">{m.all_units ? 'Todas' : m.units.map((u) => u.name).join(', ')}</td>
                <td className="p-3"><StatusBadge active={m.status === 'active'} labels={['Ativo', 'Desativado']} /></td>
                <td className="p-3">
                  <div className="flex justify-end gap-2">
                    {m.allowed_actions.includes('update') && <Button variant="secondary" onClick={() => setEditing(m)}>Editar</Button>}
                    {m.allowed_actions.includes('disable') && <Button variant="danger" onClick={() => toggle.mutate(m)}>Desativar</Button>}
                    {m.allowed_actions.includes('enable') && <Button variant="secondary" onClick={() => toggle.mutate(m)}>Reativar</Button>}
                  </div>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {members.data.meta.last_page > 1 && (
        <div className="mt-3 flex items-center gap-2">
          <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Anterior</Button>
          <span>Página {page} de {members.data.meta.last_page}</span>
          <Button variant="secondary" disabled={page >= members.data.meta.last_page} onClick={() => setPage(page + 1)}>Próxima</Button>
        </div>
      )}
    </>
  )
}

type CreateResult = { data: Member; meta: { temporary_password: string | null } }

function MemberForm({ orgId, member, canGrantAllUnits, onCancel, onSaved }: {
  orgId: string
  member: Member | null
  canGrantAllUnits: boolean
  onCancel: () => void
  onSaved: (created?: { name: string; password: string | null }) => void
}) {
  const roles = useQuery({ queryKey: ['roles', orgId], queryFn: () => api.get<{ data: Role[] }>(`/organizations/${orgId}/roles`) })
  const units = useQuery({ queryKey: ['units', orgId], queryFn: () => api.get<{ data: Unit[] }>(`/organizations/${orgId}/units`) })
  const [form, setForm] = useState({
    name: '',
    email: '',
    role_id: member?.role.id ?? '',
    all_units: member?.all_units ?? false,
    unit_ids: member?.units.map((u) => u.id) ?? [],
  })

  const save = useMutation({
    mutationFn: async () => {
      if (member) {
        await api.patch(`/organizations/${orgId}/members/${member.id}`, {
          role_id: form.role_id, all_units: form.all_units, unit_ids: form.unit_ids,
        })
        return undefined
      }
      const res = await api.post<CreateResult>(`/organizations/${orgId}/members`, form)
      return { name: res.data.user.name, password: res.meta.temporary_password }
    },
    onSuccess: (result) => onSaved(result),
  })
  const errors = fieldErrors(save.error)

  const submit = (e: FormEvent) => {
    e.preventDefault()
    save.mutate()
  }
  const toggleUnit = (id: string) =>
    setForm({ ...form, unit_ids: form.unit_ids.includes(id) ? form.unit_ids.filter((u) => u !== id) : [...form.unit_ids, id] })

  return (
    <form onSubmit={submit} className="mb-6 grid gap-4 rounded-xl border bg-white p-4 sm:grid-cols-2">
      <h2 className="text-lg font-medium sm:col-span-2">{member ? `Editar acesso de ${member.user.name}` : 'Adicionar pessoa à equipe'}</h2>
      <div className="sm:col-span-2"><ErrorAlert error={save.error} /></div>
      {!member && (
        <>
          <TextField label="Nome" required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} error={errors.name} />
          <TextField label="E-mail de acesso" type="email" required value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} error={errors.email} />
        </>
      )}
      <SelectField label="Perfil" required value={form.role_id} onChange={(e) => setForm({ ...form, role_id: e.target.value })} error={errors.role_id}>
        <option value="" disabled>Selecione…</option>
        {roles.data?.data.filter((r) => r.assignable || r.id === form.role_id).map((r) => (
          <option key={r.id} value={r.id}>{r.name}</option>
        ))}
      </SelectField>
      <fieldset className="flex flex-col gap-2 sm:col-span-2">
        <legend className="text-sm font-medium text-gray-800">Unidades</legend>
        {canGrantAllUnits && (
          <label className="flex min-h-11 items-center gap-2">
            <input type="checkbox" className="size-5" checked={form.all_units} onChange={(e) => setForm({ ...form, all_units: e.target.checked })} />
            Todas as unidades (inclusive futuras)
          </label>
        )}
        {!form.all_units && units.data?.data.map((u) => (
          <label key={u.id} className="flex min-h-11 items-center gap-2">
            <input type="checkbox" className="size-5" checked={form.unit_ids.includes(u.id)} onChange={() => toggleUnit(u.id)} />
            {u.name}
          </label>
        ))}
        {errors.unit_ids && <p className="text-sm text-red-700">{errors.unit_ids.join(' ')}</p>}
      </fieldset>
      <div className="flex gap-2 sm:col-span-2">
        <Button type="submit" disabled={save.isPending}>Salvar</Button>
        <Button type="button" variant="secondary" onClick={onCancel}>Cancelar</Button>
      </div>
    </form>
  )
}
