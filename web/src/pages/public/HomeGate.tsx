import { Navigate } from 'react-router'
import { useMe } from '../../auth/session'
import { Loading } from '../../components/ui'
import { useHost } from '../../lib/host'
import { OrgPicker } from '../OrgPicker'
import { BarbershopSite } from './BarbershopSite'
import { PlatformLanding } from './PlatformLanding'

/**
 * Início ("/"). O endereço decide o lugar (H1):
 * - endereço do BarberVix: a página da empresa; com login (só a equipe BarberVix), o painel de clientes;
 * - endereço de uma barbearia: a página dela; com login, o painel dela.
 */
export function HomeGate() {
  const me = useMe()
  const host = useHost()
  if (me.isPending || host.isPending) return <div className="grid min-h-dvh place-items-center bg-bg"><Loading /></div>
  if (me.data) {
    if (me.data.user.must_change_password) return <Navigate to="/trocar-senha" replace />
    return <OrgPicker />
  }
  if (host.data?.kind === 'tenant') {
    return host.data.site_enabled && host.data.subdomain ? <BarbershopSite subdomain={host.data.subdomain} /> : <Navigate to="/entrar" replace />
  }
  if (host.data?.kind === 'unknown') return <UnknownAddress />
  return <PlatformLanding />
}

function UnknownAddress() {
  return (
    <main className="grid min-h-dvh place-items-center bg-bg p-6 text-center">
      <div className="max-w-sm">
        <h1 className="font-display text-2xl font-semibold text-ink">Endereço não encontrado</h1>
        <p className="mt-2 text-muted">Confira o endereço com a sua barbearia.</p>
      </div>
    </main>
  )
}
