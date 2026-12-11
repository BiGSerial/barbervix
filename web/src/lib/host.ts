import { useQuery } from '@tanstack/react-query'
import { api } from '../api/client'

/**
 * O que é este endereço (1.37, H1). Quem decide é o servidor:
 * - platform: o endereço do BarberVix (página da empresa e entrada da equipe BarberVix);
 * - tenant: o endereço de uma barbearia (página e painel dela);
 * - unknown: endereço que não leva a lugar nenhum.
 */
export type HostInfo = {
  kind: 'platform' | 'tenant' | 'unknown'
  subdomain: string | null
  name: string | null
  site_enabled: boolean
  contact_email: string | null
}

export function useHost() {
  return useQuery({
    queryKey: ['site-host'],
    queryFn: () => api.get<{ data: HostInfo }>('/public/site-host').then((r) => r.data),
    staleTime: Infinity,
    retry: false,
  })
}
