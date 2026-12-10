import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Search, UserPlus } from 'lucide-react'
import { type ReactNode, useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../api/client'
import { cx } from '../../lib/cx'
import { fieldErrors } from '../../lib/errors'
import { useDebounced } from '../../lib/hooks'
import { Modal } from '../overlay'
import { Badge, Button, Card, ErrorAlert, SelectField, TextField } from '../ui'

/**
 * Peças reutilizadas pelos módulos financeiro, contábil, fiscal e self-checkout.
 * Só apresentação: valores, estados e ações permitidas vêm sempre do servidor.
 */

export function Stat({ label, value, hint, tone }: { label: string; value: ReactNode; hint?: ReactNode; tone?: 'danger' | 'success' | 'warn' }) {
  return (
    <Card className="p-4">
      <p className="text-sm text-muted">{label}</p>
      <p className={cx('mt-1 whitespace-nowrap text-2xl font-semibold tabular-nums', tone === 'danger' ? 'text-danger' : tone === 'success' ? 'text-success' : 'text-ink')}>{value}</p>
      {hint && <p className="text-xs text-muted">{hint}</p>}
    </Card>
  )
}

export function KeyValues({ items, className }: { items: [ReactNode, ReactNode][]; className?: string }) {
  return (
    <dl className={cx('grid grid-cols-2 gap-3 rounded-xl bg-surface-2 p-3 text-sm', className)}>
      {items.map(([k, v], i) => (
        <div key={i} className="min-w-0"><dt className="text-muted">{k}</dt><dd className="break-words text-ink">{v ?? '—'}</dd></div>
      ))}
    </dl>
  )
}

export function Notice({ tone = 'warn', children }: { tone?: 'warn' | 'info' | 'danger'; children: ReactNode }) {
  return (
    <p role={tone === 'danger' ? 'alert' : undefined} className={cx('rounded-xl p-3 text-sm text-ink', tone === 'warn' ? 'bg-warn-soft' : tone === 'danger' ? 'bg-danger-soft' : 'bg-surface-2')}>
      {children}
    </p>
  )
}

/** Motivo obrigatório para ações auditadas (cancelar, desfazer, reabrir, revogar…). */
export function ReasonModal({ title, description, confirmLabel, onConfirm, onClose, tone = 'danger', children }: {
  title: string; description?: string; confirmLabel: string; tone?: 'danger' | 'primary'
  onConfirm: (reason: string) => Promise<unknown>; onClose: () => void; children?: ReactNode
}) {
  const [reason, setReason] = useState('')
  const m = useMutation({ mutationFn: () => onConfirm(reason), onSuccess: onClose })
  const errs = fieldErrors(m.error)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={title} description={description ?? 'O motivo fica no histórico.'}>
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); m.mutate() }}>
        {children}
        <TextField label="Motivo" value={reason} required minLength={3} maxLength={300} autoFocus onChange={(e) => setReason(e.target.value)} error={errs.reason} />
        {m.error && !errs.reason && <ErrorAlert error={m.error} />}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
          <Button type="submit" variant={tone === 'danger' ? 'danger' : 'primary'} loading={m.isPending}>{confirmLabel}</Button>
        </div>
      </form>
    </Modal>
  )
}

export type CounterpartyRow = {
  id: string; kind: 'person' | 'company'; name: string; trade_name: string | null; tax_id_type: 'cpf' | 'cnpj' | null; tax_id_masked: string | null
  roles: string[]; roles_label: string; city: string | null; state: string | null; status: 'active' | 'inactive'; linked: 'client' | 'professional' | null
}

/**
 * Escolhe uma contraparte por nome ou pelo documento exato (o servidor compara pelo índice cego).
 * Permite cadastrar na hora, sem exigir documento.
 */
export function CounterpartyPicker({ orgId, label, value, onChange, role, allowCreate = true }: {
  orgId: string; label: string; value: { id: string; name: string; tax_id_masked?: string | null } | null
  onChange: (v: { id: string; name: string; tax_id_masked: string | null } | null) => void; role?: string; allowCreate?: boolean
}) {
  const [q, setQ] = useState('')
  const [creating, setCreating] = useState(false)
  const debounced = useDebounced(q.trim(), 300)
  const results = useQuery({
    queryKey: ['counterparties', orgId, 'pick', debounced, role],
    enabled: debounced.length >= 2,
    queryFn: () => api.get<{ data: CounterpartyRow[] }>(`/organizations/${orgId}/counterparties?q=${encodeURIComponent(debounced)}`),
  })
  if (value) {
    return (
      <div className="flex flex-col gap-1">
        <span className="text-sm font-medium text-ink">{label}</span>
        <div className="flex items-center gap-2 rounded-xl border border-line p-2">
          <span className="min-w-0 flex-1 truncate text-ink">{value.name}{value.tax_id_masked ? <span className="text-muted"> · {value.tax_id_masked}</span> : null}</span>
          <Button size="sm" variant="ghost" onClick={() => onChange(null)}>Trocar</Button>
        </div>
      </div>
    )
  }
  return (
    <div className="flex flex-col gap-1">
      <TextField label={label} value={q} placeholder="Nome, CPF ou CNPJ" onChange={(e) => setQ(e.target.value)}
        hint="Documento: só encontra digitando o número completo." />
      {debounced.length >= 2 && (
        <ul className="max-h-48 divide-y divide-line overflow-auto rounded-xl border border-line" aria-label="Resultados">
          {results.isPending ? <li className="p-2 text-sm text-muted"><Search className="mr-1 inline size-4" aria-hidden />Buscando…</li>
            : (results.data?.data ?? []).length === 0 ? <li className="p-2 text-sm text-muted">Ninguém encontrado.</li>
              : results.data!.data.map((c) => (
                <li key={c.id}>
                  <button type="button" className="flex w-full items-center gap-2 p-2 text-left text-sm hover:bg-surface-2" onClick={() => { onChange({ id: c.id, name: c.name, tax_id_masked: c.tax_id_masked }); setQ('') }}>
                    <span className="min-w-0 flex-1 truncate text-ink">{c.name}</span>
                    {c.tax_id_masked && <span className="text-muted tabular-nums">{c.tax_id_masked}</span>}
                    {c.roles_label && <Badge>{c.roles_label}</Badge>}
                  </button>
                </li>
              ))}
        </ul>
      )}
      {allowCreate && <Button size="sm" variant="ghost" className="self-start" icon={<UserPlus className="size-4" aria-hidden />} onClick={() => setCreating(true)}>Cadastrar novo</Button>}
      {creating && <QuickCounterparty orgId={orgId} initialName={q} role={role} onClose={() => setCreating(false)}
        onCreated={(c) => { onChange({ id: c.id, name: c.name, tax_id_masked: c.tax_id_masked }); setCreating(false); setQ('') }} />}
    </div>
  )
}

function QuickCounterparty({ orgId, initialName, role, onClose, onCreated }: {
  orgId: string; initialName: string; role?: string; onClose: () => void; onCreated: (c: CounterpartyRow) => void
}) {
  const qc = useQueryClient()
  const [form, setForm] = useState({ kind: 'person' as 'person' | 'company', name: /\d/.test(initialName) ? '' : initialName, tax_id: /\d/.test(initialName) ? initialName : '' })
  const save = useMutation({
    mutationFn: () => api.post<{ data: CounterpartyRow }>(`/organizations/${orgId}/counterparties`, { ...form, tax_id: form.tax_id || null, roles: role ? [role] : [] }),
    onSuccess: (r) => { void qc.invalidateQueries({ queryKey: ['counterparties', orgId] }); toast.success('Cadastrado.'); onCreated(r.data) },
  })
  const errs = fieldErrors(save.error)
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title="Cadastrar contraparte" description="O documento é opcional, salvo quando a operação exigir. Ele é guardado cifrado.">
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <SelectField label="Tipo" value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value as 'person' | 'company' })}>
          <option value="person">Pessoa física</option><option value="company">Pessoa jurídica</option>
        </SelectField>
        <TextField label={form.kind === 'company' ? 'Razão social' : 'Nome completo'} value={form.name} required maxLength={120} onChange={(e) => setForm({ ...form, name: e.target.value })} error={errs.name} />
        <TextField label={form.kind === 'company' ? 'CNPJ (opcional)' : 'CPF (opcional)'} value={form.tax_id} maxLength={20} autoComplete="off" inputMode={form.kind === 'company' ? 'text' : 'numeric'}
          onChange={(e) => setForm({ ...form, tax_id: e.target.value })} error={errs.tax_id} hint={form.kind === 'company' ? 'Aceita CNPJ com letras (alfanumérico).' : undefined} />
        {save.error && Object.keys(errs).length === 0 && <ErrorAlert error={save.error} />}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>Voltar</Button>
          <Button type="submit" loading={save.isPending}>Cadastrar</Button>
        </div>
      </form>
    </Modal>
  )
}
