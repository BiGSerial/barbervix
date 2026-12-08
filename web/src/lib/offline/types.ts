export type OfflineOperator = { membership_id: string; name: string; salt: string; hash: string; iterations: number; operations: string[] }

export type SnapshotVisit = {
  id: string; name: string; status: string; professional_id: string | null; preferred_professional_id: string | null
  checked_in_at: string; appointment_time: string | null
  tab: { status: string; label: string; total_cents: number; items: { id: string; name: string; quantity: number; price_cents: number }[] } | null
}

export type OfflineGrant = {
  grant: { id: string; device_id: string; issued_at: string; expires_at: string; expires_label: string; skew_ms: number; max_payment_cents: number; price_version: string }
  device: { id: string; name: string; last_sequence: number; last_hash: string }
  organization: { id: string; name: string }
  unit: { id: string; name: string; timezone: string }
  business_date: string
  operators: OfflineOperator[]
  snapshot: {
    services: { id: string; name: string; price_cents: number }[]
    professionals: { id: string; name: string }[]
    payment_methods: { id: string; name: string; kind: string }[]
    visits: SnapshotVisit[]
    appointments: { id: string; name: string; time: string; professional_id: string | null }[]
  }
}

export type LocalDevice = {
  orgId: string; unitId: string; unitName: string; deviceId: string; name: string
  keys: CryptoKeyPair
  lastSeq: number; lastHash: string
  blocked?: string
}

export type EventStatus = 'pending' | 'applied' | 'rejected'

export type LocalEvent = {
  seq: number; id: string; type: string; payload: Record<string, unknown>; operator: string; operatorName: string
  device_time: number; body: string; hash: string; signature: string
  status: EventStatus; flagged?: boolean; message?: string | null
}
