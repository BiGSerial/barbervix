import { useQuery } from '@tanstack/react-query'
import { api } from '../../api/client'
import type { Account } from './types'

export function useAccount(orgId: string) {
  return useQuery({ queryKey: ['platform', 'account', orgId], queryFn: () => api.get<{ data: Account }>(`/platform/organizations/${orgId}/account`) })
}
