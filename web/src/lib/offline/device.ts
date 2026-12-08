import { ApiError, api } from '../../api/client'
import { allEvents, appendAtomically, clearAll, kvDelete, kvGet, kvSet, putEvents } from './db'
import type { LocalDevice, LocalEvent, OfflineGrant, OfflineOperator } from './types'

/**
 * Aparelho de contingência (1.9). Só transporte e registro de fatos: o servidor revalida tudo ao
 * sincronizar (ADR-0007). A chave privada é criada não exportável e nunca sai do navegador.
 */
const ZERO = '0'.repeat(64)
const enc = new TextEncoder()

const hex = (buf: ArrayBuffer) => [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, '0')).join('')
const fromHex = (h: string) => new Uint8Array(h.match(/../g)!.map((b) => parseInt(b, 16)))
const b64 = (buf: ArrayBuffer) => btoa(String.fromCharCode(...new Uint8Array(buf)))

export const getDevice = () => kvGet<LocalDevice>('device')
export const getGrant = () => kvGet<OfflineGrant>('grant')
export const getEvents = async () => (await allEvents<LocalEvent>()).sort((a, b) => a.seq - b.seq)

export function cryptoAvailable(): boolean {
  return typeof crypto !== 'undefined' && !!crypto.subtle && typeof indexedDB !== 'undefined'
}

/** Cadastra este navegador como aparelho da unidade (precisa de internet e de offline.manage). */
export async function registerDevice(orgId: string, unit: { id: string; name: string }, name: string): Promise<LocalDevice> {
  const pending = (await getEvents()).filter((e) => e.status === 'pending')
  if (pending.length) throw new Error('Há registros offline não sincronizados neste aparelho. Sincronize antes de cadastrar de novo.')
  const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify'])
  const spki = b64(await crypto.subtle.exportKey('spki', keys.publicKey))
  const res = await api.post<{ data: { id: string } }>(`/organizations/${orgId}/offline/devices`, { unit_id: unit.id, name, public_key: spki })
  await clearAll()
  const device: LocalDevice = { orgId, unitId: unit.id, unitName: unit.name, deviceId: res.data.id, name, keys, lastSeq: 0, lastHash: ZERO }
  await kvSet('device', device)
  return device
}

export async function forgetDevice(): Promise<void> {
  await clearAll()
}

/** Nova autorização e fotografia do dia (O2, O14). */
export async function refreshGrant(): Promise<OfflineGrant> {
  const device = await getDevice()
  if (!device) throw new Error('Aparelho não cadastrado.')
  const res = await api.post<{ data: OfflineGrant }>(`/organizations/${device.orgId}/offline/devices/${device.deviceId}/grant`, { device_time_ms: Date.now() })
  await kvSet('grant', res.data)
  return res.data
}

/** O14: a fotografia vale só para o dia em que foi tirada. */
export async function dropStaleSnapshot(): Promise<void> {
  const grant = await getGrant()
  if (!grant) return
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: grant.unit.timezone }).format(new Date())
  if (grant.business_date !== today) await kvDelete('grant')
}

export async function checkPin(op: OfflineOperator, pin: string): Promise<boolean> {
  const base = await crypto.subtle.importKey('raw', enc.encode(pin), 'PBKDF2', false, ['deriveBits'])
  const bits = await crypto.subtle.deriveBits({ name: 'PBKDF2', salt: fromHex(op.salt), iterations: op.iterations, hash: 'SHA-256' }, base, 256)
  return hex(bits) === op.hash
}

/** Registra um fato: encadeia (hash do anterior) e assina com a chave do aparelho. */
export async function record(type: string, payload: Record<string, unknown>, operator: OfflineOperator): Promise<LocalEvent> {
  const device = await getDevice()
  const grant = await getGrant()
  if (!device || !grant) throw new Error('Aparelho sem autorização offline.')
  if (device.blocked) throw new Error(device.blocked)
  const seq = device.lastSeq + 1
  const id = crypto.randomUUID()
  const deviceTime = Date.now()
  const body = JSON.stringify({ id, seq, prev: device.lastHash, type, payload, operator: operator.membership_id, device_time: deviceTime, grant: grant.grant.id })
  const hash = hex(await crypto.subtle.digest('SHA-256', enc.encode(device.lastHash + body)))
  const signature = b64(await crypto.subtle.sign({ name: 'ECDSA', hash: 'SHA-256' }, device.keys.privateKey, enc.encode(hash)))
  const event: LocalEvent = { seq, id, type, payload, operator: operator.membership_id, operatorName: operator.name, device_time: deviceTime, body, hash, signature, status: 'pending' }
  await appendAtomically(event, 'device', { ...device, lastSeq: seq, lastHash: hash })
  return event
}

export type SyncOutcome = { applied: number; rejected: number; flagged: number; needsLogin?: boolean; blocked?: string }

/** Envia os pendentes em ordem; o servidor revalida e responde evento a evento (O6–O10). */
export async function sync(): Promise<SyncOutcome> {
  const device = await getDevice()
  if (!device) return { applied: 0, rejected: 0, flagged: 0 }
  const events = await getEvents()
  const pending = events.filter((e) => e.status === 'pending').slice(0, 200)
  if (!pending.length) return { applied: 0, rejected: 0, flagged: 0 }
  try {
    const res = await api.post<{ data: { results: { id: string; status: 'applied' | 'rejected'; flagged: boolean; message: string | null }[] } }>(
      `/organizations/${device.orgId}/offline/devices/${device.deviceId}/sync`,
      { events: pending.map((e) => ({ body: e.body, hash: e.hash, signature: e.signature })) },
    )
    const byId = new Map(res.data.results.map((r) => [r.id, r]))
    const updated = pending.filter((e) => byId.has(e.id)).map((e) => {
      const r = byId.get(e.id)!
      return { ...e, status: r.status, flagged: r.flagged, message: r.message }
    })
    await putEvents(updated)
    return {
      applied: updated.filter((e) => e.status === 'applied').length,
      rejected: updated.filter((e) => e.status === 'rejected').length,
      flagged: updated.filter((e) => e.flagged).length,
    }
  } catch (e) {
    if (e instanceof ApiError && (e.status === 401 || e.status === 419)) return { applied: 0, rejected: 0, flagged: 0, needsLogin: true }
    if (e instanceof ApiError && ['integrity_failed', 'device_blocked', 'device_revoked'].includes(e.code)) {
      await kvSet('device', { ...device, blocked: e.message })
      return { applied: 0, rejected: 0, flagged: 0, blocked: e.message }
    }
    throw e
  }
}
