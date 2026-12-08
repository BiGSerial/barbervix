import { useQuery, useQueryClient } from '@tanstack/react-query'
import { api, ApiError } from '../api/client'
import type { Me, MeOrganization } from '../api/types'

/** Sessão do usuário: vem sempre de GET /me (fonte da verdade é o servidor). */
export function useMe() {
  return useQuery({
    queryKey: ['me'],
    queryFn: async () => {
      try {
        return (await api.get<{ data: Me }>('/me')).data
      } catch (e) {
        if (e instanceof ApiError && e.status === 401) return null
        throw e
      }
    },
    staleTime: 60_000,
  })
}

export function useRefreshMe() {
  const client = useQueryClient()
  return () => client.invalidateQueries({ queryKey: ['me'] })
}

/** Permissões só decidem o que EXIBIR; o servidor checa novamente em cada ação. */
export function shows(org: MeOrganization | undefined, permission: string): boolean {
  return !!org?.permissions.includes(permission)
}
