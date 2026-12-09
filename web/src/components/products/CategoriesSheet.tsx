import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Pencil, Plus } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../../api/client'
import type { ProductCategory } from '../../api/types'
import { errorMessage } from '../../lib/errors'
import { Sheet } from '../overlay'
import { Badge, Button, ErrorAlert, Loading, TextField } from '../ui'

/** Categorias de produto da barbearia (1.20b): criar, renomear e desativar. Regras no servidor. */
export function CategoriesSheet({ orgId, onClose, onChanged }: { orgId: string; onClose: () => void; onChanged: () => void }) {
  const client = useQueryClient()
  const key = ['product-categories', orgId]
  const list = useQuery({ queryKey: key, queryFn: () => api.get<{ data: ProductCategory[] }>(`/organizations/${orgId}/product-categories`).then((r) => r.data) })
  const [name, setName] = useState('')
  const [editing, setEditing] = useState<{ id: string; name: string } | null>(null)
  const done = (msg: string) => { void client.invalidateQueries({ queryKey: key }); onChanged(); toast.success(msg) }
  const create = useMutation({
    mutationFn: () => api.post(`/organizations/${orgId}/product-categories`, { name }),
    onSuccess: () => { setName(''); done('Categoria criada.') },
  })
  const update = useMutation({
    mutationFn: (v: { id: string; name?: string; status?: string }) => api.patch(`/organizations/${orgId}/product-categories/${v.id}`, { name: v.name, status: v.status }),
    onSuccess: () => { setEditing(null); done('Categoria salva.') },
    onError: (e) => toast.error(errorMessage(e)),
  })
  const createError = create.error instanceof ApiError ? create.error : null
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title="Categorias de produto" description="Para separar o que é bar, loja e insumo. Desativar não tira os produtos da categoria.">
      <div className="flex flex-col gap-5">
        <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); create.mutate() }}>
          <TextField className="flex-1" label="Nova categoria" maxLength={40} value={name} placeholder="Ex.: Cosméticos" error={createError?.fields.name}
            onChange={(e) => setName(e.target.value)} />
          <Button type="submit" icon={<Plus className="size-4" aria-hidden />} loading={create.isPending} disabled={name.trim().length < 2}>Criar</Button>
        </form>
        {createError && Object.keys(createError.fields).length === 0 && <ErrorAlert error={createError} />}
        {list.isPending ? <Loading /> : list.error ? <ErrorAlert error={list.error} /> : (
          <ul className="divide-y divide-line rounded-2xl border border-line">
            {list.data.map((c) => (
              <li key={c.id} className="flex items-center gap-2 p-3">
                {editing?.id === c.id ? (
                  <form className="flex flex-1 items-end gap-2" onSubmit={(e) => { e.preventDefault(); update.mutate({ id: c.id, name: editing.name }) }}>
                    <TextField className="flex-1" label="Nome" maxLength={40} autoFocus value={editing.name} onChange={(e) => setEditing({ id: c.id, name: e.target.value })} />
                    <Button type="submit" size="icon" aria-label="Salvar nome" loading={update.isPending}><Check className="size-4" /></Button>
                  </form>
                ) : (
                  <>
                    <div className="min-w-0 flex-1">
                      <p className={c.status === 'active' ? 'font-medium text-ink' : 'font-medium text-muted line-through'}>{c.name}</p>
                      <p className="text-xs text-muted">{c.products === 1 ? '1 produto ativo' : `${c.products} produtos ativos`}</p>
                    </div>
                    {c.status === 'inactive' && <Badge>Desativada</Badge>}
                    <Button size="icon" variant="ghost" aria-label={`Renomear ${c.name}`} onClick={() => setEditing({ id: c.id, name: c.name })}><Pencil className="size-4" /></Button>
                    <Button size="sm" variant="ghost" onClick={() => update.mutate({ id: c.id, status: c.status === 'active' ? 'inactive' : 'active' })}>
                      {c.status === 'active' ? 'Desativar' : 'Reativar'}
                    </Button>
                  </>
                )}
              </li>
            ))}
          </ul>
        )}
      </div>
    </Sheet>
  )
}
