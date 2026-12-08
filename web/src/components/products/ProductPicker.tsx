import { useMutation, useQuery } from '@tanstack/react-query'
import { PackageOpen, ScanBarcode, Search } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../api/client'
import type { Option, ProductRow } from '../../api/types'
import { cx } from '../../lib/cx'
import { errorMessage } from '../../lib/errors'
import { useDebounced } from '../../lib/hooks'
import { Modal } from '../overlay'
import { Badge, Button, SelectField } from '../ui'
import { BarcodeScanner } from './BarcodeScanner'

type Found = { data: ProductRow[]; meta: { exact_id: string | null } }

/**
 * Venda de produto na comanda (1.10, E9–E11): busca por nome ou código (câmera ou leitor que digita).
 * Saldo e preço vêm do servidor, que também baixa o estoque e recusa se não houver saldo.
 */
export function ProductPicker({ orgId, tabId, professionals, defaultProfessional, loading, onClose, onSubmit }: {
  orgId: string; tabId: string; professionals: Option[]; defaultProfessional: string | null; loading: boolean
  onClose: () => void; onSubmit: (body: { product_id: string; quantity: number; professional_id: string | null }) => void
}) {
  const [search, setSearch] = useState('')
  const q = useDebounced(search.trim(), 250)
  const [chosen, setChosen] = useState<ProductRow | null>(null)
  const [quantity, setQuantity] = useState('1')
  const [seller, setSeller] = useState(defaultProfessional ?? '')
  const [scanning, setScanning] = useState(false)
  const [notFound, setNotFound] = useState<string | null>(null)
  const base = `/organizations/${orgId}/tabs/${tabId}/products`
  const list = useQuery({ queryKey: ['tab-products', tabId, q], queryFn: () => api.get<Found>(`${base}?${new URLSearchParams(q ? { q } : {})}`), placeholderData: (p) => p })
  const lookup = useMutation({
    mutationFn: (code: string) => api.get<Found>(`${base}?${new URLSearchParams({ code })}`),
    onSuccess: (res, code) => {
      const hit = res.data.find((p) => p.id === res.meta.exact_id)
      if (hit) { setChosen(hit); setNotFound(null) } else setNotFound(code)
    },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const onSearch = (e: FormEvent) => {
    e.preventDefault()
    const text = search.trim()
    const rows = list.data?.data ?? []
    if (text && rows.length === 1 && q === text) setChosen(rows[0])
    else if (text) lookup.mutate(text) // leitor USB/Bluetooth: digita o código e tecla Enter
  }
  const max = Math.min(10, chosen?.stock.quantity ?? 0)

  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Vender produto" description="O estoque da unidade baixa ao lançar e volta se o item for removido.">
      {chosen ? (
        <div className="flex flex-col gap-4">
          <div className="flex items-center gap-3 rounded-2xl border border-line p-3">
            <div className="min-w-0 flex-1">
              <p className="truncate font-semibold text-ink">{chosen.name}</p>
              <p className="text-sm text-muted">{chosen.price_label} · {chosen.stock.quantity} em estoque</p>
            </div>
            <Button size="sm" variant="ghost" onClick={() => setChosen(null)}>Trocar</Button>
          </div>
          {max === 0 ? <p role="alert" className="rounded-xl bg-warn-soft p-3 text-sm text-ink">Sem estoque nesta unidade. A gerência precisa dar entrada antes de vender.</p> : (
            <div className="grid grid-cols-[6rem_1fr] gap-3">
              <SelectField label="Qtd." value={quantity} onChange={(e) => setQuantity(e.target.value)}>
                {Array.from({ length: max }, (_, i) => <option key={i + 1} value={i + 1}>{i + 1}</option>)}
              </SelectField>
              <SelectField label="Vendido por" value={seller} onChange={(e) => setSeller(e.target.value)}>
                <option value="">Ninguém em especial</option>
                {professionals.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </SelectField>
            </div>
          )}
          <div className="flex justify-end gap-2">
            <Button variant="secondary" onClick={onClose}>Cancelar</Button>
            <Button disabled={max === 0} loading={loading} autoFocus
              onClick={() => onSubmit({ product_id: chosen.id, quantity: Number(quantity), professional_id: seller || null })}>Lançar</Button>
          </div>
        </div>
      ) : (
        <div className="flex flex-col gap-3">
          <form onSubmit={onSearch} className="flex gap-2" role="search">
            <div className="relative flex-1">
              <Search className="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted" aria-hidden />
              <input type="search" autoFocus aria-label="Buscar produto por nome ou código" placeholder="Nome ou código (pode bipar)" autoComplete="off"
                value={search} onChange={(e) => { setSearch(e.target.value); setNotFound(null) }}
                className="min-h-[var(--control-h)] w-full rounded-xl border border-line bg-surface pl-10 pr-3 text-ink placeholder:text-muted" />
            </div>
            <Button type="button" variant="secondary" icon={<ScanBarcode className="size-5" aria-hidden />} onClick={() => setScanning(true)}>Ler</Button>
          </form>
          {notFound && <p role="status" className="rounded-xl bg-warn-soft p-3 text-sm text-ink">Nenhum produto ativo com o código <span className="font-mono font-semibold">{notFound}</span>.</p>}
          <ul className="max-h-80 divide-y divide-line overflow-y-auto rounded-2xl border border-line" aria-label="Produtos">
            {(list.data?.data ?? []).map((p) => (
              <li key={p.id}>
                <button type="button" onClick={() => setChosen(p)} className={cx('flex w-full items-center gap-3 p-3 text-left hover:bg-surface-2', p.stock.quantity <= 0 && 'opacity-60')}>
                  <span className="min-w-0 flex-1"><span className="block truncate font-medium text-ink">{p.name}</span><span className="text-sm text-muted">{p.price_label}</span></span>
                  {p.stock.level_label && <Badge tone={p.stock.level === 'out' ? 'danger' : 'warn'}>{p.stock.level_label}</Badge>}
                  <span className="text-sm tabular-nums text-muted">{p.stock.quantity} un.</span>
                </button>
              </li>
            ))}
            {list.data && list.data.data.length === 0 && (
              <li className="flex items-center gap-2 p-4 text-sm text-muted"><PackageOpen className="size-4" aria-hidden /> {q ? 'Nada encontrado.' : 'Nenhum produto ativo cadastrado.'}</li>
            )}
          </ul>
        </div>
      )}
      <BarcodeScanner open={scanning} onClose={() => setScanning(false)} title="Ler código do produto"
        onDetected={(code) => { setScanning(false); setSearch(code); lookup.mutate(code) }} />
    </Modal>
  )
}
