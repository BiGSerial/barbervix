import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Camera, Trash2 } from 'lucide-react'
import { type ChangeEvent, useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../api/client'
import type { Client } from '../api/types'
import { useBlobImage } from '../lib/blobImage'
import { useConfirm } from './overlay'
import { Button } from './ui'

/**
 * Foto do cliente no painel da TV (1.35). Só com a autorização do cliente, marcada aqui por quem
 * cadastra; o servidor recusa sem ela e registra quem e quando. Remover retira a autorização.
 */
export function ClientPhotoTv({ orgId, client, canEdit, onChanged }: { orgId: string; client: Client; canEdit: boolean; onChanged: (c: Client) => void }) {
  const qc = useQueryClient()
  const [consent, setConsent] = useState(false)
  const photo = useBlobImage(client.photo ? `/organizations/${orgId}/clients/${client.id}/photo?v=${client.photo.version ?? 0}` : null)
  const initials = (client.display_name || client.name).split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]?.toUpperCase()).join('')
  const done = (c: Client, msg: string) => { onChanged(c); setConsent(false); void qc.invalidateQueries({ queryKey: ['clients', orgId] }); toast.success(msg) }

  const upload = useMutation({
    mutationFn: (file: File) => {
      const data = new FormData()
      data.append('photo', file)
      data.append('consent', '1')
      return api.upload<{ data: Client }>(`/organizations/${orgId}/clients/${client.id}/photo`, data)
    },
    onSuccess: (r) => done(r.data, 'Foto salva. Ela aparece no painel quando o cliente for chamado.'),
    onError: (e) => toast.error(e instanceof ApiError ? e.message : 'Não foi possível salvar a foto.'),
  })
  const remove = useMutation({
    mutationFn: () => api.delete<{ data: Client }>(`/organizations/${orgId}/clients/${client.id}/photo`),
    onSuccess: (r) => done(r.data, 'Foto removida e autorização retirada.'),
  })
  const [confirm, confirmElement] = useConfirm()
  const askRemove = async () => {
    if (await confirm({ title: 'Remover a foto do cliente?', confirmLabel: 'Remover foto',
      description: 'A foto é apagada na hora e a autorização é retirada. O painel volta a mostrar as iniciais. Para usar foto de novo, é preciso enviar outra e marcar a autorização outra vez.' })) remove.mutate()
  }
  const pick = (e: ChangeEvent<HTMLInputElement>) => { const f = e.target.files?.[0]; if (f) upload.mutate(f); e.target.value = '' }

  return (
    <section className="flex flex-col gap-3 rounded-2xl border border-line p-4">
      {confirmElement}
      <div className="flex items-center gap-4">
        <span className="grid size-16 shrink-0 place-items-center overflow-hidden rounded-full bg-surface-2 text-lg font-bold text-muted">
          {photo ? <img src={photo} alt="" className="size-full object-cover" /> : initials}
        </span>
        <div className="min-w-0 flex-1">
          <h3 className="font-semibold text-ink">Foto no painel da TV</h3>
          <p className="text-sm text-muted">{client.photo ? client.photo.consent_label : 'Sem foto: o painel mostra as iniciais.'}</p>
        </div>
      </div>
      {canEdit && (client.photo ? (
        <div className="flex flex-wrap gap-2">
          <label className={`inline-flex min-h-9 items-center gap-2 rounded-xl border border-line px-3 text-sm font-medium ${consent ? 'cursor-pointer text-ink hover:bg-surface-2' : 'cursor-not-allowed text-muted opacity-60'}`}>
            <Camera className="size-4" aria-hidden /> {upload.isPending ? 'Enviando…' : 'Trocar foto'}
            <input type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" disabled={!consent} onChange={pick} />
          </label>
          <Button variant="ghost" size="sm" icon={<Trash2 className="size-4" aria-hidden />} loading={remove.isPending} onClick={() => void askRemove()}>Remover foto</Button>
          {!consent && <p className="w-full text-xs text-muted">Para trocar, confirme a autorização abaixo.</p>}
          <Consent checked={consent} onChange={setConsent} />
        </div>
      ) : (
        <div className="flex flex-col gap-2">
          <Consent checked={consent} onChange={setConsent} />
          <label className={`inline-flex min-h-9 w-fit items-center gap-2 rounded-xl border border-line px-3 text-sm font-medium ${consent ? 'cursor-pointer text-ink hover:bg-surface-2' : 'cursor-not-allowed text-muted opacity-60'}`}>
            <Camera className="size-4" aria-hidden /> {upload.isPending ? 'Enviando…' : 'Escolher foto'}
            <input type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" disabled={!consent || upload.isPending} onChange={pick} />
          </label>
        </div>
      ))}
    </section>
  )
}

function Consent({ checked, onChange }: { checked: boolean; onChange: (v: boolean) => void }) {
  return (
    <label className="flex w-full items-start gap-2 text-sm text-ink">
      <input type="checkbox" className="mt-0.5 size-4 accent-[var(--color-brand)]" checked={checked} onChange={(e) => onChange(e.target.checked)} />
      <span>O cliente autorizou mostrar a foto dele no painel da TV, junto com o nome, quando for chamado. Ele pode pedir para tirar a qualquer momento.</span>
    </label>
  )
}
