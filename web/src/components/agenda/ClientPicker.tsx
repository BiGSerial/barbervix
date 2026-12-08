import { useMutation, useQuery } from '@tanstack/react-query'
import { Phone, Search, UserPlus, X } from 'lucide-react'
import { useState } from 'react'
import { api, ApiError } from '../../api/client'
import type { Client } from '../../api/types'
import { fieldErrors } from '../../lib/errors'
import { useDebounced } from '../../lib/hooks'
import { Avatar, Button, ErrorAlert, TextField } from '../ui'

type Picked = { id: string; name: string; phone_label: string | null }

/** Busca o cliente (nome ou telefone exato, decidido no servidor) ou cadastra na hora. */
export function ClientPicker({ orgId, value, onChange }: { orgId: string; value: Picked | null; onChange: (c: Picked | null) => void }) {
  const [term, setTerm] = useState('')
  const [creating, setCreating] = useState(false)
  const q = useDebounced(term.trim(), 250)
  const results = useQuery({
    queryKey: ['clients', orgId, 'pick', q],
    queryFn: () => api.get<{ data: Client[] }>(`/organizations/${orgId}/clients?q=${encodeURIComponent(q)}`),
    enabled: q.length >= 2 && !value,
  })

  if (value) {
    return (
      <div className="flex items-center gap-3 rounded-xl border border-brand-text bg-brand-soft p-3">
        <Avatar name={value.name} />
        <div className="min-w-0 flex-1">
          <p className="truncate font-semibold text-ink">{value.name}</p>
          {value.phone_label && <p className="text-sm text-muted">{value.phone_label}</p>}
        </div>
        <Button variant="ghost" size="icon" aria-label="Trocar cliente" onClick={() => onChange(null)}><X className="size-5" /></Button>
      </div>
    )
  }

  if (creating) {
    return <QuickClient orgId={orgId} initialName={/\d/.test(term) ? '' : term} initialPhone={/\d/.test(term) ? term : ''}
      onCancel={() => setCreating(false)} onDone={(c) => { setCreating(false); onChange(c) }} />
  }

  return (
    <div className="flex flex-col gap-2">
      <div className="relative">
        <Search className="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted" aria-hidden />
        <input type="search" autoFocus aria-label="Buscar cliente por nome ou telefone" placeholder="Nome ou telefone do cliente"
          value={term} onChange={(e) => setTerm(e.target.value)}
          className="min-h-[var(--control-h)] w-full rounded-xl border border-line bg-surface pl-10 pr-3 text-ink placeholder:text-muted" />
      </div>
      {results.data && (
        <ul className="flex max-h-56 flex-col overflow-y-auto rounded-xl border border-line">
          {results.data.data.length === 0 && <li className="p-3 text-sm text-muted">Ninguém encontrado com “{q}”.</li>}
          {results.data.data.map((c) => (
            <li key={c.id}>
              <button type="button" onClick={() => onChange(c)} className="flex w-full items-center gap-3 p-3 text-left hover:bg-surface-2">
                <Avatar name={c.name} size="sm" />
                <span className="min-w-0 flex-1 truncate font-medium text-ink">{c.name}</span>
                {c.phone_label && <span className="text-sm tabular-nums text-muted">{c.phone_label}</span>}
              </button>
            </li>
          ))}
        </ul>
      )}
      <Button type="button" variant="secondary" icon={<UserPlus className="size-4" aria-hidden />} onClick={() => setCreating(true)}>
        Cadastrar cliente novo
      </Button>
    </div>
  )
}

function QuickClient({ orgId, initialName, initialPhone, onCancel, onDone }: {
  orgId: string; initialName: string; initialPhone: string; onCancel: () => void; onDone: (c: Picked) => void
}) {
  const [name, setName] = useState(initialName)
  const [phone, setPhone] = useState(initialPhone)
  const save = useMutation({
    mutationFn: () => api.post<{ data: Client }>(`/organizations/${orgId}/clients`, { name, phone: phone || null }),
    onSuccess: (res) => onDone(res.data),
  })
  const existing = save.error instanceof ApiError ? (save.error.details.client as { id: string; name: string } | undefined) : undefined
  const errors = fieldErrors(save.error)

  return (
    <div className="flex flex-col gap-3 rounded-2xl bg-surface-2 p-4">
      {existing ? (
        <div role="status" className="flex flex-col gap-2 rounded-xl bg-surface p-3">
          <p className="text-sm text-ink">{save.error instanceof Error ? save.error.message : ''}</p>
          <Button type="button" onClick={() => onDone({ id: existing.id, name: existing.name, phone_label: null })}>Usar {existing.name}</Button>
        </div>
      ) : <ErrorAlert error={save.error} />}
      <TextField label="Nome" autoFocus value={name} onChange={(e) => setName(e.target.value)} error={errors.name} />
      <TextField label="Celular (opcional)" type="tel" inputMode="tel" placeholder="(27) 99999-8888" value={phone}
        onChange={(e) => setPhone(e.target.value)} error={errors.phone} hint="Para avisos sobre o horário. Fica guardado cifrado." />
      <div className="flex gap-2">
        <Button type="button" variant="ghost" onClick={onCancel}>Voltar</Button>
        <Button type="button" className="flex-1" icon={<Phone className="size-4" aria-hidden />} loading={save.isPending}
          disabled={name.trim().length < 2} onClick={() => save.mutate()}>Cadastrar</Button>
      </div>
    </div>
  )
}
