import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Search, UserPlus, UserRound } from 'lucide-react'
import { type FormEvent, useState } from 'react'
import { useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { api, ApiError } from '../api/client'
import type { Appointment, Client, CollectionMeta } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { ClientPhotoTv } from '../components/ClientPhotoTv'
import { Modal } from '../components/overlay'
import { Avatar, Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, Loading, PageHeader, TextField } from '../components/ui'
import { cx } from '../lib/cx'
import { fieldErrors } from '../lib/errors'
import { useDebounced, useDocumentTitle } from '../lib/hooks'

type Page = { data: Client[]; meta: CollectionMeta & { current_page: number; last_page: number } }

export function ClientsPage() {
  const org = useCurrentOrg()!
  const [params, setParams] = useSearchParams()
  const [term, setTerm] = useState('')
  const [editing, setEditing] = useState<Client | 'new' | null>(null)
  const q = useDebounced(term.trim(), 300)
  useDocumentTitle('Clientes')

  const list = useInfiniteQuery({
    queryKey: ['clients', org.id, 'list', q],
    queryFn: ({ pageParam }) => api.get<Page>(`/organizations/${org.id}/clients?page=${pageParam}${q ? `&q=${encodeURIComponent(q)}` : ''}`),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined),
    placeholderData: (prev) => prev,
  })
  const canCreate = list.data?.pages[0]?.meta.allowed_actions.includes('create')
  const target = editing ?? (params.get('novo') && canCreate ? 'new' : null)
  const close = () => { setEditing(null); if (params.has('novo')) setParams({}, { replace: true }) }
  const clients = list.data?.pages.flatMap((p) => p.data) ?? []

  return (
    <>
      <PageHeader title="Clientes" description="Quem é atendido na sua barbearia."
        action={canCreate && <Button icon={<UserPlus className="size-4" aria-hidden />} onClick={() => setEditing('new')}>Novo cliente</Button>} />
      <div className="relative mb-5 max-w-md">
        <Search className="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted" aria-hidden />
        <input type="search" aria-label="Buscar cliente" placeholder="Nome ou telefone completo" value={term} onChange={(e) => setTerm(e.target.value)}
          className="min-h-[var(--control-h)] w-full rounded-xl border border-line bg-surface pl-10 pr-3 text-ink placeholder:text-muted" />
      </div>

      {list.isPending ? <ListSkeleton /> : list.error ? <ErrorAlert error={list.error} /> : clients.length === 0 ? (
        <EmptyState icon={<UserRound className="size-6" />} title={q ? `Ninguém encontrado com “${q}”` : 'Nenhum cliente ainda'}
          description={q ? 'Telefone só é encontrado completo, com DDD.' : 'Clientes também são cadastrados na hora de agendar.'}
          action={canCreate && <Button onClick={() => setEditing('new')}>Cadastrar cliente</Button>} />
      ) : (
        <Card>
          <ul className="divide-y divide-line">
            {clients.map((c) => (
              <li key={c.id}>
                <button type="button" onClick={() => setEditing(c)} className="flex w-full items-center gap-3 p-4 text-left hover:bg-surface-2 sm:px-5">
                  <Avatar name={c.name} />
                  <span className="min-w-0 flex-1">
                    <span className="block truncate font-semibold text-ink">{c.name}</span>
                    <span className="block truncate text-sm text-muted">{[c.phone_label, c.email].filter(Boolean).join(' · ') || 'Sem contato'}</span>
                  </span>
                  {c.site_signup && <Badge tone="brand">Veio pela página</Badge>}
                  {c.deletion_requested && (
                    <span title="O cliente pediu pela área dele que os dados sejam excluídos. Trate o pedido: dados fiscais podem precisar ser guardados pelo prazo legal.">
                      <Badge tone="danger">Pediu exclusão</Badge>
                    </span>
                  )}
                  {c.status === 'inactive' && <Badge>Inativo</Badge>}
                </button>
              </li>
            ))}
          </ul>
          {list.hasNextPage && (
            <div className="border-t border-line p-3 text-center">
              <Button variant="ghost" loading={list.isFetchingNextPage} onClick={() => void list.fetchNextPage()}>Carregar mais</Button>
            </div>
          )}
        </Card>
      )}

      {target && <ClientSheet orgId={org.id} client={target === 'new' ? null : target} onClose={close} />}
    </>
  )
}

function ClientSheet({ orgId, client, onClose }: { orgId: string; client: Client | null; onClose: () => void }) {
  const qc = useQueryClient()
  const [form, setForm] = useState({ name: client?.name ?? '', display_name: client?.display_name ?? '', phone: client?.phone_label ?? '', email: client?.email ?? '' })
  const canEdit = !client || client.allowed_actions.includes('update')
  const history = useQuery({
    queryKey: ['client', orgId, client?.id],
    queryFn: () => api.get<{ data: Client; meta: { recent_appointments: Appointment[] } }>(`/organizations/${orgId}/clients/${client!.id}`),
    enabled: !!client,
  })
  const save = useMutation({
    mutationFn: () => {
      const body = { name: form.name, display_name: form.display_name.trim() || null, phone: form.phone || null, email: form.email || null }
      return client ? api.patch(`/organizations/${orgId}/clients/${client.id}`, body) : api.post(`/organizations/${orgId}/clients`, body)
    },
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ['clients', orgId] }); toast.success(client ? 'Alterações salvas.' : 'Cliente cadastrado.'); onClose() },
  })
  const errors = fieldErrors(save.error)
  const existing = save.error instanceof ApiError ? (save.error.details.client as { name: string } | undefined) : undefined
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }

  return (
    <Modal open size={client ? 'xl' : 'md'} onOpenChange={(o) => !o && onClose()} title={client ? client.name : 'Novo cliente'}
      description={client ? undefined : 'Só o nome é obrigatório. O resto ajuda a avisar e a chamar no painel.'}
      footer={canEdit ? <><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button type="submit" form="client-form" loading={save.isPending}>{client ? 'Salvar' : 'Cadastrar'}</Button></> : undefined}>
      <div className={cx('grid gap-6', client && 'lg:grid-cols-2')}>
        <form id="client-form" onSubmit={submit} className="flex flex-col gap-[calc(var(--gap)*1.5)]">
          <ErrorAlert error={save.error} />
          {existing && <p className="text-sm text-muted">Cadastro existente: <strong className="text-ink">{existing.name}</strong>.</p>}
          <TextField label="Nome" required autoFocus={!client} disabled={!canEdit} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} error={errors.name} />
          <TextField label="Nome de exibição (aparece no painel)" maxLength={20} placeholder="Como quer ser chamado na TV?" disabled={!canEdit} value={form.display_name}
            onChange={(e) => setForm({ ...form, display_name: e.target.value })} error={errors.display_name} hint="Opcional. Vazio: primeiro nome + inicial do sobrenome." />
          <TextField label="Celular" type="tel" inputMode="tel" placeholder="(27) 99999-8888" disabled={!canEdit} value={form.phone}
            onChange={(e) => setForm({ ...form, phone: e.target.value })} error={errors.phone} />
          <TextField label="E-mail (opcional)" type="email" disabled={!canEdit} value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} error={errors.email}
            hint="Telefone e e-mail ficam guardados cifrados e só aparecem para quem atende a recepção." />
        </form>
        {client && <div className="flex flex-col gap-6">
        {client && <ClientPhotoTv orgId={orgId} client={history.data?.data ?? client} canEdit={canEdit}
          onChanged={() => void qc.invalidateQueries({ queryKey: ['client', orgId, client.id] })} />}
        {client && (
          <section className="flex flex-col gap-2">
            <h3 className="font-semibold text-ink">Últimos agendamentos</h3>
            {history.isPending ? <Loading /> : (history.data?.meta.recent_appointments.length ?? 0) === 0 ? <p className="text-sm text-muted">Nenhum ainda.</p> : (
              <ul className="flex flex-col gap-2">
                {history.data!.meta.recent_appointments.map((a) => (
                  <li key={a.id} className="rounded-xl border border-line p-3">
                    <p className="flex items-center justify-between gap-2 font-medium text-ink">{a.when_label}
                      <Badge tone={a.status === 'cancelled' ? 'danger' : 'brand'}>{a.status_label}</Badge></p>
                    <p className="text-sm text-muted">{a.services.map((s) => s.name).join(' + ')} · {a.professional.name} · {a.unit.name}</p>
                  </li>
                ))}
              </ul>
            )}
          </section>
        )}
        </div>}
      </div>
    </Modal>
  )
}
