import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Building, Plus } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '../api/client'
import { useCurrentOrg } from '../auth/session'
import { ChipSelect } from '../components/forms'
import { Modal } from '../components/overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, SelectField, TextField } from '../components/ui'
import { fieldErrors } from '../lib/errors'

type Address = { street: string | null; number: string | null; complement: string | null; district: string | null; city: string | null; state: string | null; postal_code: string | null; city_ibge: string | null }
type Entity = {
  id: string; legal_name: string; trade_name: string | null; cnpj: string; cnpj_label: string; tax_regime: string; tax_regime_label: string
  municipal_registration: string | null; state_registration: string | null; address: Address; status: 'active' | 'inactive'
  units: { id: string; name: string }[]; allowed_actions: string[]
}
type Response = { data: Entity[]; meta: { regimes: { key: string; label: string }[]; units: { id: string; name: string; fiscal_entity_id: string | null }[]; allowed_actions: string[] } }

/** Empresas (CNPJ) do estabelecimento (1.24a): escopo do fechamento mensal, do pacote contábil e da emissão fiscal. */
export function FiscalEntitiesPage() {
  const org = useCurrentOrg()!
  const q = useQuery({ queryKey: ['fiscal-entities', org.id], queryFn: () => api.get<Response>(`/organizations/${org.id}/fiscal-entities`) })
  const [editing, setEditing] = useState<Entity | 'new' | null>(null)
  const meta = q.data?.meta
  const unlinked = meta?.units.filter((u) => !u.fiscal_entity_id) ?? []
  return (
    <div className="flex flex-col gap-6">
      <PageHeader title="Empresas (CNPJ)" description="O CNPJ de cada estabelecimento e as unidades que operam com ele. Usado no fechamento do mês, no pacote do contador e na nota fiscal."
        action={meta?.allowed_actions.includes('create') && <Button icon={<Plus className="size-4" />} onClick={() => setEditing('new')}>Nova empresa</Button>} />
      {unlinked.length > 0 && q.data && q.data.data.length > 0 && (
        <p className="rounded-xl bg-warn-soft p-3 text-sm text-ink">Unidades sem empresa: {unlinked.map((u) => u.name).join(', ')}. Elas ficam fora do fechamento por CNPJ até serem ligadas.</p>
      )}
      {q.error && <ErrorAlert error={q.error} />}
      <Card>
        {q.isPending ? <ListSkeleton /> : !q.data || q.data.data.length === 0 ? (
          <EmptyState icon={<Building className="size-6" aria-hidden />} title="Nenhuma empresa cadastrada" description="Cadastre o CNPJ da barbearia e ligue as unidades a ele." />
        ) : (
          <ul className="divide-y divide-line">
            {q.data.data.map((e) => (
              <li key={e.id}>
                <button type="button" disabled={!e.allowed_actions.includes('edit')} onClick={() => setEditing(e)} className="grid w-full grid-cols-[1fr_auto] gap-3 p-3 text-left enabled:hover:bg-surface-2 sm:px-4">
                  <span className="min-w-0">
                    <span className="block truncate font-medium text-ink">{e.trade_name || e.legal_name}</span>
                    <span className="block truncate text-xs text-muted">{e.legal_name} · CNPJ {e.cnpj_label} · {e.tax_regime_label}{e.units.length ? ` · ${e.units.map((u) => u.name).join(', ')}` : ' · nenhuma unidade'}</span>
                  </span>
                  {e.status === 'inactive' ? <Badge>Inativa</Badge> : <Badge tone="success">Ativa</Badge>}
                </button>
              </li>
            ))}
          </ul>
        )}
      </Card>
      {editing && meta && <EntityForm orgId={org.id} meta={meta} entity={editing === 'new' ? undefined : editing} onClose={() => setEditing(null)} />}
    </div>
  )
}

function EntityForm({ orgId, meta, entity, onClose }: { orgId: string; meta: Response['meta']; entity?: Entity; onClose: () => void }) {
  const qc = useQueryClient()
  const a = entity?.address
  const [form, setForm] = useState({
    legal_name: entity?.legal_name ?? '', trade_name: entity?.trade_name ?? '', cnpj: entity?.cnpj_label ?? '', tax_regime: entity?.tax_regime ?? 'unknown',
    municipal_registration: entity?.municipal_registration ?? '', state_registration: entity?.state_registration ?? '',
    street: a?.street ?? '', number: a?.number ?? '', complement: a?.complement ?? '', district: a?.district ?? '', city: a?.city ?? '', state: a?.state ?? '',
    postal_code: a?.postal_code ?? '', city_ibge: a?.city_ibge ?? '', status: entity?.status ?? 'active',
    unit_ids: entity?.units.map((u) => u.id) ?? [] as string[],
  })
  const set = <K extends keyof typeof form>(k: K, v: (typeof form)[K]) => setForm((f) => ({ ...f, [k]: v }))
  const save = useMutation({
    mutationFn: () => {
      const body: Record<string, unknown> = { ...form }
      for (const k of Object.keys(body)) if (body[k] === '') body[k] = null
      return entity ? api.patch(`/organizations/${orgId}/fiscal-entities/${entity.id}`, body) : api.post(`/organizations/${orgId}/fiscal-entities`, body)
    },
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ['fiscal-entities', orgId] }); toast.success('Empresa salva.'); onClose() },
  })
  const errs = fieldErrors(save.error)
  const units = meta.units.filter((u) => !u.fiscal_entity_id || u.fiscal_entity_id === entity?.id)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={entity ? 'Editar empresa' : 'Nova empresa'} size="xl"
      description="Regime tributário e inscrições conforme o cadastro oficial. Confirme com o contador."
      footer={<>
        <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
        <Button type="submit" form="fiscal-entity-form" loading={save.isPending}>Salvar</Button>
      </>}>
      <form id="fiscal-entity-form" className="grid gap-x-8 gap-y-5 lg:grid-cols-2" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <section className="flex flex-col gap-4" aria-labelledby="fe-ident">
          <h3 id="fe-ident" className="text-sm font-semibold uppercase tracking-wide text-muted">Empresa</h3>
          <div className="grid gap-4 sm:grid-cols-2">
            <TextField label="CNPJ" value={form.cnpj} required maxLength={20} onChange={(e) => set('cnpj', e.target.value)} error={errs.cnpj} hint="Aceita o CNPJ alfanumérico." />
            <SelectField label="Regime tributário" value={form.tax_regime} onChange={(e) => set('tax_regime', e.target.value)}>
              {meta.regimes.map((r) => <option key={r.key} value={r.key}>{r.label}</option>)}
            </SelectField>
          </div>
          <TextField label="Razão social" value={form.legal_name} required maxLength={120} onChange={(e) => set('legal_name', e.target.value)} error={errs.legal_name} />
          <TextField label="Nome fantasia" value={form.trade_name} maxLength={80} onChange={(e) => set('trade_name', e.target.value)} />
          <div className="grid gap-4 sm:grid-cols-2">
            <TextField label="Inscrição municipal" value={form.municipal_registration} maxLength={20} onChange={(e) => set('municipal_registration', e.target.value)} />
            <TextField label="Inscrição estadual" value={form.state_registration} maxLength={20} onChange={(e) => set('state_registration', e.target.value)} />
          </div>
          {units.length > 0 ? (
            <ChipSelect legend="Unidades que operam com este CNPJ" options={units.map((u) => ({ id: u.id, name: u.name }))} selected={form.unit_ids}
              onToggle={(id) => set('unit_ids', form.unit_ids.includes(id) ? form.unit_ids.filter((x) => x !== id) : [...form.unit_ids, id])} />
          ) : (
            <p className="text-sm text-muted">Todas as unidades já estão ligadas a outro CNPJ. Para mudar, edite a empresa atual da unidade.</p>
          )}
        </section>
        <section className="flex flex-col gap-4" aria-labelledby="fe-address">
          <h3 id="fe-address" className="text-sm font-semibold uppercase tracking-wide text-muted">Endereço fiscal</h3>
          <div className="grid gap-4 sm:grid-cols-6">
            <div className="sm:col-span-4"><TextField label="Logradouro" value={form.street} maxLength={120} onChange={(e) => set('street', e.target.value)} /></div>
            <div className="sm:col-span-2"><TextField label="Número" value={form.number} maxLength={10} onChange={(e) => set('number', e.target.value)} /></div>
            <div className="sm:col-span-3"><TextField label="Complemento" value={form.complement} maxLength={60} onChange={(e) => set('complement', e.target.value)} /></div>
            <div className="sm:col-span-3"><TextField label="Bairro" value={form.district} maxLength={60} onChange={(e) => set('district', e.target.value)} /></div>
            <div className="sm:col-span-4"><TextField label="Município" value={form.city} maxLength={60} onChange={(e) => set('city', e.target.value)} /></div>
            <div className="sm:col-span-2"><TextField label="UF" value={form.state} maxLength={2} onChange={(e) => set('state', e.target.value.toUpperCase())} error={errs.state} /></div>
            <div className="sm:col-span-3"><TextField label="CEP" value={form.postal_code} maxLength={9} inputMode="numeric" onChange={(e) => set('postal_code', e.target.value)} error={errs.postal_code} /></div>
            <div className="sm:col-span-3"><TextField label="Código IBGE" value={form.city_ibge} maxLength={7} inputMode="numeric" onChange={(e) => set('city_ibge', e.target.value)} error={errs.city_ibge} hint="Do município, 7 dígitos." /></div>
          </div>
          {entity && (
            <SelectField label="Situação" value={form.status} onChange={(e) => set('status', e.target.value as 'active' | 'inactive')}>
              <option value="active">Ativa</option><option value="inactive">Inativa</option>
            </SelectField>
          )}
        </section>
        {save.error && Object.keys(errs).length === 0 && <div className="lg:col-span-2"><ErrorAlert error={save.error} /></div>}
      </form>
    </Modal>
  )
}
