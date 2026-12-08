import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowDownToLine, ClipboardCheck, PackageMinus, PackageOpen, Pencil, Plus, ScanBarcode, Search, CupSoda } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../api/client'
import type { ProductDetail, ProductList, ProductRow } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { TeamConsumptionSheet } from '../components/commission/StaffAccount'
import { MoneyField } from '../components/forms'
import { Modal, Sheet } from '../components/overlay'
import { BarcodeScanner } from '../components/products/BarcodeScanner'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, Loading, PageHeader, Segmented, SelectField, Switch, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { errorMessage } from '../lib/errors'
import { useDebounced, useDocumentTitle } from '../lib/hooks'

/**
 * Produtos e estoque (1.10). Busca, saldo, situação e permissões vêm do servidor; a câmera e o
 * leitor só entregam o texto do código, e o servidor decide a que produto ele pertence.
 */
type Filter = 'active' | 'low' | 'inactive'
type Editing = { id: string } | { barcode: string | null } | null

export function ProductsPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  useDocumentTitle('Produtos')
  const [unitId, setUnitId] = useState<string | undefined>()
  const [filter, setFilter] = useState<Filter>('active')
  const [search, setSearch] = useState('')
  const q = useDebounced(search.trim(), 250)
  const [openId, setOpenId] = useState<string | null>(null)
  const [editing, setEditing] = useState<Editing>(null)
  const [scanning, setScanning] = useState(false)
  const [notFound, setNotFound] = useState<string | null>(null)
  const [team, setTeam] = useState(false)

  const params = new URLSearchParams({ status: filter === 'inactive' ? 'inactive' : 'active', ...(filter === 'low' ? { low: '1' } : {}), ...(q ? { q } : {}), ...(unitId ? { unit_id: unitId } : {}) })
  const list = useQuery({ queryKey: ['products', org.id, params.toString()], queryFn: () => api.get<ProductList>(`/organizations/${org.id}/products?${params}`), placeholderData: (p) => p })
  const meta = list.data?.meta
  const canCreate = meta?.allowed_actions.includes('create') ?? false
  const refresh = () => void client.invalidateQueries({ queryKey: ['products', org.id] })

  // Código lido (câmera, leitor ou Enter na busca): o servidor diz se é de algum produto.
  const lookup = useMutation({
    mutationFn: (code: string) => api.get<ProductList>(`/organizations/${org.id}/products?${new URLSearchParams({ code, status: 'all', ...(unitId ? { unit_id: unitId } : {}) })}`),
    onSuccess: (res, code) => {
      if (res.meta.exact_id) {
        setNotFound(null)
        setOpenId(res.meta.exact_id)
      } else setNotFound(code)
    },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const onSubmit = (e: FormEvent) => {
    e.preventDefault()
    const text = search.trim()
    if (!text) return
    const rows = list.data?.data ?? []
    if (rows.length === 1 && q === text) setOpenId(rows[0].id)
    else lookup.mutate(text)
  }

  return (
    <>
      <PageHeader title="Produtos" description="O que a barbearia vende, com estoque por unidade."
        action={<div className="flex gap-2">
          {meta?.allowed_actions.includes('staff_consumption') && <Button variant="secondary" icon={<CupSoda className="size-4" aria-hidden />} onClick={() => setTeam(true)}>Consumo da equipe</Button>}
          {canCreate && <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing({ barcode: null })}>Novo produto</Button>}
        </div>} />

      <div className="mb-4 flex flex-col gap-3 lg:flex-row lg:items-end">
        <form onSubmit={onSubmit} className="flex flex-1 gap-2" role="search">
          <div className="relative flex-1">
            <Search className="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted" aria-hidden />
            <input type="search" aria-label="Buscar por nome ou código" placeholder="Nome ou código (pode bipar aqui)" autoComplete="off"
              value={search} onChange={(e) => { setSearch(e.target.value); setNotFound(null) }}
              className="min-h-[var(--control-h)] w-full rounded-xl border border-line bg-surface pl-10 pr-3 text-ink placeholder:text-muted" />
          </div>
          <Button type="button" variant="secondary" icon={<ScanBarcode className="size-5" aria-hidden />} onClick={() => setScanning(true)}>
            <span className="hidden sm:inline">Ler código</span><span className="sm:hidden">Ler</span>
          </Button>
        </form>
        <Segmented label="Mostrar" value={filter} onChange={setFilter}
          options={[{ value: 'active', label: 'Ativos' }, { value: 'low', label: 'Estoque baixo' }, { value: 'inactive', label: 'Inativos' }]} />
        {meta && meta.units.length > 1 && (
          <SelectField label="Unidade" value={meta.unit.id} onChange={(e) => setUnitId(e.target.value)}>
            {meta.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </SelectField>
        )}
      </div>

      {notFound && (
        <div role="status" className="mb-4 flex flex-wrap items-center gap-3 rounded-2xl border border-dashed border-line p-4">
          <p className="flex-1 text-sm text-ink">Nenhum produto com o código <span className="font-mono font-semibold">{notFound}</span>.</p>
          {canCreate && <Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => { setEditing({ barcode: notFound }); setNotFound(null) }}>Cadastrar com este código</Button>}
        </div>
      )}

      {list.isPending ? <ListSkeleton /> : list.error ? <ErrorAlert error={list.error} /> : list.data.data.length === 0 ? (
        <EmptyState icon={<PackageOpen className="size-6" aria-hidden />}
          title={q ? 'Nada encontrado' : filter === 'low' ? 'Nenhum produto com estoque baixo' : filter === 'inactive' ? 'Nenhum produto inativo' : 'Cadastre os produtos que você vende'}
          description={q ? 'Confira o nome ou leia o código de novo.' : filter === 'active' ? 'Pomada, óleo, shampoo… com o código de barras, para vender bipando na comanda.' : undefined}
          action={canCreate && filter === 'active' && !q && <Button onClick={() => setEditing({ barcode: null })}>Cadastrar o primeiro</Button>} />
      ) : (
        <Card><ul className="divide-y divide-line">
          {list.data.data.map((p) => <ProductLine key={p.id} product={p} onOpen={() => setOpenId(p.id)} />)}
        </ul></Card>
      )}

      <BarcodeScanner open={scanning} onClose={() => setScanning(false)}
        onDetected={(code) => { setScanning(false); setSearch(code); lookup.mutate(code) }} />
      {openId && meta && (
        <ProductSheet orgId={org.id} productId={openId} unitId={meta.unit.id} onClose={() => setOpenId(null)}
          onEdit={() => setEditing({ id: openId })} onChanged={refresh} />
      )}
      {editing && (
        <ProductForm orgId={org.id} editing={editing} onClose={() => setEditing(null)}
          onOpenOther={(id) => { setEditing(null); setOpenId(id) }}
          onSaved={(p, created) => {
            setEditing(null)
            refresh()
            void client.invalidateQueries({ queryKey: ['product', org.id, p.id] })
            toast.success(created ? 'Produto cadastrado. Dê entrada no estoque para vender.' : 'Alterações salvas.')
            if (created) setOpenId(p.id)
          }} />
      )}
      {team && meta && <TeamConsumptionSheet orgId={org.id} unit={meta.unit} onClose={() => setTeam(false)} />}
    </>
  )
}

function StockBadge({ stock }: { stock: ProductRow['stock'] }) {
  return stock.level_label ? <Badge tone={stock.level === 'out' ? 'danger' : 'warn'}>{stock.level_label}</Badge> : null
}

function ProductLine({ product: p, onOpen }: { product: ProductRow; onOpen: () => void }) {
  return (
    <li>
      <button type="button" onClick={onOpen} className={cx('flex w-full items-center gap-3 p-3 text-left hover:bg-surface-2 sm:px-4', p.status === 'inactive' && 'opacity-60')}>
        <div className="min-w-0 flex-1">
          <p className="truncate font-medium text-ink">{p.name}</p>
          <p className="truncate text-sm text-muted">{p.barcode ? <span className="font-mono">{p.barcode}</span> : 'Sem código'} · {p.price_label ?? p.usage_label}</p>
        </div>
        <StockBadge stock={p.stock} />
        <span className="min-w-12 text-right"><span className="block text-lg font-semibold tabular-nums text-ink">{p.stock.quantity}</span><span className="text-xs text-muted">em estoque</span></span>
      </button>
    </li>
  )
}

function ProductSheet({ orgId, productId, unitId, onClose, onEdit, onChanged }: {
  orgId: string; productId: string; unitId: string; onClose: () => void; onEdit: () => void; onChanged: () => void
}) {
  const client = useQueryClient()
  const key = ['product', orgId, productId, unitId]
  const query = useQuery({ queryKey: key, queryFn: () => api.get<{ data: ProductDetail }>(`/organizations/${orgId}/products/${productId}?unit_id=${unitId}`) })
  const p = query.data?.data
  const [stock, setStock] = useState<null | 'entry' | 'count' | 'loss'>(null)
  const [minimum, setMinimum] = useState<string | null>(null)
  const canStock = p?.allowed_actions.includes('stock') ?? false
  const saveMin = useMutation({
    mutationFn: (value: number) => api.put<{ data: ProductDetail }>(`/organizations/${orgId}/products/${productId}/minimum`, { unit_id: unitId, min_quantity: value }),
    onSuccess: (res) => { client.setQueryData(key, res); setMinimum(null); onChanged(); toast.success('Estoque mínimo salvo.') },
    onError: (e) => toast.error(errorMessage(e)),
  })

  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={p?.name ?? 'Produto'}
      description={p ? `${p.barcode ? `Código ${p.barcode}` : 'Sem código'} · ${p.price_label ?? p.usage_label}${p.status === 'inactive' ? ' · inativo' : ''}` : undefined}
      footer={p?.allowed_actions.includes('edit') && <Button variant="secondary" icon={<Pencil className="size-4" aria-hidden />} onClick={onEdit}>Editar produto</Button>}>
      {query.isPending ? <Loading /> : query.error ? <ErrorAlert error={query.error} /> : p && (
        <div className="flex flex-col gap-5">
          <section className="rounded-2xl border border-line p-4">
            <div className="flex items-start justify-between gap-3">
              <div>
                <p className="text-sm text-muted">Em estoque · {p.unit.name}</p>
                <p className="text-4xl font-bold tabular-nums text-ink">{p.stock.quantity}</p>
              </div>
              <StockBadge stock={p.stock} />
            </div>
            {canStock && (
              <div className="mt-4 grid grid-cols-3 gap-2">
                <Button size="sm" icon={<ArrowDownToLine className="size-4" aria-hidden />} onClick={() => setStock('entry')}>Entrada</Button>
                <Button size="sm" variant="secondary" icon={<ClipboardCheck className="size-4" aria-hidden />} onClick={() => setStock('count')}>Contagem</Button>
                <Button size="sm" variant="secondary" icon={<PackageMinus className="size-4" aria-hidden />} onClick={() => setStock('loss')}>Perda</Button>
              </div>
            )}
            <div className="mt-4 flex items-end gap-2 border-t border-line pt-3">
              {minimum === null ? (
                <>
                  <p className="flex-1 text-sm text-muted">Estoque mínimo: <span className="font-semibold text-ink">{p.stock.min > 0 ? p.stock.min : 'não definido'}</span></p>
                  {canStock && <Button size="sm" variant="ghost" onClick={() => setMinimum(String(p.stock.min))}>Alterar</Button>}
                </>
              ) : (
                <form className="flex flex-1 items-end gap-2" onSubmit={(e) => { e.preventDefault(); saveMin.mutate(Number(minimum || 0)) }}>
                  <TextField className="flex-1" label="Estoque mínimo" inputMode="numeric" value={minimum} autoFocus
                    onChange={(e) => setMinimum(e.target.value.replace(/\D/g, '').slice(0, 4))} />
                  <Button type="button" variant="secondary" onClick={() => setMinimum(null)}>Voltar</Button>
                  <Button type="submit" loading={saveMin.isPending}>Salvar</Button>
                </form>
              )}
            </div>
          </section>

          {p.units.length > 1 && (
            <section>
              <h3 className="mb-2 font-semibold text-ink">Outras unidades</h3>
              <ul className="divide-y divide-line rounded-2xl border border-line text-sm">
                {p.units.filter((u) => u.id !== p.unit.id).map((u) => (
                  <li key={u.id} className="flex items-center gap-2 p-3"><span className="flex-1 text-ink">{u.name}</span>{u.level_label && <Badge tone="warn">{u.level_label}</Badge>}<span className="font-semibold tabular-nums">{u.quantity}</span></li>
                ))}
              </ul>
            </section>
          )}

          {p.cost_label !== undefined && (
            <dl className="grid grid-cols-2 gap-2 rounded-2xl bg-surface-2 p-3 text-sm">
              <div><dt className="text-xs text-muted">Uso</dt><dd className="font-semibold text-ink">{p.usage_label}</dd></div>
              <div><dt className="text-xs text-muted">Preço de venda</dt><dd className="font-semibold tabular-nums text-ink">{p.price_label ?? 'Não é vendido'}</dd></div>
              <div><dt className="text-xs text-muted">Custo (só gerência)</dt><dd className="font-semibold tabular-nums text-ink">{p.cost_label ?? '—'}</dd></div>
              <div><dt className="text-xs text-muted">Preço para a equipe</dt><dd className="font-semibold tabular-nums text-ink">{!p.for_sale ? '—' : p.has_staff_price ? p.staff_price_label : 'Igual ao de venda'}</dd></div>
            </dl>
          )}

          <section>
            <h3 className="mb-2 font-semibold text-ink">Movimentações</h3>
            {p.movements.length === 0 ? <p className="rounded-xl border border-dashed border-line p-4 text-sm text-muted">Nenhuma movimentação nesta unidade.</p> : (
              <ul className="divide-y divide-line rounded-2xl border border-line text-sm">
                {p.movements.map((m) => (
                  <li key={m.id} className="flex items-start gap-3 p-3">
                    <div className="min-w-0 flex-1">
                      <p className="text-ink">{m.kind_label}{m.tab_label ? ` · comanda ${m.tab_label}` : ''}{m.cost_label ? ` · custo ${m.cost_label}` : ''}</p>
                      <p className="text-muted">{m.time}{m.by ? ` · ${m.by}` : ''}{m.reason ? ` · ${m.reason}` : ''}</p>
                    </div>
                    <div className="text-right">
                      <p className={cx('font-semibold tabular-nums', m.quantity < 0 ? 'text-danger' : 'text-success')}>{m.quantity_label}</p>
                      <p className="text-xs text-muted">saldo {m.balance_after}</p>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </div>
      )}
      {p && stock && (
        <StockDialog orgId={orgId} product={p} kind={stock} onClose={() => setStock(null)}
          onDone={(res) => { client.setQueryData(key, res); setStock(null); onChanged() }} />
      )}
    </Sheet>
  )
}

const STOCK_TEXT = {
  entry: { title: 'Entrada no estoque', description: 'Mercadoria recebida. Soma ao saldo.', quantity: 'Quantidade recebida', done: 'Entrada registrada.' },
  count: { title: 'Contagem', description: 'Informe quanto há na prateleira. O sistema lança a diferença.', quantity: 'Saldo contado', done: 'Saldo ajustado.' },
  loss: { title: 'Perda ou uso interno', description: 'Avaria, vencido ou usado no atendimento. Sai do saldo.', quantity: 'Quantidade', done: 'Baixa registrada.' },
} as const

function StockDialog({ orgId, product, kind, onClose, onDone }: {
  orgId: string; product: ProductDetail; kind: 'entry' | 'count' | 'loss'; onClose: () => void; onDone: (res: { data: ProductDetail }) => void
}) {
  const text = STOCK_TEXT[kind]
  const [quantity, setQuantity] = useState(kind === 'count' ? String(product.stock.quantity) : '')
  const [cost, setCost] = useState<number | null>(product.cost_cents ?? null)
  const [reason, setReason] = useState('')
  const save = useMutation({
    mutationFn: () => api.post<{ data: ProductDetail }>(`/organizations/${orgId}/products/${product.id}/stock`, {
      unit_id: product.unit.id, kind, quantity: Number(quantity || 0), reason: reason.trim() || null,
      ...(kind === 'entry' && product.cost_label !== undefined ? { unit_cost_cents: cost } : {}),
    }),
    onSuccess: (res) => { toast.success(text.done); onDone(res) },
  })
  const fields = save.error instanceof ApiError ? save.error.fields : {}
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={text.title} description={`${product.name} · saldo atual ${product.stock.quantity}. ${text.description}`}>
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        {save.error instanceof ApiError && Object.keys(fields).length === 0 && <ErrorAlert error={save.error} />}
        <TextField label={text.quantity} inputMode="numeric" autoFocus value={quantity} error={fields.quantity}
          onChange={(e) => setQuantity(e.target.value.replace(/\D/g, '').slice(0, 5))} />
        {kind === 'entry' && product.cost_label !== undefined && <MoneyField label="Custo unitário (opcional)" cents={cost} onChange={setCost} error={fields.unit_cost_cents} />}
        <TextField label={kind === 'entry' ? 'Observação (opcional)' : 'Motivo'} maxLength={200} value={reason} error={fields.reason}
          placeholder={kind === 'entry' ? 'Ex.: nota 1234 do fornecedor' : kind === 'count' ? 'Ex.: inventário do mês' : 'Ex.: frasco quebrado'}
          onChange={(e) => setReason(e.target.value)} hint="Fica no histórico." />
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Cancelar</Button>
          <Button type="submit" loading={save.isPending} disabled={quantity === '' || (kind !== 'entry' && reason.trim().length < 3)}>Registrar</Button>
        </div>
      </form>
    </Modal>
  )
}

function ProductForm({ orgId, editing, onClose, onSaved, onOpenOther }: {
  orgId: string; editing: Exclude<Editing, null>; onClose: () => void; onSaved: (p: ProductRow, created: boolean) => void; onOpenOther: (id: string) => void
}) {
  const id = 'id' in editing ? editing.id : null
  const current = useQuery({ queryKey: ['product-edit', orgId, id], enabled: id !== null, queryFn: () => api.get<{ data: ProductDetail }>(`/organizations/${orgId}/products/${id}`) })
  if (id !== null && !current.data) {
    return <Sheet open onOpenChange={(o) => !o && onClose()} title="Editar produto">{current.error ? <ErrorAlert error={current.error} /> : <Loading />}</Sheet>
  }
  return <ProductFormBody orgId={orgId} product={current.data?.data ?? null} initialBarcode={'barcode' in editing ? editing.barcode : null}
    onClose={onClose} onSaved={onSaved} onOpenOther={onOpenOther} />
}

function ProductFormBody({ orgId, product, initialBarcode, onClose, onSaved, onOpenOther }: {
  orgId: string; product: ProductDetail | null; initialBarcode: string | null; onClose: () => void
  onSaved: (p: ProductRow, created: boolean) => void; onOpenOther: (id: string) => void
}) {
  const [name, setName] = useState(product?.name ?? '')
  const [barcode, setBarcode] = useState(product?.barcode ?? initialBarcode ?? '')
  const [price, setPrice] = useState<number | null>(product?.price_cents ?? null)
  const [cost, setCost] = useState<number | null>(product?.cost_cents ?? null)
  const [staffPrice, setStaffPrice] = useState<number | null>(product?.staff_price_cents ?? null)
  const [usage, setUsage] = useState<ProductRow['usage']>(product?.usage ?? 'sale')
  const [active, setActive] = useState(product ? product.status === 'active' : true)
  const [scanning, setScanning] = useState(false)
  const save = useMutation({
    mutationFn: () => {
      const supply = usage === 'supply'
      const body = { name, barcode: barcode.trim() || null, usage, price_cents: supply ? null : price, cost_cents: cost, staff_price_cents: supply ? null : staffPrice, status: active ? 'active' : 'inactive' }
      return product
        ? api.patch<{ data: ProductRow }>(`/organizations/${orgId}/products/${product.id}`, body)
        : api.post<{ data: ProductRow }>(`/organizations/${orgId}/products`, body)
    },
    onSuccess: (res) => onSaved(res.data, product === null),
  })
  const error = save.error instanceof ApiError ? save.error : null
  const fields = error?.fields ?? {}
  const other = error?.code === 'barcode_taken' ? (error.details.product as { id: string; name: string } | undefined) : undefined
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={product ? `Editar ${product.name}` : 'Novo produto'}
      description="O preço vale para novas vendas; o que já foi lançado na comanda não muda."
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button loading={save.isPending} onClick={() => save.mutate()}>{product ? 'Salvar' : 'Cadastrar'}</Button></>}>
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        {error && Object.keys(fields).length === 0 && <ErrorAlert error={error} />}
        <TextField label="Nome" maxLength={80} autoFocus value={name} onChange={(e) => setName(e.target.value)} error={fields.name} placeholder="Ex.: Pomada matte 120 g" />
        <div className="flex items-end gap-2">
          <TextField className="flex-1" label="Código de barras ou QR (opcional)" maxLength={64} autoComplete="off" value={barcode}
            onChange={(e) => setBarcode(e.target.value)} error={fields.barcode} />
          <Button type="button" variant="secondary" size="icon" aria-label="Ler código com a câmera" onClick={() => setScanning(true)}><ScanBarcode className="size-5" aria-hidden /></Button>
        </div>
        {other && <Button type="button" size="sm" variant="ghost" className="self-start" onClick={() => onOpenOther(other.id)}>Abrir {other.name}</Button>}
        <SelectField label="Uso" value={usage} onChange={(e) => setUsage(e.target.value as ProductRow['usage'])} error={fields.usage}
          hint={usage === 'supply' ? 'Insumo é gasto nos serviços (lâmina, creme, gel): não é vendido nem consumido pela equipe.' : 'Produtos à venda também podem entrar na ficha técnica dos serviços.'}>
          <option value="sale">Venda</option>
          <option value="supply">Insumo (uso nos serviços)</option>
          <option value="both">Venda e insumo</option>
        </SelectField>
        {usage === 'supply'
          ? <MoneyField label="Custo" cents={cost} onChange={setCost} error={fields.cost_cents} hint="Custo de uma unidade (ex.: uma lâmina, um pote). Só a gerência vê." />
          : (
            <>
              <div className="grid grid-cols-2 gap-3">
                <MoneyField label="Preço de venda" cents={price} onChange={setPrice} error={fields.price_cents} />
                <MoneyField label="Custo (opcional)" cents={cost} onChange={setCost} error={fields.cost_cents} hint="Só a gerência vê." />
              </div>
              <MoneyField label="Preço para a equipe (opcional)" cents={staffPrice} onChange={setStaffPrice} error={fields.staff_price_cents}
                hint="Quanto o profissional paga quando consome. Vazio: o mesmo preço de venda. Zero: sem custo para a equipe." />
            </>
          )}
        {product && <Switch label="Ativo" description="Inativo não aparece para venda; o estoque e o histórico continuam." checked={active} onChange={setActive} />}
        <button type="submit" hidden />
      </form>
      <BarcodeScanner open={scanning} onClose={() => setScanning(false)} title="Ler código do produto"
        onDetected={(code) => { setScanning(false); setBarcode(code) }} />
    </Sheet>
  )
}
