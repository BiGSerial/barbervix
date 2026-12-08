import { api } from '../../api/client'
import type { AdjustmentList, ConsumptionList } from '../../api/types'

/** Consultas da conta do profissional (1.15): consumo e vales/bônus. */
export function consumptionQuery(orgId: string, params: Record<string, string>) {
  const qs = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== '')).toString()
  return { queryKey: ['consumptions', orgId, qs], queryFn: () => api.get<ConsumptionList>(`/organizations/${orgId}/consumptions?${qs}`) }
}

export function adjustmentQuery(orgId: string, params: Record<string, string>) {
  const qs = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== '')).toString()
  return { queryKey: ['adjustments', orgId, qs], queryFn: () => api.get<AdjustmentList>(`/organizations/${orgId}/adjustments?${qs}`) }
}
