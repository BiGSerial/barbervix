import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { api } from '../api/client'
import type { AuditEntry, Paginated } from '../api/types'
import { useCurrentOrg } from '../components/Layout'
import { Button, ErrorAlert, Loading, PageHeader, TextField } from '../components/ui'

const ACTION_LABELS: Record<string, string> = {
  'organization.created': 'Organização criada',
  'unit.created': 'Unidade criada',
  'unit.updated': 'Unidade alterada',
  'member.created': 'Pessoa adicionada à equipe',
  'member.updated': 'Acesso alterado',
  'member.disabled': 'Acesso desativado',
  'member.active': 'Acesso reativado',
}

const formatValues = (values: Record<string, unknown> | null) =>
  values ? Object.entries(values).map(([k, v]) => `${k}: ${JSON.stringify(v)}`).join(' · ') : '—'

export function AuditPage() {
  const org = useCurrentOrg()!
  const [page, setPage] = useState(1)
  const [action, setAction] = useState('')

  const logs = useQuery({
    queryKey: ['audit', org.id, page, action],
    queryFn: () =>
      api.get<Paginated<AuditEntry>>(`/organizations/${org.id}/audit-logs?page=${page}&action=${encodeURIComponent(action)}`),
  })

  return (
    <>
      <PageHeader title="Auditoria" />
      <div className="mb-4 max-w-xs">
        <TextField label="Filtrar por ação (ex.: unit., member.)" value={action} onChange={(e) => { setAction(e.target.value); setPage(1) }} />
      </div>
      {logs.isPending ? <Loading /> : logs.error ? <ErrorAlert error={logs.error} /> : (
        <>
          <ol className="flex flex-col gap-2">
            {logs.data.data.map((log) => (
              <li key={log.id} className="rounded-xl border bg-white p-3">
                <div className="flex flex-wrap justify-between gap-2">
                  <span className="font-medium">{ACTION_LABELS[log.action] ?? log.action}</span>
                  <time dateTime={log.created_at} className="text-sm text-gray-600">
                    {new Date(log.created_at).toLocaleString('pt-BR')}
                  </time>
                </div>
                <p className="text-sm text-gray-700">Por: {log.actor?.name ?? 'Sistema'}</p>
                {log.old_values && <p className="text-sm text-gray-700">Antes: {formatValues(log.old_values)}</p>}
                {log.new_values && <p className="text-sm text-gray-700">Depois: {formatValues(log.new_values)}</p>}
              </li>
            ))}
          </ol>
          <div className="mt-3 flex items-center gap-2">
            <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Anterior</Button>
            <span>Página {page} de {logs.data.meta.last_page}</span>
            <Button variant="secondary" disabled={page >= logs.data.meta.last_page} onClick={() => setPage(page + 1)}>Próxima</Button>
          </div>
        </>
      )}
    </>
  )
}
