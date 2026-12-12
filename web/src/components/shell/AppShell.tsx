import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ArrowLeftRight, ChevronsUpDown, CloudOff, KeyRound, LogOut, Menu as MenuIcon, Search, SlidersHorizontal } from 'lucide-react'
import { Suspense, useState } from 'react'
import { Link, Navigate, NavLink, Outlet, useLocation, useNavigate } from 'react-router'
import { ApiError, api } from '../../api/client'
import type { MeOrganization, NavItem } from '../../api/types'
import { useAppearanceSync, useCurrentOrg, useMe } from '../../auth/session'
import { isMac, useOnline, useShortcut } from '../../lib/hooks'
import { Sheet } from '../overlay'
import { Menu, MenuItem } from '../overlay'
import { Avatar, BrandMark, Button, Kbd, Loading } from '../ui'
import { cx } from '../../lib/cx'
import { CommandPalette } from './CommandPalette'
import { Credit } from './Credit'
import { BillingNotice } from './BillingNotice'
import { DemoBanner } from './DemoBanner'
import { screenIcon } from './icons'

/** Exige login (e troca de senha provisória) antes de qualquer tela interna. */
export function RequireAuth() {
  const me = useMe()
  const location = useLocation()
  if (me.isPending) return <Loading />
  if (me.error instanceof ApiError && me.error.status === 0) return <OfflineGate />
  if (!me.data) return <Navigate to="/entrar" replace state={{ from: location.pathname }} />
  if (me.data.user.must_change_password) return <Navigate to="/trocar-senha" replace />
  return <Outlet />
}

/** Sem internet ao abrir o app: leva ao modo contingência (1.9). */
function OfflineGate() {
  return (
    <div className="grid min-h-dvh place-items-center bg-bg p-6">
      <div className="max-w-md rounded-2xl border border-line bg-surface p-6 text-center shadow-card">
        <CloudOff className="mx-auto size-10 text-warn" aria-hidden />
        <h1 className="mt-3 font-display text-2xl font-semibold text-ink">Sem internet</h1>
        <p className="mt-2 text-muted">O sistema precisa de conexão. Na recepção, use o modo contingência: os registros são conferidos quando a internet voltar.</p>
        <Link to="/contingencia" className="mt-5 inline-flex min-h-11 items-center gap-2 rounded-xl bg-brand px-5 font-semibold text-on-brand">Abrir modo contingência</Link>
      </div>
    </div>
  )
}

/** Abre a tela inicial que o servidor calculou para esta pessoa nesta barbearia. */
export function OrgIndex() {
  const org = useCurrentOrg()
  return <Navigate to={org?.start_path ?? 'preferencias'} replace />
}

export function OrgLayout() {
  const me = useMe()
  const org = useCurrentOrg()
  const navigate = useNavigate()
  const client = useQueryClient()
  const [paletteOpen, setPaletteOpen] = useState(false)
  const [moreOpen, setMoreOpen] = useState(false)
  const online = useOnline()

  useAppearanceSync(org?.branding.palette)
  useShortcut((e) => (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k', () => setPaletteOpen((o) => !o))

  const logout = useMutation({
    mutationFn: () => api.post('/auth/logout'),
    onSettled: () => {
      client.clear()
      navigate('/entrar', { replace: true })
    },
  })

  if (!org || !me.data) return <Navigate to="/" replace />

  // Grupos na ordem que o servidor mandou; o primeiro (dia a dia) alimenta a barra do celular.
  const groups = groupNav(org.navigation)
  const main = groups[0]?.section === 'main' ? groups[0].items : []
  const rest = org.navigation.filter((n) => n.section !== 'main')
  const multiOrg = me.data.organizations.length > 1 || me.data.invitations.length > 0
  const base = `/o/${org.id}`

  const userMenu = (side: 'top' | 'bottom', align: 'start' | 'end') => (
    <Menu
      label="Minha conta"
      side={side}
      align={align}
      trigger={(props) => (
        <button {...props} className="flex w-full items-center gap-3 rounded-xl p-2 text-left hover:bg-surface-2">
          <Avatar name={me.data!.user.name} src={me.data!.user.photo_url} size="sm" />
          <span className="min-w-0 flex-1 max-lg:sr-only">
            <span className="block truncate text-sm font-semibold text-ink">{me.data!.user.name}</span>
            <span className="block truncate text-xs text-muted">{org.role.name}</span>
          </span>
          <ChevronsUpDown className="size-4 text-muted max-lg:hidden" aria-hidden />
        </button>
      )}
    >
      {(close) => (
        <>
          <MenuItem icon={<SlidersHorizontal className="size-4" />} onSelect={() => { close(); navigate(`${base}/preferencias`) }}>
            Minhas preferências
          </MenuItem>
          <MenuItem icon={<KeyRound className="size-4" />} onSelect={() => { close(); navigate('/trocar-senha') }}>Trocar senha</MenuItem>
          {multiOrg && (
            <MenuItem icon={<ArrowLeftRight className="size-4" />} onSelect={() => { close(); navigate('/') }}>Trocar de barbearia</MenuItem>
          )}
          <div className="my-1 h-px bg-line" />
          <MenuItem icon={<LogOut className="size-4" />} tone="danger" onSelect={() => { close(); logout.mutate() }}>Sair</MenuItem>
        </>
      )}
    </Menu>
  )

  return (
    <div className="min-h-dvh lg:pl-72">
      <a href="#conteudo" className="sr-only z-50 rounded-xl bg-surface p-3 focus:not-sr-only focus:fixed focus:left-3 focus:top-3">
        Pular para o conteúdo
      </a>

      {/* Barra lateral (computador/tablet) */}
      <aside className="fixed inset-y-0 left-0 z-20 hidden w-72 flex-col border-r border-line bg-surface lg:flex">
        <OrgHeader org={org} />
        <div className="px-3">
          <button
            onClick={() => setPaletteOpen(true)}
            className="flex min-h-10 w-full items-center gap-2 rounded-xl border border-line bg-bg px-3 text-sm text-muted hover:text-ink"
          >
            <Search className="size-4" aria-hidden /> Buscar…
            <span className="ml-auto flex gap-0.5"><Kbd>{isMac ? '⌘' : 'Ctrl'}</Kbd><Kbd>K</Kbd></span>
          </button>
        </div>
        <nav aria-label="Principal" className="mt-4 flex-1 overflow-y-auto px-3">
          <NavGroups groups={groups} base={base} />
        </nav>
        <div className="border-t border-line p-3">
          {userMenu('top', 'start')}
          <Credit className="mt-2 px-2" />
        </div>
      </aside>

      {/* Barra superior (celular) */}
      <header className="sticky top-0 z-20 flex items-center gap-2 border-b border-line bg-surface/90 px-3 py-2 backdrop-blur lg:hidden">
        <BrandMark name={org.branding.display_name} logoUrl={org.branding.logo_url} size="sm" />
        <p className="min-w-0 flex-1 truncate font-semibold text-ink">{org.branding.display_name}</p>
        <Button variant="ghost" size="icon" aria-label="Buscar" onClick={() => setPaletteOpen(true)}>
          <Search className="size-5" />
        </Button>
        {userMenu('bottom', 'end')}
      </header>

      <main id="conteudo" className="mx-auto w-full max-w-7xl px-4 pb-28 pt-6 sm:px-6 lg:px-10 lg:pb-12 lg:pt-10 2xl:max-w-[104rem] 2xl:px-14">
        {!online && (
          <p role="status" className="mb-4 flex flex-wrap items-center gap-2 rounded-xl bg-warn-soft p-3 text-sm text-ink">
            <CloudOff className="size-4 text-warn" aria-hidden /> Sem internet. O que você fizer aqui pode não ser salvo.
            <Link to="/contingencia" className="font-semibold text-brand underline">Abrir modo contingência</Link>
          </p>
        )}
        <BillingNotice org={org} />
        <DemoBanner org={org} />
        <Suspense fallback={<Loading />}>
          <Outlet />
        </Suspense>
      </main>

      {/* Navegação inferior (celular), como em um app */}
      <nav aria-label="Principal" className="fixed inset-x-0 bottom-0 z-20 border-t border-line bg-surface/95 pb-[env(safe-area-inset-bottom)] backdrop-blur lg:hidden">
        <ul className="mx-auto flex max-w-lg">
          {main.slice(0, 4).map((n) => (
            <li key={n.key} className="flex-1">
              <NavLink
                to={`${base}/${n.path}`}
                className={({ isActive }) => cx('flex min-h-16 flex-col items-center justify-center gap-1 text-xs font-medium', isActive ? 'text-brand-text' : 'text-muted')}
              >
                {screenIcon(n.key, 'size-6')}
                {n.label}
              </NavLink>
            </li>
          ))}
          {(main.length > 4 || rest.length > 0) && (
            <li className="flex-1">
              <button onClick={() => setMoreOpen(true)} className="flex min-h-16 w-full flex-col items-center justify-center gap-1 text-xs font-medium text-muted">
                <MenuIcon className="size-6" aria-hidden /> Mais
              </button>
            </li>
          )}
        </ul>
      </nav>

      <Sheet open={moreOpen} onOpenChange={setMoreOpen} title="Mais opções">
        <nav aria-label="Mais opções" onClick={() => setMoreOpen(false)}>
          <NavGroups groups={groupNav([...main.slice(4), ...rest])} base={base} />
          <NavLink to={`${base}/preferencias`} className="mt-1 flex min-h-12 items-center gap-3 rounded-xl px-3 font-medium text-ink hover:bg-surface-2">
            <SlidersHorizontal className="size-5" aria-hidden /> Minhas preferências
          </NavLink>
        </nav>
        <Credit className="mt-8 text-center" />
      </Sheet>

      <CommandPalette org={org} open={paletteOpen} onOpenChange={setPaletteOpen} onLogout={() => logout.mutate()} />
    </div>
  )
}

function OrgHeader({ org }: { org: MeOrganization }) {
  return (
    <div className="flex items-center gap-3 p-5">
      <BrandMark name={org.branding.display_name} logoUrl={org.branding.logo_url} />
      <div className="min-w-0">
        <p className="truncate font-semibold text-ink">{org.branding.display_name}</p>
        <p className="truncate text-xs text-muted">
          {org.units.length === 1 ? org.units[0].name : `${org.units.length} unidades`}
        </p>
      </div>
    </div>
  )
}

type NavGroup = { section: string; label: string | null; items: NavItem[] }

function groupNav(items: NavItem[]): NavGroup[] {
  const groups: NavGroup[] = []
  for (const n of items) {
    const last = groups.at(-1)
    if (last?.section === n.section) last.items.push(n)
    else groups.push({ section: n.section, label: n.section_label, items: [n] })
  }
  return groups
}

function NavGroups({ groups, base }: { groups: NavGroup[]; base: string }) {
  return groups.map((g, i) => (
    <section key={g.section} aria-label={g.label ?? undefined} className={cx(i > 0 && 'mt-5')}>
      {g.label && <p className="mb-1 px-3 text-xs font-semibold uppercase tracking-wide text-muted">{g.label}</p>}
      <NavList items={g.items} base={base} />
    </section>
  ))
}

function NavList({ items, base }: { items: NavItem[]; base: string }) {
  return (
    <ul className="flex flex-col gap-0.5">
      {items.map((n) => (
        <li key={n.key}>
          <NavLink
            to={`${base}/${n.path}`}
            className={({ isActive }) =>
              cx(
                'flex min-h-10 items-center gap-3 rounded-xl px-3 font-medium transition',
                isActive ? 'bg-brand-soft text-brand-text' : 'text-muted hover:bg-surface-2 hover:text-ink',
              )
            }
          >
            {screenIcon(n.key)}
            {n.label}
          </NavLink>
        </li>
      ))}
    </ul>
  )
}
