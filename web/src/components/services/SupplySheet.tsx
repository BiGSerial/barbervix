import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Search, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../../api/client'
import type { ProductList, Service, ServiceSupplies } from '../../api/types'
import { Sheet } from '../overlay'
import { Badge, Button, ErrorAlert, Loading, SelectField, TextField } from '../ui'
import { useDebounced } from '../../lib/hooks'

type Row = { product_id: string; product_name: string; mode: 'quantity' | 'yield'; quantity: string; yield_count: string }

/**
 * Ficha técnica do serviço (1.16): kit de insumos por atendimento, com quantidade quebrada ou
 * rendimento. Custo, margem e avisos vêm prontos do servidor; a tela só edita a lista.
 */
export function SupplySheet({ orgId, service, onClose }: { orgId: string; service: Service; onClose: () => void }) {
  const key = ['service-supplies', orgId, service.id]
  const query = useQuery({ queryKey: key, queryFn: () => api.get<{ data: ServiceSupplies }>(`/organizations/${orgId}/services/${service.id}/supplies`) })
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={`Ficha técnica · ${service.name}`}
      description="O que se gasta em cada atendimento. Use número quebrado (0,5 lâmina) ou quanto 1 unidade rende.">
      {query.isPending ? <Loading /> : query.error ? <ErrorAlert error={query.error} /> : (
        <SupplyEditor key={query.dataUpdatedAt} orgId={orgId} service={service} supplies={query.data.data} queryKey={key} onClose={onClose} />
      )}
    </Sheet>
  )
}

function SupplyEditor({ orgId, service, supplies, queryKey, onClose }: {
  orgId: string; service: Service; supplies: ServiceSupplies; queryKey: unknown[]; onClose: () => void
}) {
  const client = useQueryClient()
  const canEdit = supplies.allowed_actions.includes('update')
  const [rows, setRows] = useState<Row[]>(() => supplies.items.map((i) => ({
    product_id: i.product_id, product_name: i.product_name, mode: i.mode, quantity: i.quantity ?? '', yield_count: i.yield_count ? String(i.yield_count) : '',
  })))
  const [q, setQ] = useState('')
  const term = useDebounced(q.trim())
  const found = useQuery({
    queryKey: ['supply-products', orgId, term], enabled: canEdit && term.length >= 2,
    queryFn: () => api.get<ProductList>(`/organizations/${orgId}/products?${new URLSearchParams({ q: term, status: 'active' })}`),
  })
  const save = useMutation({
    // A vírgula da digitação vira ponto; a conversão para milésimos e a validação são do servidor.
    mutationFn: () => api.put<{ data: ServiceSupplies }>(`/organizations/${orgId}/services/${service.id}/supplies`, {
      items: rows.map((r) => r.mode === 'quantity'
        ? { product_id: r.product_id, mode: r.mode, quantity: r.quantity.replace(',', '.') }
        : { product_id: r.product_id, mode: r.mode, yield_count: Number(r.yield_count) || 0 }),
    }),
    onSuccess: (res) => { client.setQueryData(queryKey, res); toast.success('Ficha técnica salva.') },
  })
  const fields = save.error instanceof ApiError ? save.error.fields : {}
  const set = (i: number, patch: Partial<Row>) => setRows((list) => list.map((r, j) => (j === i ? { ...r, ...patch } : r)))
  const used = new Set(rows.map((r) => r.product_id))

  return (
    <div className="flex flex-col gap-5">
      {supplies.with_cost && (
        <section className="flex flex-col gap-2 rounded-2xl bg-surface-2 p-4" aria-label="Custo e margem">
          <div className="flex items-baseline justify-between gap-2">
            <span className="text-sm text-muted">Custo do material por atendimento</span>
            <span className="font-display text-xl font-semibold tabular-nums text-ink">{supplies.total_label}</span>
          </div>
          {supplies.items.length > 0 && (
            <ul className="flex flex-col gap-1 text-sm">
              {supplies.items.map((i) => (
                <li key={i.product_id} className="flex justify-between gap-2">
                  <span className="text-muted">{i.product_name} · {i.usage_label}{i.product_cost_label ? ` (unidade ${i.product_cost_label})` : ''}</span>
                  <span className="shrink-0 whitespace-nowrap tabular-nums text-ink">{i.cost_label}</span>
                </li>
              ))}
            </ul>
          )}
          {supplies.margins.length > 0 && (
            <ul className="mt-1 flex flex-col gap-1 border-t border-line pt-2 text-sm">
              {supplies.margins.map((m) => (
                <li key={m.unit_id} className="flex justify-between gap-2">
                  <span className="text-muted">{m.unit_name}: preço {m.price_label}</span>
                  <span className="shrink-0 whitespace-nowrap font-semibold tabular-nums text-ink">margem {m.margin_label}{m.margin_percent_label ? ` (${m.margin_percent_label})` : ''}</span>
                </li>
              ))}
            </ul>
          )}
          <p className="text-xs text-muted">Margem antes da comissão. Valores da última ficha salva.</p>
        </section>
      )}
      {supplies.warnings.map((w) => <Badge key={w} tone="warn">{w}</Badge>)}
      <ErrorAlert error={save.error && Object.keys(fields).length === 0 ? save.error : null} />

      {rows.length === 0 && <p className="text-sm text-muted">Nenhum insumo na ficha ainda.</p>}
      <ul className="flex flex-col gap-3">
        {rows.map((r, i) => (
          <li key={r.product_id} className="flex flex-col gap-2 rounded-2xl border border-line p-3">
            <div className="flex items-center gap-2">
              <span className="flex-1 font-medium text-ink">{r.product_name}</span>
              {canEdit && <Button variant="ghost" size="icon" aria-label={`Tirar ${r.product_name}`} onClick={() => setRows((l) => l.filter((_, j) => j !== i))}><Trash2 className="size-4" /></Button>}
            </div>
            <div className="grid grid-cols-2 gap-2">
              <SelectField label="Como medir" disabled={!canEdit} value={r.mode} onChange={(e) => set(i, { mode: e.target.value as Row['mode'] })}>
                <option value="quantity">Por atendimento</option>
                <option value="yield">Rendimento</option>
              </SelectField>
              {r.mode === 'quantity'
                ? <TextField label="Quantidade (da unidade)" inputMode="decimal" placeholder="Ex.: 0,5" disabled={!canEdit} value={r.quantity}
                    onChange={(e) => set(i, { quantity: e.target.value.replace(/[^\d,.]/g, '') })} error={fields[`items.${i}.quantity`]} />
                : <TextField label="1 unidade rende (atendimentos)" inputMode="numeric" placeholder="Ex.: 40" disabled={!canEdit} value={r.yield_count}
                    onChange={(e) => set(i, { yield_count: e.target.value.replace(/\D/g, '') })} error={fields[`items.${i}.yield_count`]} />}
            </div>
            {fields[`items.${i}.product_id`] && <p className="text-sm text-danger">{fields[`items.${i}.product_id`].join(' ')}</p>}
          </li>
        ))}
      </ul>

      {canEdit && (
        <section className="flex flex-col gap-2">
          <div className="relative">
            <Search className="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted" aria-hidden />
            <input type="search" aria-label="Buscar produto para a ficha" placeholder="Adicionar insumo: buscar produto" value={q} onChange={(e) => setQ(e.target.value)}
              className="min-h-[var(--control-h)] w-full rounded-xl border border-line bg-surface pl-10 pr-3 text-ink placeholder:text-muted" />
          </div>
          {term.length >= 2 && (found.data?.data ?? []).filter((p) => !used.has(p.id)).slice(0, 8).map((p) => (
            <button key={p.id} type="button" className="flex items-center gap-2 rounded-xl p-2 text-left hover:bg-surface-2"
              onClick={() => { setRows((l) => [...l, { product_id: p.id, product_name: p.name, mode: 'quantity', quantity: '1', yield_count: '' }]); setQ('') }}>
              <Plus className="size-4 text-muted" aria-hidden />
              <span className="flex-1 text-ink">{p.name}</span>
              <span className="text-sm text-muted">{p.usage_label}{p.cost_label ? ` · ${p.cost_label}` : ''}</span>
            </button>
          ))}
          {term.length >= 2 && found.data && found.data.data.length === 0 && <p className="text-sm text-muted">Nenhum produto. Cadastre em Produtos com o uso "Insumo".</p>}
        </section>
      )}

      <div className="flex justify-end gap-2">
        <Button variant="secondary" onClick={onClose}>Fechar</Button>
        {canEdit && <Button loading={save.isPending} onClick={() => save.mutate()}>Salvar ficha</Button>}
      </div>
    </div>
  )
}
