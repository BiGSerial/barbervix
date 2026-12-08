import type { LocalEvent, OfflineGrant } from './types'

/**
 * Exibição da fila local: a fotografia do dia com os fatos ainda não confirmados por cima.
 * Não decide nada: quem confirma ou recusa é o servidor na sincronização (O15). O total é só uma
 * estimativa pela tabela da autorização.
 */
export type LocalVisit = {
  id: string; name: string; status: string; professionalId: string | null; preferredId: string | null; time: string | null
  tab: { status: string; label: string; estimateCents: number; items: { id: string; name: string; quantity: number; priceCents: number }[] } | null
  pending: boolean
}

export type LocalState = { visits: LocalVisit[]; appointments: OfflineGrant['snapshot']['appointments'] }

export function project(grant: OfflineGrant, events: LocalEvent[]): LocalState {
  const visits = new Map<string, LocalVisit>()
  for (const v of grant.snapshot.visits) {
    visits.set(v.id, {
      id: v.id, name: v.name, status: v.status, professionalId: v.professional_id, preferredId: v.preferred_professional_id, time: v.appointment_time,
      tab: v.tab ? { status: v.tab.status, label: v.tab.label, estimateCents: v.tab.total_cents, items: v.tab.items.map((i) => ({ id: i.id, name: i.name, quantity: i.quantity, priceCents: i.price_cents })) } : null,
      pending: false,
    })
  }
  let appointments = [...grant.snapshot.appointments]
  const price = (id: unknown) => grant.snapshot.services.find((s) => s.id === id)
  // Só o que veio depois da fotografia e não foi recusado.
  for (const e of events.filter((x) => x.seq > grant.device.last_sequence && x.status !== 'rejected')) {
    const p = e.payload
    const v = visits.get(String(p.visit_id ?? ''))
    const touch = (visit: LocalVisit | undefined, patch: Partial<LocalVisit>) => visit && visits.set(visit.id, { ...visit, ...patch, pending: e.status === 'pending' || visit.pending })
    switch (e.type) {
      case 'walk_in':
        visits.set(String(p.visit_id), { id: String(p.visit_id), name: String(p.name), status: 'waiting', professionalId: null, preferredId: (p.professional_id as string) ?? null, time: null, tab: null, pending: e.status === 'pending' })
        break
      case 'check_in': {
        const a = appointments.find((x) => x.id === p.appointment_id)
        appointments = appointments.filter((x) => x.id !== p.appointment_id)
        if (a) visits.set(String(p.visit_id), { id: String(p.visit_id), name: a.name, status: 'waiting', professionalId: null, preferredId: a.professional_id, time: a.time, tab: null, pending: e.status === 'pending' })
        break
      }
      case 'call':
        touch(v, { status: 'called', professionalId: String(p.professional_id) })
        break
      case 'transition':
        if (p.action === 'start') touch(v, { status: 'in_service', tab: v?.tab ?? { status: 'open', label: 'nova', estimateCents: 0, items: [] } })
        if (p.action === 'finish') touch(v, { status: 'done', tab: v?.tab ? { ...v.tab, status: v.tab.items.length ? 'closed' : 'open' } : null })
        if (p.action === 'missed' || p.action === 'left') touch(v, { status: String(p.action) })
        break
      case 'add_item': {
        const s = price(p.service_id)
        if (v?.tab && s) touch(v, { tab: { ...v.tab, estimateCents: v.tab.estimateCents + s.price_cents, items: [...v.tab.items, { id: String(p.item_id), name: s.name, quantity: 1, priceCents: s.price_cents }] } })
        break
      }
      case 'pay':
        if (v?.tab) touch(v, { tab: { ...v.tab, status: 'paid' } })
        break
    }
  }
  return { visits: [...visits.values()], appointments }
}
