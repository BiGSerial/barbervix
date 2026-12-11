import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Download, FileText, KeyRound, RefreshCw, Send } from 'lucide-react'
import { useState } from 'react'
import { api } from '../../api/client'
import { Badge, Button, Card, ErrorAlert, ListSkeleton, SelectField, TextField } from '../ui'
import { Modal, useConfirm } from '../overlay'
import { cx } from '../../lib/cx'
import { fieldErrors } from '../../lib/errors'
import { Notice, ReasonModal } from './common'

type Entity = { id: string; legal_name: string; trade_name: string | null; cnpj_label: string }
type Profile = {
  configured: boolean; environment: string; series: string | null; op_simp_nac: string | null; reg_ap_trib_sn: string | null; reg_esp_trib: string
  national_service_code: string | null; municipal_service_code: string | null; service_description: string | null; trib_issqn: string; ret_issqn: string; iss_rate_bp: number | null
  ibscbs_cst: string | null; ibscbs_class_trib: string | null; ibscbs_ind_final: string | null; ibscbs_ind_op: string | null
}
type Action = 'discard' | 'download' | 'transmit' | 'refresh' | 'cancel' | 'replace' | 'authorized_xml' | 'danfse'
type Status = 'prepared' | 'discarded' | 'queued' | 'submitting' | 'unknown' | 'authorized' | 'rejected' | 'cancel_pending' | 'cancelled' | 'replaced'
type Doc = {
  id: string; number: number; series: string; dps_id: string; status: Status; status_label: string; tab_number: number; competence: string
  service_cents: number; discount_cents: number; xml_sha256: string; discard_reason: string | null; access_key: string | null; nfse_number: string | null
  authorized_at: string | null; error: { code: string; message: string | null } | null; replaces_document_id: string | null; cancel_reason: string | null
  download_url: string; authorized_xml_url: string; danfse_url: string; allowed_actions: Action[]
}
type Candidate = { tab_id: string; number: number; date: string; services: string; service_cents: number; blocked: string | null; paid: boolean }
type Options = Record<'op_simp_nac' | 'reg_ap_trib_sn' | 'reg_esp_trib' | 'trib_issqn' | 'ret_issqn' | 'cancel_reasons' | 'replace_reasons', Record<string, string>>
type Certificate = { id: string; holder_name: string; holder_type: string; mode: string; mode_label: string; issuer: string; valid_to: string; expires_in_days: number; fingerprint: string; usable: boolean }
type View = {
  data: {
    entity: { label: string; cnpj: string; city_ibge: string | null }; profile: Profile; missing: { code: string; message: string }[]; documents: Doc[]; candidates: Candidate[]
    transmission: { available: boolean; notice: string; production_enabled: boolean; signature_profile: string }
    certificate: Certificate | null; distribution: { last_nsu: number; synced_at: string | null; error: string | null; received: number } | null
  }
  meta: { schema: { version: string; installed: boolean }; options: Options; ibscbs_required_from: string; can_configure: boolean; can_prepare: boolean; can_transmit: boolean }
}
const brl = (c: number) => (c / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })
const TONE: Record<Status, 'neutral' | 'success' | 'warn' | 'danger' | 'brand'> = {
  prepared: 'warn', discarded: 'neutral', queued: 'brand', submitting: 'brand', unknown: 'warn', authorized: 'success', rejected: 'danger',
  cancel_pending: 'warn', cancelled: 'neutral', replaced: 'neutral',
}
const linkClass = 'inline-flex min-h-[var(--control-h)] items-center gap-1 rounded-xl border border-line px-3 font-medium text-ink hover:bg-surface-2'

/**
 * NFS-e Nacional: configuração, certificado, rascunhos validados no XSD e, quando o servidor
 * habilita a transmissão, envio, consulta, cancelamento, substituição, distribuição e DANFSe.
 * Estados, ações possíveis e valores vêm do servidor.
 */
export function NfseTab({ orgId }: { orgId: string }) {
  const qc = useQueryClient()
  const entities = useQuery({ queryKey: ['fiscal-entities', orgId], queryFn: () => api.get<{ data: Entity[] }>(`/organizations/${orgId}/fiscal-entities`) })
  const [picked, setPicked] = useState('')
  const [month, setMonth] = useState(() => new Date().toLocaleDateString('sv-SE').slice(0, 7))
  const entity = picked || entities.data?.data[0]?.id || ''
  const qs = `fiscal_entity_id=${entity}&month=${month}`
  const view = useQuery({
    queryKey: ['nfse', orgId, qs], enabled: entity !== '', queryFn: () => api.get<View>(`/organizations/${orgId}/fiscal/nfse?${qs}`),
    // enquanto houver nota em trânsito, acompanha o resultado
    refetchInterval: (q) => (q.state.data?.data.documents.some((d) => ['queued', 'submitting', 'cancel_pending'].includes(d.status)) ? 5000 : false),
  })
  const refresh = () => qc.invalidateQueries({ queryKey: ['nfse', orgId] })
  const prepare = useMutation({ mutationFn: (tabId: string) => api.post(`/organizations/${orgId}/fiscal/nfse/documents`, { tab_id: tabId }), onSuccess: () => void refresh() })
  const act = useMutation({
    mutationFn: ({ doc, action }: { doc: Doc; action: 'transmit' | 'refresh' }) => api.post(`/organizations/${orgId}/fiscal/nfse/documents/${doc.id}/${action}`),
    onSettled: () => void refresh(),
  })
  const sync = useMutation({ mutationFn: () => api.post<{ data: { received: number } }>(`/organizations/${orgId}/fiscal/nfse/distribution/sync`, { fiscal_entity_id: entity }), onSettled: () => void refresh() })
  const [discarding, setDiscarding] = useState<Doc | null>(null)
  const [eventFor, setEventFor] = useState<{ doc: Doc; kind: 'cancel' | 'replace' } | null>(null)
  const [editing, setEditing] = useState(false)
  const [allCandidates, setAllCandidates] = useState(false)
  const [confirm, confirmElement] = useConfirm()
  const transmit = async (d: Doc) => {
    const ok = await confirm({
      title: `Transmitir a DPS nº ${d.number}?`, tone: 'primary', confirmLabel: 'Transmitir',
      description: `A DPS da comanda #${d.tab_number}, de ${brl(d.service_cents - d.discount_cents)}, vai para o emissor configurado. Se for autorizada, vira NFS-e: depois disso só dá para cancelar ou substituir, dentro das regras do município.`,
    })
    if (ok) act.mutate({ doc: d, action: 'transmit' })
  }
  const v = view.data
  const candidates = v ? (allCandidates ? v.data.candidates : v.data.candidates.slice(0, 6)) : []

  return (
    <div className="flex flex-col gap-4">
      {confirmElement}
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
          <Notice tone={v.data.transmission.available ? 'info' : 'warn'}>{v.data.transmission.notice}</Notice>
          <Card className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center gap-3">
              <FileText className="size-5 text-muted" aria-hidden />
              <div className="flex-1">
                <p className="font-semibold text-ink">{v.data.entity.label}</p>
                <p className="text-sm text-muted">Ambiente: homologação · XSD {v.meta.schema.version} {v.meta.schema.installed ? 'instalado' : 'não instalado'}
                  {v.data.profile.series ? ` · série ${v.data.profile.series}` : ''}{v.data.profile.national_service_code ? ` · cTribNac ${v.data.profile.national_service_code}` : ''}
                  {v.data.profile.ibscbs_cst ? ` · IBS/CBS CST ${v.data.profile.ibscbs_cst} / ${v.data.profile.ibscbs_class_trib}` : ''}</p>
              </div>
              {v.meta.can_configure && <Button variant="secondary" onClick={() => setEditing((x) => !x)}>{editing ? 'Fechar configuração' : 'Configurar'}</Button>}
            </div>
            {v.data.missing.length > 0 && (
              <ul className="list-disc pl-5 text-sm text-ink">{v.data.missing.map((m) => <li key={m.code}>{m.message}</li>)}</ul>
            )}
            {editing && <ProfileForm orgId={orgId} entityId={entity} profile={v.data.profile} options={v.meta.options} ibscbsFrom={v.meta.ibscbs_required_from}
              onSaved={() => { setEditing(false); void refresh() }} />}
          </Card>

          {v.meta.can_transmit && (
            <CertificateCard orgId={orgId} entityId={entity} certificate={v.data.certificate} onChanged={() => void refresh()} />
          )}

          {v.meta.can_prepare && (
            <Card className="p-0">
              <h3 className="px-4 pt-3 font-semibold text-ink">Comandas concluídas sem DPS</h3>
              <p className="px-4 text-sm text-muted">O ISS nasce com a prestação do serviço: comandas fechadas (aguardando pagamento) já podem ter DPS.</p>
              {prepare.error && <div className="px-4 pt-2"><ErrorAlert error={prepare.error} /></div>}
              {v.data.candidates.length === 0 ? <p className="p-4 text-sm text-muted">Nenhuma comanda concluída com serviço pendente neste mês.</p> : (
                <ul className="divide-y divide-line text-sm">
                  {candidates.map((c) => (
                    <li key={c.tab_id} className="flex flex-wrap items-center gap-3 px-4 py-2">
                      <span className="w-28 text-muted">#{c.number} · {c.date}</span>
                      <Badge tone={c.paid ? 'success' : 'neutral'}>{c.paid ? 'Paga' : 'Aguardando pagamento'}</Badge>
                      <span className="flex-1 text-ink">{c.blocked ?? c.services}</span>
                      {!c.blocked && <span className="font-medium text-ink">{brl(c.service_cents)}</span>}
                      <Button variant="secondary" disabled={!!c.blocked || v.data.missing.length > 0} loading={prepare.isPending && prepare.variables === c.tab_id}
                        onClick={() => prepare.mutate(c.tab_id)}>Preparar DPS</Button>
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
            <h3 className="px-4 pt-3 font-semibold text-ink">DPS e NFS-e</h3>
            {act.error && <div className="px-4 pt-2"><ErrorAlert error={act.error} /></div>}
            {v.data.documents.length === 0 ? <p className="p-4 text-sm text-muted">Nenhum documento neste mês.</p> : (
              <ul className="divide-y divide-line text-sm">
                {v.data.documents.map((d) => (
                  <li key={d.id} className={cx('flex flex-wrap items-center gap-3 px-4 py-2', ['discarded', 'cancelled', 'replaced'].includes(d.status) && 'opacity-70')}>
                    <Badge tone={TONE[d.status]}>{d.status_label}</Badge>
                    <span className="text-ink">DPS série {d.series} nº {d.number}{d.nfse_number ? ` · NFS-e nº ${d.nfse_number}` : ''} · comanda #{d.tab_number} · {d.competence}</span>
                    <span className="font-medium text-ink">{brl(d.service_cents - d.discount_cents)}</span>
                    {d.replaces_document_id && <Badge tone="brand">Substituta</Badge>}
                    <div className="ml-auto flex flex-wrap gap-2">
                      {d.allowed_actions.includes('transmit') && <Button loading={act.isPending && act.variables?.doc.id === d.id} onClick={() => void transmit(d)}><Send className="size-4" aria-hidden />Transmitir</Button>}
                      {d.allowed_actions.includes('refresh') && <Button variant="secondary" loading={act.isPending && act.variables?.doc.id === d.id} onClick={() => act.mutate({ doc: d, action: 'refresh' })}><RefreshCw className="size-4" aria-hidden />Consultar</Button>}
                      {d.allowed_actions.includes('danfse') && <a href={d.danfse_url} download className={linkClass}><Download className="size-4" aria-hidden />DANFSe</a>}
                      {d.allowed_actions.includes('authorized_xml') && <a href={d.authorized_xml_url} download className={linkClass}><Download className="size-4" aria-hidden />XML da NFS-e</a>}
                      <a href={d.download_url} download className={linkClass}><Download className="size-4" aria-hidden />XML da DPS</a>
                      {d.allowed_actions.includes('replace') && <Button variant="secondary" onClick={() => setEventFor({ doc: d, kind: 'replace' })}>Substituir</Button>}
                      {d.allowed_actions.includes('cancel') && <Button variant="danger" onClick={() => setEventFor({ doc: d, kind: 'cancel' })}>Cancelar nota</Button>}
                      {d.allowed_actions.includes('discard') && <Button variant="secondary" onClick={() => setDiscarding(d)}>Descartar</Button>}
                    </div>
                    {d.error && <span className="w-full text-danger">{d.error.code}{d.error.message ? `: ${d.error.message}` : ''}</span>}
                    {d.discard_reason && <span className="w-full text-muted">Motivo do descarte: {d.discard_reason}</span>}
                    {d.cancel_reason && <span className="w-full text-muted">Motivo do cancelamento: {d.cancel_reason}</span>}
                    <span className="w-full truncate font-mono text-[11px] text-muted" title={d.access_key ? 'Chave de acesso' : 'Identificador da DPS'}>{d.access_key ?? d.dps_id}</span>
                  </li>
                ))}
              </ul>
            )}
          </Card>

          {v.meta.can_transmit && v.data.transmission.available && (
            <Card className="flex flex-wrap items-center gap-3">
              <div className="flex-1">
                <p className="font-semibold text-ink">Distribuição (ADN)</p>
                <p className="text-sm text-muted">{v.data.distribution
                  ? `Último NSU ${v.data.distribution.last_nsu} · ${v.data.distribution.received} documento(s) recebido(s)${v.data.distribution.synced_at ? ` · ${v.data.distribution.synced_at}` : ''}${v.data.distribution.error ? ` · erro ${v.data.distribution.error}` : ''}`
                  : 'Ainda não sincronizada. Traz as notas e eventos em que a empresa aparece, inclusive os feitos pelo portal.'}</p>
              </div>
              {sync.error && <ErrorAlert error={sync.error} />}
              <Button variant="secondary" loading={sync.isPending} disabled={!v.data.certificate?.usable} onClick={() => sync.mutate()}><RefreshCw className="size-4" aria-hidden />Sincronizar</Button>
            </Card>
          )}
        </>
      )}
      {discarding && (
        <ReasonModal title={`Descartar rascunho nº ${discarding.number}`} description="O número não é reutilizado. O motivo fica no histórico." confirmLabel="Descartar"
          onClose={() => setDiscarding(null)}
          onConfirm={(reason) => api.post(`/organizations/${orgId}/fiscal/nfse/documents/${discarding.id}/discard`, { reason }).then(refresh)} />
      )}
      {eventFor && v && (
        <EventModal kind={eventFor.kind} doc={eventFor.doc} reasons={eventFor.kind === 'cancel' ? v.meta.options.cancel_reasons : v.meta.options.replace_reasons}
          onClose={() => setEventFor(null)}
          onConfirm={(reason_code, reason) => api.post(`/organizations/${orgId}/fiscal/nfse/documents/${eventFor.doc.id}/${eventFor.kind}`, { reason_code, reason: reason || null }).then(refresh)} />
      )}
    </div>
  )
}

/** Cancelamento (evento 101101) ou substituição (nova DPS com o grupo subst). Códigos do XSD vêm do servidor. */
function EventModal({ kind, doc, reasons, onConfirm, onClose }: {
  kind: 'cancel' | 'replace'; doc: Doc; reasons: Record<string, string>; onConfirm: (code: string, reason: string) => Promise<unknown>; onClose: () => void
}) {
  const [code, setCode] = useState(Object.keys(reasons)[0] ?? '')
  const [reason, setReason] = useState('')
  const m = useMutation({ mutationFn: () => onConfirm(code, reason), onSuccess: onClose })
  const errs = fieldErrors(m.error)
  const cancel = kind === 'cancel'
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={cancel ? `Cancelar NFS-e nº ${doc.nfse_number}` : `Substituir NFS-e nº ${doc.nfse_number}`}
      description={cancel ? 'O pedido de cancelamento é assinado e enviado ao Sistema Nacional, que pode recusar (prazo ou regras do município).'
        : 'Gera uma nova DPS da mesma comanda com os dados atuais. Ao ser autorizada, a nota original passa a constar como substituída.'}>
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); m.mutate() }}>
        <SelectField label="Código do motivo" value={code} onChange={(e) => setCode(e.target.value)} error={errs.reason_code}>
          {Object.entries(reasons).map(([value, text]) => <option key={value} value={value}>{value} — {text}</option>)}
        </SelectField>
        <TextField label={cancel ? 'Descrição do motivo' : 'Descrição do motivo (opcional)'} value={reason} required={cancel} minLength={15} maxLength={255}
          hint="Entre 15 e 255 caracteres" onChange={(e) => setReason(e.target.value)} error={errs.reason} />
        {m.error && !errs.reason && !errs.reason_code && <ErrorAlert error={m.error} />}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
          <Button type="submit" variant={cancel ? 'danger' : 'primary'} loading={m.isPending}>{cancel ? 'Pedir cancelamento' : 'Preparar substituta'}</Button>
        </div>
      </form>
    </Modal>
  )
}

/** Certificado A1 da empresa: enviado ao servidor, que confere e guarda cifrado; nada fica no navegador. */
function CertificateCard({ orgId, entityId, certificate, onChanged }: { orgId: string; entityId: string; certificate: Certificate | null; onChanged: () => void }) {
  const [open, setOpen] = useState(false)
  const [file, setFile] = useState<File | null>(null)
  const [password, setPassword] = useState('')
  const [mode, setMode] = useState<'own' | 'delegated'>('own')
  const [revoking, setRevoking] = useState(false)
  const upload = useMutation({
    mutationFn: () => {
      const form = new FormData()
      form.append('fiscal_entity_id', entityId)
      form.append('mode', mode)
      form.append('password', password)
      if (file) form.append('file', file)
      return api.upload(`/organizations/${orgId}/fiscal/nfse/certificate`, form)
    },
    onSuccess: () => { setOpen(false); setFile(null); setPassword(''); onChanged() },
    onSettled: () => setPassword(''),
  })
  const errs = fieldErrors(upload.error)
  return (
    <Card className="flex flex-col gap-3">
      <div className="flex flex-wrap items-center gap-3">
        <KeyRound className="size-5 text-muted" aria-hidden />
        <div className="flex-1">
          <p className="font-semibold text-ink">Certificado digital (A1)</p>
          {certificate ? (
            <p className="text-sm text-muted">{certificate.holder_name} · {certificate.mode_label} · válido até {certificate.valid_to}
              {certificate.expires_in_days <= 30 && certificate.expires_in_days >= 0 ? ` (vence em ${certificate.expires_in_days} dia(s))` : ''} · {certificate.issuer}</p>
          ) : <p className="text-sm text-muted">Nenhum certificado. Ele assina a DPS e autentica o acesso ao Sistema Nacional.</p>}
        </div>
        {certificate && <Badge tone={certificate.usable ? 'success' : 'danger'}>{certificate.usable ? 'Válido' : 'Inválido'}</Badge>}
        <Button variant="secondary" onClick={() => setOpen((x) => !x)}>{certificate ? 'Trocar' : 'Enviar certificado'}</Button>
        {certificate && <Button variant="secondary" onClick={() => setRevoking(true)}>Desativar</Button>}
      </div>
      {open && (
        <form className="grid gap-3 border-t border-line pt-3 sm:grid-cols-2" onSubmit={(e) => { e.preventDefault(); upload.mutate() }}>
          <TextField label="Arquivo .pfx ou .p12" type="file" accept=".pfx,.p12" required onChange={(e) => setFile(e.target.files?.[0] ?? null)} error={errs.file} />
          <TextField label="Senha do certificado" type="password" autoComplete="off" required value={password} onChange={(e) => setPassword(e.target.value)} error={errs.password} />
          <SelectField label="Titular" value={mode} onChange={(e) => setMode(e.target.value as 'own' | 'delegated')} className="sm:col-span-2">
            <option value="own">Da própria empresa (mesma raiz de CNPJ)</option>
            <option value="delegated">De terceiro com procuração eletrônica no Sistema Nacional</option>
          </SelectField>
          <p className="text-sm text-muted sm:col-span-2">O arquivo e a senha vão direto para o servidor, que guarda cifrado com chave própria. Nada fica salvo neste navegador.</p>
          {upload.error && !errs.file && !errs.password && <div className="sm:col-span-2"><ErrorAlert error={upload.error} /></div>}
          <div className="flex justify-end sm:col-span-2"><Button type="submit" loading={upload.isPending}>Enviar</Button></div>
        </form>
      )}
      {revoking && certificate && (
        <ReasonModal title="Desativar certificado" description="O conteúdo cifrado é apagado; para voltar a transmitir, envie um certificado de novo." confirmLabel="Desativar"
          onClose={() => setRevoking(false)}
          onConfirm={(reason) => api.post(`/organizations/${orgId}/fiscal/nfse/certificate/${certificate.id}/revoke`, { reason }).then(onChanged)} />
      )}
    </Card>
  )
}

function ProfileForm({ orgId, entityId, profile, options, ibscbsFrom, onSaved }: { orgId: string; entityId: string; profile: Profile; options: Options; ibscbsFrom: string; onSaved: () => void }) {
  const [f, setF] = useState({
    series: profile.series ?? '', op_simp_nac: profile.op_simp_nac ?? '', reg_ap_trib_sn: profile.reg_ap_trib_sn ?? '', reg_esp_trib: profile.reg_esp_trib,
    national_service_code: profile.national_service_code ?? '', municipal_service_code: profile.municipal_service_code ?? '', service_description: profile.service_description ?? '',
    trib_issqn: profile.trib_issqn, ret_issqn: profile.ret_issqn, iss_rate: profile.iss_rate_bp !== null ? (profile.iss_rate_bp / 100).toFixed(2).replace('.', ',') : '',
    ibscbs_cst: profile.ibscbs_cst ?? '', ibscbs_class_trib: profile.ibscbs_class_trib ?? '', ibscbs_ind_final: profile.ibscbs_ind_final ?? '', ibscbs_ind_op: profile.ibscbs_ind_op ?? '',
  })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  const save = useMutation({
    mutationFn: () => api.put(`/organizations/${orgId}/fiscal/nfse/profile`, {
      fiscal_entity_id: entityId, series: f.series, op_simp_nac: f.op_simp_nac, reg_ap_trib_sn: f.op_simp_nac === '3' && f.reg_ap_trib_sn ? f.reg_ap_trib_sn : null,
      reg_esp_trib: f.reg_esp_trib, national_service_code: f.national_service_code, municipal_service_code: f.municipal_service_code || null,
      service_description: f.service_description || null, trib_issqn: f.trib_issqn, ret_issqn: f.ret_issqn,
      iss_rate_bp: f.iss_rate.trim() === '' ? null : Math.round(Number(f.iss_rate.replace(',', '.')) * 100),
      ibscbs_cst: f.ibscbs_cst || null, ibscbs_class_trib: f.ibscbs_class_trib || null, ibscbs_ind_final: f.ibscbs_ind_final || null, ibscbs_ind_op: f.ibscbs_ind_op || null,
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
      <p className="text-sm text-muted sm:col-span-2">
        IBS/CBS (grupo IBSCBS da DPS): obrigatório a partir da competência {ibscbsFrom.split('-').reverse().join('/')}. CST e classificação tributária vêm das tabelas oficiais
        e são definidos pelo contador; o BarberVix não sugere códigos.
      </p>
      <TextField label="CST do IBS/CBS" value={f.ibscbs_cst} onChange={set('ibscbs_cst')} inputMode="numeric" maxLength={3} />
      <TextField label="Classificação tributária (cClassTrib)" value={f.ibscbs_class_trib} onChange={set('ibscbs_class_trib')} inputMode="numeric" maxLength={6} />
      <SelectField label="Consumo pessoal (indFinal)" value={f.ibscbs_ind_final} onChange={set('ibscbs_ind_final')}>
        <option value="">Não informar</option><option value="0">0 — Não</option><option value="1">1 — Sim</option>
      </SelectField>
      <TextField label="Indicador da operação (cIndOp, opcional)" value={f.ibscbs_ind_op} onChange={set('ibscbs_ind_op')} inputMode="numeric" maxLength={6} />
      {save.error && <div className="sm:col-span-2"><ErrorAlert error={save.error} /></div>}
      <div className="sm:col-span-2 flex justify-end"><Button type="submit" loading={save.isPending}>Salvar configuração</Button></div>
    </form>
  )
}
