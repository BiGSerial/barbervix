import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Download, FileText } from 'lucide-react'
import { useState } from 'react'
import { api } from '../../api/client'
import { Badge, Button, Card, ErrorAlert, ListSkeleton, SelectField, TextField } from '../ui'
import { cx } from '../../lib/cx'
import { Notice, ReasonModal } from './common'

type Entity = { id: string; legal_name: string; trade_name: string | null; cnpj_label: string }
type Profile = {
  configured: boolean; environment: string; series: string | null; op_simp_nac: string | null; reg_ap_trib_sn: string | null; reg_esp_trib: string
  national_service_code: string | null; municipal_service_code: string | null; service_description: string | null; trib_issqn: string; ret_issqn: string; iss_rate_bp: number | null
}
type Doc = {
  id: string; number: number; series: string; dps_id: string; status: 'prepared' | 'discarded'; status_label: string; tab_number: number; competence: string
  service_cents: number; discount_cents: number; xml_sha256: string; discard_reason: string | null; download_url: string; allowed_actions: ('discard' | 'download')[]
}
type Candidate = { tab_id: string; number: number; date: string; services: string; service_cents: number; blocked: string | null }
type Options = Record<'op_simp_nac' | 'reg_ap_trib_sn' | 'reg_esp_trib' | 'trib_issqn' | 'ret_issqn', Record<string, string>>
type View = {
  data: { entity: { label: string; cnpj: string; city_ibge: string | null }; profile: Profile; missing: { code: string; message: string }[]; documents: Doc[]; candidates: Candidate[]; transmission: { available: boolean; notice: string } }
  meta: { schema: { version: string; installed: boolean }; options: Options; can_configure: boolean; can_prepare: boolean }
}
const brl = (c: number) => (c / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })

/** NFS-e Nacional (1.32a): rascunhos da DPS validados no XSD oficial. O servidor decide tudo; nada é transmitido. */
export function NfseTab({ orgId }: { orgId: string }) {
  const qc = useQueryClient()
  const entities = useQuery({ queryKey: ['fiscal-entities', orgId], queryFn: () => api.get<{ data: Entity[] }>(`/organizations/${orgId}/fiscal-entities`) })
  const [picked, setPicked] = useState('')
  const [month, setMonth] = useState(() => new Date().toLocaleDateString('sv-SE').slice(0, 7))
  const entity = picked || entities.data?.data[0]?.id || ''
  const qs = `fiscal_entity_id=${entity}&month=${month}`
  const view = useQuery({ queryKey: ['nfse', orgId, qs], enabled: entity !== '', queryFn: () => api.get<View>(`/organizations/${orgId}/fiscal/nfse?${qs}`) })
  const refresh = () => qc.invalidateQueries({ queryKey: ['nfse', orgId] })
  const prepare = useMutation({ mutationFn: (tabId: string) => api.post(`/organizations/${orgId}/fiscal/nfse/documents`, { tab_id: tabId }), onSuccess: () => void refresh() })
  const [discarding, setDiscarding] = useState<Doc | null>(null)
  const [editing, setEditing] = useState(false)
  const [allCandidates, setAllCandidates] = useState(false)
  const v = view.data
  const candidates = v ? (allCandidates ? v.data.candidates : v.data.candidates.slice(0, 6)) : []

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-end gap-3">
        <div className="w-44"><TextField label="Competência" type="month" value={month} onChange={(e) => e.target.value && setMonth(e.target.value)} /></div>
        {(entities.data?.data ?? []).length > 1 && (
          <div className="w-72">
            <SelectField label="Empresa" value={entity} onChange={(e) => setPicked(e.target.value)}>
              {entities.data?.data.map((e) => <option key={e.id} value={e.id}>{e.trade_name || e.legal_name} · {e.cnpj_label}</option>)}
            </SelectField>
          </div>
        )}
      </div>
      {entities.data?.data.length === 0 && <p className="text-sm text-muted">Cadastre a empresa (CNPJ) em Contas e plano para preparar a NFS-e.</p>}
      {(entities.error || view.error) && <ErrorAlert error={entities.error ?? view.error} />}
      {view.isPending && entity ? <ListSkeleton /> : v && (
        <>
          <Notice tone="warn">{v.data.transmission.notice}</Notice>
          <Card className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center gap-3">
              <FileText className="size-5 text-muted" aria-hidden />
              <div className="flex-1">
                <p className="font-semibold text-ink">{v.data.entity.label}</p>
                <p className="text-sm text-muted">Ambiente: homologação · XSD {v.meta.schema.version} {v.meta.schema.installed ? 'instalado' : 'não instalado'}
                  {v.data.profile.series ? ` · série ${v.data.profile.series}` : ''}{v.data.profile.national_service_code ? ` · cTribNac ${v.data.profile.national_service_code}` : ''}</p>
              </div>
              {v.meta.can_configure && <Button variant="secondary" onClick={() => setEditing((x) => !x)}>{editing ? 'Fechar configuração' : 'Configurar'}</Button>}
            </div>
            {v.data.missing.length > 0 && (
              <ul className="list-disc pl-5 text-sm text-ink">{v.data.missing.map((m) => <li key={m.code}>{m.message}</li>)}</ul>
            )}
            {editing && <ProfileForm orgId={orgId} entityId={entity} profile={v.data.profile} options={v.meta.options} onSaved={() => { setEditing(false); void refresh() }} />}
          </Card>

          {v.meta.can_prepare && (
            <Card className="p-0">
              <h3 className="px-4 pt-3 font-semibold text-ink">Comandas pagas sem rascunho</h3>
              {prepare.error && <div className="px-4 pt-2"><ErrorAlert error={prepare.error} /></div>}
              {v.data.candidates.length === 0 ? <p className="p-4 text-sm text-muted">Nenhuma comanda paga com serviço pendente neste mês.</p> : (
                <ul className="divide-y divide-line text-sm">
                  {candidates.map((c) => (
                    <li key={c.tab_id} className="flex flex-wrap items-center gap-3 px-4 py-2">
                      <span className="w-28 text-muted">#{c.number} · {c.date}</span>
                      <span className="flex-1 text-ink">{c.blocked ?? c.services}</span>
                      {!c.blocked && <span className="font-medium text-ink">{brl(c.service_cents)}</span>}
                      <Button variant="secondary" disabled={!!c.blocked || v.data.missing.length > 0} loading={prepare.isPending && prepare.variables === c.tab_id}
                        onClick={() => prepare.mutate(c.tab_id)}>Preparar rascunho</Button>
                    </li>
                  ))}
                </ul>
              )}
              {v.data.candidates.length > candidates.length && (
                <div className="border-t border-line px-4 py-2">
                  <Button variant="secondary" onClick={() => setAllCandidates(true)}>Ver todas ({v.data.candidates.length})</Button>
                </div>
              )}
            </Card>
          )}

          <Card className="p-0">
            <h3 className="px-4 pt-3 font-semibold text-ink">Rascunhos de DPS</h3>
            {v.data.documents.length === 0 ? <p className="p-4 text-sm text-muted">Nenhum rascunho neste mês.</p> : (
              <ul className="divide-y divide-line text-sm">
                {v.data.documents.map((d) => (
                  <li key={d.id} className={cx('flex flex-wrap items-center gap-3 px-4 py-2', d.status === 'discarded' && 'opacity-60')}>
                    <Badge tone={d.status === 'prepared' ? 'warn' : 'neutral'}>{d.status_label}</Badge>
                    <span className="text-ink">Série {d.series} nº {d.number} · comanda #{d.tab_number} · {d.competence}</span>
                    <span className="font-medium text-ink">{brl(d.service_cents - d.discount_cents)}</span>
                    {d.discard_reason && <span className="text-muted">Motivo: {d.discard_reason}</span>}
                    <div className="ml-auto flex gap-2">
                      <a href={d.download_url} download className="inline-flex min-h-[var(--control-h)] items-center gap-1 rounded-xl border border-line px-3 font-medium text-ink hover:bg-surface-2">
                        <Download className="size-4" aria-hidden />XML
                      </a>
                      {d.allowed_actions.includes('discard') && <Button variant="secondary" onClick={() => setDiscarding(d)}>Descartar</Button>}
                    </div>
                    <span className="w-full truncate font-mono text-[11px] text-muted" title="Identificador da DPS">{d.dps_id}</span>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </>
      )}
      {discarding && (
        <ReasonModal title={`Descartar rascunho nº ${discarding.number}`} description="O número não é reutilizado. O motivo fica no histórico." confirmLabel="Descartar"
          onClose={() => setDiscarding(null)}
          onConfirm={(reason) => api.post(`/organizations/${orgId}/fiscal/nfse/documents/${discarding.id}/discard`, { reason }).then(refresh)} />
      )}
    </div>
  )
}

function ProfileForm({ orgId, entityId, profile, options, onSaved }: { orgId: string; entityId: string; profile: Profile; options: Options; onSaved: () => void }) {
  const [f, setF] = useState({
    series: profile.series ?? '', op_simp_nac: profile.op_simp_nac ?? '', reg_ap_trib_sn: profile.reg_ap_trib_sn ?? '', reg_esp_trib: profile.reg_esp_trib,
    national_service_code: profile.national_service_code ?? '', municipal_service_code: profile.municipal_service_code ?? '', service_description: profile.service_description ?? '',
    trib_issqn: profile.trib_issqn, ret_issqn: profile.ret_issqn, iss_rate: profile.iss_rate_bp !== null ? (profile.iss_rate_bp / 100).toFixed(2).replace('.', ',') : '',
  })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  const save = useMutation({
    mutationFn: () => api.put(`/organizations/${orgId}/fiscal/nfse/profile`, {
      fiscal_entity_id: entityId, series: f.series, op_simp_nac: f.op_simp_nac, reg_ap_trib_sn: f.op_simp_nac === '3' && f.reg_ap_trib_sn ? f.reg_ap_trib_sn : null,
      reg_esp_trib: f.reg_esp_trib, national_service_code: f.national_service_code, municipal_service_code: f.municipal_service_code || null,
      service_description: f.service_description || null, trib_issqn: f.trib_issqn, ret_issqn: f.ret_issqn,
      iss_rate_bp: f.iss_rate.trim() === '' ? null : Math.round(Number(f.iss_rate.replace(',', '.')) * 100),
    }),
    onSuccess: onSaved,
  })
  const select = (k: keyof Options & keyof typeof f, label: string, empty?: string) => (
    <SelectField label={label} value={f[k]} onChange={set(k)}>
      {empty !== undefined && <option value="">{empty}</option>}
      {Object.entries(options[k]).map(([value, text]) => <option key={value} value={value}>{value} — {text}</option>)}
    </SelectField>
  )
  return (
    <form className="grid gap-3 border-t border-line pt-3 sm:grid-cols-2" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
      <p className="text-sm text-muted sm:col-span-2">Valores do esquema oficial. A escolha de regime, código de serviço e ISS é do contador; confira antes de usar.</p>
      <TextField label="Série da DPS" value={f.series} onChange={set('series')} hint="Até 5 dígitos; não pode colidir com outro emissor" />
      {select('op_simp_nac', 'Simples Nacional', 'Selecione')}
      {f.op_simp_nac === '3' && select('reg_ap_trib_sn', 'Regime de apuração (ME/EPP)', 'Não informar')}
      {select('reg_esp_trib', 'Regime especial')}
      <TextField label="Código de tributação nacional (cTribNac)" value={f.national_service_code} onChange={set('national_service_code')} inputMode="numeric" maxLength={6} />
      <TextField label="Código municipal (opcional)" value={f.municipal_service_code} onChange={set('municipal_service_code')} inputMode="numeric" maxLength={3} />
      <TextField label="Descrição do serviço (prefixo)" value={f.service_description} onChange={set('service_description')} maxLength={200} className="sm:col-span-2" />
      {select('trib_issqn', 'Tributação do ISSQN')}
      {select('ret_issqn', 'Retenção do ISSQN')}
      <TextField label="Alíquota do ISS % (opcional)" value={f.iss_rate} onChange={set('iss_rate')} inputMode="decimal" />
      {save.error && <div className="sm:col-span-2"><ErrorAlert error={save.error} /></div>}
      <div className="sm:col-span-2 flex justify-end"><Button type="submit" loading={save.isPending}>Salvar configuração</Button></div>
    </form>
  )
}
