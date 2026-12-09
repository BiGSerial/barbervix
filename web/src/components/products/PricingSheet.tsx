import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../../api/client'
import type { PricingPolicy, RepricePreview } from '../../api/types'
import { errorMessage } from '../../lib/errors'
import { Sheet } from '../overlay'
import { Badge, Button, ErrorAlert, Loading, Segmented, SelectField, TextField } from '../ui'

/**
 * Regras de preço da barbearia e reajuste em lote (1.20). Todos os números são calculados no servidor; a
 * aplicação confere a prévia e recalcula (R13).
 */
export function PricingSheet({ orgId, onClose, onApplied }: { orgId: string; onClose: () => void; onApplied: () => void }) {
  const client = useQueryClient()
  const key = ['pricing', orgId]
  const policy = useQuery({ queryKey: key, queryFn: () => api.get<{ data: PricingPolicy }>(`/organizations/${orgId}/products/pricing`).then((r) => r.data) })
  const save = useMutation({
    mutationFn: (changes: Partial<PricingPolicy>) => api.patch<{ data: PricingPolicy }>(`/organizations/${orgId}/products/pricing`, changes),
    onSuccess: (res) => { client.setQueryData(key, res.data); onApplied(); toast.success('Regras salvas.') },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const p = policy.data
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title="Preços e margem" description="Regras de preço da barbearia e reajuste de muitos produtos de uma vez.">
      {policy.isPending ? <Loading /> : policy.error ? <ErrorAlert error={policy.error} /> : p && (
        <div className="flex flex-col gap-6">
          <section className="flex flex-col gap-4">
            <h3 className="font-semibold text-ink">Regras</h3>
            <PercentField key={`m${p.default_markup_percent}`} label="Margem padrão sobre o custo (%)" value={p.default_markup_percent}
              hint={`Usada nos produtos "pela margem" sem margem própria. ${p.example}.`} onSave={(v) => save.mutate({ default_markup_percent: v })} />
            <SelectField label="Arredondar o preço calculado para cima" value={p.rounding} onChange={(e) => save.mutate({ rounding: e.target.value })}
              hint="Sempre para cima, para o preço não ficar abaixo da margem.">
              {p.options.rounding.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
            </SelectField>
            <SelectField label="Preço para a equipe" value={p.staff_rule} onChange={(e) => save.mutate({ staff_rule: e.target.value as PricingPolicy['staff_rule'] })}
              hint="Quanto o profissional paga quando consome um produto. O valor fixo no produto vale mais que a regra. Nunca passa do preço de venda.">
              {p.options.staff_rule.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
            </SelectField>
            {p.staff_rule === 'cost_plus' && (
              <PercentField key={`s${p.staff_markup_percent}`} label="Margem mínima para a equipe (%)" value={p.staff_markup_percent}
                hint="Sobre o custo do produto." onSave={(v) => save.mutate({ staff_markup_percent: v })} />
            )}
            <p className="text-sm text-muted">Mudar as regras não reajusta os preços sozinho. Para isso, use o reajuste abaixo.</p>
          </section>
          <Reprice orgId={orgId} rounding={p.rounding} options={p.options.rounding} onApplied={onApplied} />
        </div>
      )}
    </Sheet>
  )
}

function PercentField({ label, value, hint, onSave }: { label: string; value: number; hint: string; onSave: (v: number) => void }) {
  const [text, setText] = useState(String(value))
  return (
    <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); onSave(Number(text || 0)) }}>
      <TextField className="flex-1" label={label} inputMode="numeric" value={text} hint={hint} onChange={(e) => setText(e.target.value.replace(/\D/g, '').slice(0, 4))} />
      {text !== String(value) && <Button type="submit" variant="secondary">Salvar</Button>}
    </form>
  )
}

type Rule = { scope: 'all' | 'markup' | 'fixed'; mode: 'markup' | 'percent'; markup: 'own' | 'default'; percent: string; rounding: string }

function Reprice({ orgId, rounding, options, onApplied }: { orgId: string; rounding: string; options: { value: string; label: string }[]; onApplied: () => void }) {
  const [rule, setRule] = useState<Rule>({ scope: 'all', mode: 'percent', markup: 'own', percent: '10', rounding })
  const [sign, setSign] = useState<'up' | 'down'>('up')
  const body = { scope: rule.scope, mode: rule.mode, rounding: rule.rounding, ...(rule.mode === 'percent' ? { percent: (sign === 'down' ? -1 : 1) * Number(rule.percent || 0) } : { markup: rule.markup }) }
  const preview = useMutation({ mutationFn: () => api.post<{ data: RepricePreview }>(`/organizations/${orgId}/products/reprice/preview`, body).then((r) => r.data) })
  const apply = useMutation({
    mutationFn: () => api.post<{ data: { message: string } }>(`/organizations/${orgId}/products/reprice`, { ...body, preview_id: preview.data!.preview_id }),
    onSuccess: (res) => { toast.success(res.data.message); preview.reset(); onApplied() },
    onError: (e) => { toast.error(errorMessage(e)); if (e instanceof ApiError && e.code === 'preview_outdated') preview.mutate() },
  })
  const change = (c: Partial<Rule>) => { setRule((r) => ({ ...r, ...c })); preview.reset() }
  const data = preview.data
  return (
    <section className="flex flex-col gap-4 border-t border-line pt-5">
      <h3 className="font-semibold text-ink">Reajuste em lote</h3>
      <SelectField label="Quais produtos" value={rule.scope} onChange={(e) => change({ scope: e.target.value as Rule['scope'] })}>
        <option value="all">Todos os ativos à venda</option>
        <option value="fixed">Só os de preço digitado</option>
        <option value="markup">Só os "pela margem"</option>
      </SelectField>
      <Segmented label="Como reajustar" value={rule.mode} onChange={(mode) => change({ mode })}
        options={[{ value: 'percent', label: 'Percentual no preço' }, { value: 'markup', label: 'Pela margem sobre o custo' }]} />
      {rule.mode === 'percent' ? (
        <div className="flex items-end gap-2">
          <Segmented label="Sentido" value={sign} onChange={(v) => { setSign(v); preview.reset() }} options={[{ value: 'up', label: 'Aumentar' }, { value: 'down', label: 'Reduzir' }]} />
          <TextField className="w-28" label="%" inputMode="numeric" value={rule.percent} onChange={(e) => change({ percent: e.target.value.replace(/\D/g, '').slice(0, 3) })} />
        </div>
      ) : (
        <SelectField label="Margem" value={rule.markup} onChange={(e) => change({ markup: e.target.value as Rule['markup'] })}>
          <option value="own">A de cada produto (ou a padrão, se não tiver)</option>
          <option value="default">A margem padrão para todos</option>
        </SelectField>
      )}
      <SelectField label="Arredondar para cima" value={rule.rounding} onChange={(e) => change({ rounding: e.target.value })}>
        {options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
      </SelectField>
      {preview.error && <ErrorAlert error={preview.error} />}
      {!data ? (
        <Button variant="secondary" loading={preview.isPending} onClick={() => preview.mutate()}>Ver prévia</Button>
      ) : (
        <div className="flex flex-col gap-3">
          <p className="text-sm text-ink"><strong>{data.summary}</strong> <span className="text-muted">{data.rule_label}.</span></p>
          {data.items.length > 0 && (
            <ul className="max-h-80 divide-y divide-line overflow-y-auto rounded-2xl border border-line text-sm">
              {data.items.map((i) => (
                <li key={i.id} className="flex items-center gap-3 p-3">
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-medium text-ink">{i.name}</p>
                    <p className="text-muted">{i.cost_label ? `Custo ${i.cost_label} · margem ${i.margin.margin_label ?? '—'}` : 'Sem custo'}</p>
                  </div>
                  <div className="text-right tabular-nums">
                    <p className="text-muted line-through">{i.old_label}</p>
                    <p className="font-semibold text-ink">{i.new_label} <Badge tone={i.change_label.startsWith('-') ? 'success' : 'warn'}>{i.change_label}</Badge></p>
                  </div>
                </li>
              ))}
            </ul>
          )}
          {data.skipped.length > 0 && (
            <details className="text-sm">
              <summary className="cursor-pointer text-muted">{data.skipped.length} sem mudança</summary>
              <ul className="mt-2 flex flex-col gap-1">{data.skipped.map((s) => <li key={s.id}><span className="text-ink">{s.name}</span> <span className="text-muted">· {s.reason}</span></li>)}</ul>
            </details>
          )}
          <div className="flex justify-end gap-2">
            <Button variant="secondary" onClick={() => preview.reset()}>Mudar a regra</Button>
            {data.items.length > 0 && <Button loading={apply.isPending} onClick={() => apply.mutate()}>Aplicar a {data.items.length}</Button>}
          </div>
        </div>
      )}
    </section>
  )
}
