import { useQuery } from '@tanstack/react-query'
import { Navigate } from 'react-router'
import { api } from '../../api/client'
import { useMe } from '../../auth/session'
import { Loading } from '../../components/ui'
import { OrgPicker } from '../OrgPicker'
import { BarbershopSite } from './BarbershopSite'
import { PlatformLanding } from './PlatformLanding'

/**
 * Início ("/"): com login, a escolha da barbearia; sem login, a página do endereço — a da
 * barbearia (no endereço dela) ou a do BarberVix (no endereço principal).
 */
export function HomeGate() {
  const me = useMe()
  const host = useQuery({
    queryKey: ['site-host'], queryFn: () => api.get<{ data: { subdomain: string | null } }>('/public/site-host'),
    enabled: me.isSuccess && !me.data, staleTime: Infinity, retry: false,
  })
  if (me.isPending) return <div className="grid min-h-dvh place-items-center bg-bg"><Loading /></div>
  if (me.data) {
    if (me.data.user.must_change_password) return <Navigate to="/trocar-senha" replace />
    return <OrgPicker />
  }
  if (host.isPending && me.isSuccess) return <div className="grid min-h-dvh place-items-center bg-bg"><Loading /></div>
  const subdomain = host.data?.data.subdomain
  return subdomain ? <BarbershopSite subdomain={subdomain} /> : <PlatformLanding />
}
