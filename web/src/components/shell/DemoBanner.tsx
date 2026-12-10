import { useMutation, useQueryClient } from '@tanstack/react-query'
import { FlaskConical, RotateCcw } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../api/client'
import type { MeOrganization } from '../../api/types'
import { fieldErrors } from '../../lib/errors'
import { Modal } from '../overlay'
import { Button, ErrorAlert, TextField } from '../ui'

/** Barbearia de demonstração (S4): aviso fixo e, para o proprietário, "Restaurar demonstração". */
export function DemoBanner({ org }: { org: MeOrganization }) {
  const client = useQueryClient()
  const [open, setOpen] = useState(false)
  const [password, setPassword] = useState('')
  const restore = useMutation({
    mutationFn: () => api.post(`/organizations/${org.id}/demo/restore`, { password }),
    onSuccess: async () => {
      setOpen(false)
      setPassword('')
      await client.invalidateQueries() // tudo mudou: agenda, fila, caixa, equipe…
      toast.success('Demonstração restaurada com os dados de hoje.')
    },
  })
  if (!org.demo) return null
  const restoredAt = org.demo.restored_at ? new Date(org.demo.restored_at) : null
  const errs = fieldErrors(restore.error)

  return (
    <div role="note" className="mb-4 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl border border-dashed border-brand-text/40 bg-brand-soft p-3 text-sm text-ink">
      <FlaskConical className="size-4 shrink-0 text-brand-text" aria-hidden />
      <span className="min-w-0 flex-1 basis-48">
        <strong>Barbearia de demonstração.</strong> Dados fictícios
        {restoredAt && <> · restaurada em {restoredAt.toLocaleDateString('pt-BR')} às {restoredAt.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}</>}
      </span>
      {org.demo.can_restore && (
        <Button size="sm" variant="secondary" icon={<RotateCcw className="size-4" />} onClick={() => setOpen(true)}>Restaurar demonstração</Button>
      )}
      <Modal open={open} onOpenChange={(o) => { if (!restore.isPending) setOpen(o) }} title="Restaurar demonstração"
        description="Apaga tudo o que foi feito aqui e recria a barbearia com os dados de hoje: agenda, fila, caixa e duas semanas de histórico.">
        <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); restore.mutate() }}>
          <TextField label="Sua senha" type="password" autoComplete="current-password" value={password} required autoFocus
            onChange={(e) => setPassword(e.target.value)} error={errs.password} hint="Para confirmar que é você." />
          {restore.error && !errs.password && <ErrorAlert error={restore.error} />}
          {restore.isPending && <p role="status" className="text-sm text-muted">Restaurando… isso leva alguns segundos.</p>}
          <div className="flex justify-end gap-2">
            <Button type="button" variant="secondary" disabled={restore.isPending} onClick={() => setOpen(false)}>Cancelar</Button>
            <Button type="submit" variant="danger" loading={restore.isPending}>Restaurar</Button>
          </div>
        </form>
      </Modal>
    </div>
  )
}
