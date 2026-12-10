import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Download, FileText, Paperclip } from 'lucide-react'
import { useRef, useState } from 'react'
import { api } from '../../api/client'
import { Badge, Button, ErrorAlert, ListSkeleton, SelectField, TextField } from '../ui'
import { ReasonModal } from './common'

type Doc = {
  id: string; kind: string; kind_label: string; title: string; file_name: string; size_label: string; sha256: string
  competence_label: string | null; retention_label: string; uploaded_by: string | null; created_label: string
  discarded: boolean; discard_reason: string | null; download_url: string; allowed_actions: ('download' | 'discard')[]
}
type Res = { data: Doc[]; meta: { kinds: { value: string; label: string }[]; max_mb: number; accept: string; can_upload: boolean } }

/**
 * Comprovantes e documentos (1.27). Lista, anexa e descarta; o servidor valida o arquivo pelo conteúdo,
 * decide quem vê e registra cada download. Nada fica guardado no aparelho (sem cache offline).
 */
export function DocumentsPanel({ orgId, attachableType, attachableId, unitId, month, compact }: {
  orgId: string; attachableType?: string; attachableId?: string; unitId?: string; month?: string; compact?: boolean
}) {
  const qc = useQueryClient()
  const params = new URLSearchParams(Object.entries({ attachable_type: attachableType ?? '', attachable_id: attachableId ?? '', unit_id: unitId ?? '', month: month ?? '' }).filter(([, v]) => v !== ''))
  const key = ['documents', orgId, params.toString()]
  const q = useQuery({ queryKey: key, queryFn: () => api.get<Res>(`/organizations/${orgId}/documents?${params}`) })
  const [kind, setKind] = useState('receipt')
  const [title, setTitle] = useState('')
  const [discarding, setDiscarding] = useState<Doc | null>(null)
  const input = useRef<HTMLInputElement>(null)
  const upload = useMutation({
    mutationFn: (file: File) => {
      const form = new FormData()
      form.append('file', file)
      form.append('kind', kind)
      if (title) form.append('title', title)
      if (attachableType && attachableId) { form.append('attachable_type', attachableType); form.append('attachable_id', attachableId) }
      if (!attachableType && unitId) form.append('unit_id', unitId)
      if (month) form.append('competence', month)
      return api.upload(`/organizations/${orgId}/documents`, form)
    },
    onSuccess: () => { setTitle(''); if (input.current) input.current.value = ''; void qc.invalidateQueries({ queryKey: ['documents', orgId] }) },
  })
  const meta = q.data?.meta

  return (
    <section className="flex flex-col gap-3" aria-label="Comprovantes e documentos">
      {compact && <h3 className="flex items-center gap-2 font-semibold text-ink"><Paperclip className="size-4" aria-hidden />Comprovantes</h3>}
      {q.error && <ErrorAlert error={q.error} />}
      {meta?.can_upload && (
        <div className="grid gap-2 sm:grid-cols-[10rem_1fr_auto] sm:items-end">
          <SelectField label="Tipo" value={kind} onChange={(e) => setKind(e.target.value)}>
            {meta.kinds.map((k) => <option key={k.value} value={k.value}>{k.label}</option>)}
          </SelectField>
          <TextField label="Título (opcional)" value={title} maxLength={120} onChange={(e) => setTitle(e.target.value)} hint="Não escreva CPF ou CNPJ no título." />
          <div>
            <input ref={input} type="file" accept={meta.accept} className="sr-only" id={`doc-${attachableId ?? 'geral'}`}
              onChange={(e) => { const f = e.target.files?.[0]; if (f) upload.mutate(f) }} />
            <Button type="button" variant="secondary" icon={<Paperclip className="size-4" aria-hidden />} loading={upload.isPending} onClick={() => input.current?.click()}>Anexar arquivo</Button>
          </div>
          <p className="text-xs text-muted sm:col-span-3">PDF, imagem, XML, OFX, CSV, TXT ou XLSX, até {meta.max_mb} MB. O tipo é conferido pelo conteúdo.</p>
        </div>
      )}
      {upload.error && <ErrorAlert error={upload.error} />}
      {q.isPending ? <ListSkeleton /> : (q.data?.data.length ?? 0) === 0 ? <p className="text-sm text-muted">Nenhum documento anexado.</p> : (
        <ul className="divide-y divide-line rounded-xl border border-line">
          {q.data!.data.map((d) => (
            <li key={d.id} className="flex flex-wrap items-center gap-3 p-3 text-sm">
              <FileText className="size-5 text-muted" aria-hidden />
              <div className="min-w-0 flex-1">
                <p className="truncate font-medium text-ink">{d.title} <Badge tone="neutral">{d.kind_label}</Badge></p>
                <p className="text-xs text-muted">{d.file_name} · {d.size_label} · enviado {d.created_label}{d.uploaded_by ? ` por ${d.uploaded_by}` : ''} · guardado até {d.retention_label}</p>
                <p className="truncate font-mono text-[11px] text-muted" title="Resumo SHA-256 do arquivo">SHA-256 {d.sha256}</p>
              </div>
              <a href={d.download_url} download className="inline-flex min-h-[var(--control-h)] items-center gap-1 rounded-xl border border-line px-3 font-medium text-ink hover:bg-surface-2">
                <Download className="size-4" aria-hidden />Baixar
              </a>
              {d.allowed_actions.includes('discard') && <Button variant="ghost" onClick={() => setDiscarding(d)}>Descartar</Button>}
            </li>
          ))}
        </ul>
      )}
      {discarding && (
        <ReasonModal title={`Descartar ${discarding.title}`} confirmLabel="Descartar"
          description={'Sai da lista na hora; o arquivo é removido definitivamente após 30 dias. O motivo fica no histórico.'}
          onConfirm={(reason) => api.post(`/organizations/${orgId}/documents/${discarding.id}/discard`, { reason }).then(() => qc.invalidateQueries({ queryKey: ['documents', orgId] }))}
          onClose={() => setDiscarding(null)} />
      )}
    </section>
  )
}
