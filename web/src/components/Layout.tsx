import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Navigate, NavLink, Outlet, useNavigate, useParams } from 'react-router'
import { api } from '../api/client'
import { shows, useMe } from '../auth/session'
import { Loading } from './ui'

/** Exige login (e troca de senha provisória) antes de qualquer tela interna. */
export function RequireAuth() {
  const me = useMe()
  if (me.isPending) return <Loading />
  if (!me.data) return <Navigate to="/entrar" replace />
  if (me.data.user.must_change_password) return <Navigate to="/trocar-senha" replace />
  return <Outlet />
}

export function useCurrentOrg() {
  const { orgId } = useParams()
  const me = useMe()
  return me.data?.organizations.find((o) => o.id === orgId)
}

export function OrgLayout() {
  const me = useMe()
  const org = useCurrentOrg()
  const navigate = useNavigate()
  const client = useQueryClient()
  const logout = useMutation({
    mutationFn: () => api.post('/auth/logout'),
    onSettled: () => {
      client.clear()
      navigate('/entrar', { replace: true })
    },
  })

  if (!org) return <Navigate to="/" replace />

  const links = [
    { to: 'unidades', label: 'Unidades', show: shows(org, 'units.view') },
    { to: 'equipe', label: 'Equipe', show: shows(org, 'members.view') },
    { to: 'auditoria', label: 'Auditoria', show: shows(org, 'audit.view') },
  ].filter((l) => l.show)

  return (
    <div className="min-h-screen bg-gray-50">
      <a href="#conteudo" className="sr-only focus:not-sr-only focus:absolute focus:p-2">Pular para o conteúdo</a>
      <header className="bg-brand-700 text-white">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-3 px-4 py-3">
          <div>
            <p className="text-lg font-semibold">BarberVix · {org.name}</p>
            <p className="text-sm text-white/80">{me.data?.user.name} · {org.role.name}</p>
          </div>
          <div className="flex items-center gap-2">
            {(me.data?.organizations.length ?? 0) > 1 && <NavLink to="/" className="underline">Trocar organização</NavLink>}
            <NavLink to="/trocar-senha" className="rounded px-2 py-1 underline">Senha</NavLink>
            <button onClick={() => logout.mutate()} className="min-h-11 rounded-lg border border-white/40 px-3">Sair</button>
          </div>
        </div>
        <nav aria-label="Principal" className="mx-auto flex max-w-6xl gap-1 overflow-x-auto px-4">
          {links.map((l) => (
            <NavLink
              key={l.to}
              to={l.to}
              className={({ isActive }) => `rounded-t-lg px-4 py-2 ${isActive ? 'bg-gray-50 font-medium text-gray-900' : 'text-white'}`}
            >
              {l.label}
            </NavLink>
          ))}
        </nav>
      </header>
      <main id="conteudo" className="mx-auto max-w-6xl p-4">
        <Outlet />
      </main>
    </div>
  )
}

export function OrgPicker() {
  const me = useMe()
  const orgs = me.data?.organizations ?? []

  if (orgs.length === 1) return <Navigate to={`/o/${orgs[0].id}/unidades`} replace />

  return (
    <main className="mx-auto max-w-lg p-6">
      <h1 className="mb-4 text-2xl font-semibold">Escolha a organização</h1>
      {orgs.length === 0 && <p className="text-gray-700">Você ainda não tem acesso a nenhuma barbearia. Peça ao responsável para incluir você na equipe.</p>}
      <ul className="flex flex-col gap-2">
        {orgs.map((o) => (
          <li key={o.id}>
            <NavLink to={`/o/${o.id}/unidades`} className="block rounded-xl border bg-white p-4 hover:bg-gray-50">
              <span className="font-medium">{o.name}</span> <span className="text-gray-600">· {o.role.name}</span>
            </NavLink>
          </li>
        ))}
      </ul>
    </main>
  )
}
