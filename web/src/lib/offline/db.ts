/**
 * IndexedDB mínimo da contingência (1.9). Guarda o aparelho (com a chave privada NÃO exportável),
 * a autorização com a fotografia do dia e o diário de eventos. Nada de telefone ou e-mail.
 */
const NAME = 'barbervix-offline'
const VERSION = 1

function open(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open(NAME, VERSION)
    req.onupgradeneeded = () => {
      const db = req.result
      if (!db.objectStoreNames.contains('kv')) db.createObjectStore('kv')
      if (!db.objectStoreNames.contains('events')) db.createObjectStore('events', { keyPath: 'seq' })
    }
    req.onsuccess = () => resolve(req.result)
    req.onerror = () => reject(req.error)
  })
}

function done(tx: IDBTransaction): Promise<void> {
  return new Promise((resolve, reject) => {
    tx.oncomplete = () => resolve()
    tx.onerror = () => reject(tx.error)
    tx.onabort = () => reject(tx.error)
  })
}

function result<T>(req: IDBRequest): Promise<T> {
  return new Promise((resolve, reject) => {
    req.onsuccess = () => resolve(req.result as T)
    req.onerror = () => reject(req.error)
  })
}

export async function kvGet<T>(key: string): Promise<T | undefined> {
  const db = await open()
  return result<T | undefined>(db.transaction('kv').objectStore('kv').get(key))
}

export async function kvSet(key: string, value: unknown): Promise<void> {
  const db = await open()
  const tx = db.transaction('kv', 'readwrite')
  tx.objectStore('kv').put(value, key)
  await done(tx)
}

export async function kvDelete(key: string): Promise<void> {
  const db = await open()
  const tx = db.transaction('kv', 'readwrite')
  tx.objectStore('kv').delete(key)
  await done(tx)
}

export async function allEvents<T>(): Promise<T[]> {
  const db = await open()
  return result<T[]>(db.transaction('events').objectStore('events').getAll())
}

export async function putEvents(events: unknown[]): Promise<void> {
  const db = await open()
  const tx = db.transaction('events', 'readwrite')
  for (const e of events) tx.objectStore('events').put(e)
  await done(tx)
}

/** Grava o evento e o novo topo da cadeia na mesma transação: não há como ficar um sem o outro. */
export async function appendAtomically(event: unknown, deviceKey: string, device: unknown): Promise<void> {
  const db = await open()
  const tx = db.transaction(['events', 'kv'], 'readwrite')
  tx.objectStore('events').add(event)
  tx.objectStore('kv').put(device, deviceKey)
  await done(tx)
}

export async function clearAll(): Promise<void> {
  const db = await open()
  const tx = db.transaction(['events', 'kv'], 'readwrite')
  tx.objectStore('events').clear()
  tx.objectStore('kv').clear()
  await done(tx)
}
