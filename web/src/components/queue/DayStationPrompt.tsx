import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Armchair, Check } from 'lucide-react'
import { useState } from 'react'
import { api } from '../../api/client'
import type { DayStation } from '../../api/types'
import { cx } from '../../lib/cx'
import { Modal } from '../overlay'
import { Button, ErrorAlert } from '../ui'

/**
 * "Em qual cadeira você está hoje?" (1.13, D4). Quem decide se pergunta é o servidor (`needs_choice`);
 * "Agora não" só esconde o aviso nesta aba até o dia seguinte.
 */
export function DayStationPrompt({ orgId, unitId }: { orgId: string; unitId: string | undefined }) {
  const client = useQueryClient()
  const key = ['day-station', orgId, unitId]
  const info = useQuery({
    queryKey: key, enabled: !!unitId,
    queryFn: () => api.get<{ data: DayStation | null }>(`/organizations/${orgId}/queue/day-station?unit_id=${unitId}`),
  })
  const data = info.data?.data
  const [today] = useState(() => new Date().toDateString())
  const dismissKey = `day-station-skip:${unitId}:${today}`
  const [skipped, setSkipped] = useState(() => !!sessionStorage.getItem(dismissKey))
  const [picked, setPicked] = useState<string | null>(null)
  const open = !!data?.needs_choice && !skipped

  const save = useMutation({
    mutationFn: (stationId: string) => api.put<{ data: DayStation }>(`/organizations/${orgId}/queue/day-station`, { unit_id: unitId, station_id: stationId }),
    onSuccess: (res) => {
      client.setQueryData(key, res)
      void client.invalidateQueries({ queryKey: ['queue', orgId] })
    },
  })
  if (!data) return null
  const choice = picked ?? data.suggested_station_id
  const skip = () => { sessionStorage.setItem(dismissKey, '1'); setSkipped(true) }

  return (
    <Modal open={open} onOpenChange={(o) => { if (!o) skip() }} title="Em qual cadeira você está hoje?"
      description="A TV mostra essa cadeira quando você chamar um cliente.">
      <div className="flex flex-col gap-4">
        <ErrorAlert error={save.error} />
        <div role="radiogroup" aria-label="Cadeira" className="grid grid-cols-2 gap-2">
          {data.stations.map((s) => (
            <button key={s.id} type="button" role="radio" aria-checked={choice === s.id} onClick={() => setPicked(s.id)}
              className={cx('flex min-h-16 items-center gap-2 rounded-2xl border px-3 py-2 text-left transition',
                choice === s.id ? 'border-brand bg-brand-soft text-ink ring-2 ring-brand' : 'border-line bg-surface text-ink hover:bg-surface-2')}>
              <Armchair className="size-5 shrink-0 text-brand-text" aria-hidden />
              <span className="min-w-0 flex-1">
                <span className="block truncate font-semibold">{s.name}</span>
                {s.sector && <span className="block truncate text-xs text-muted">{s.sector}</span>}
              </span>
              {choice === s.id && <Check className="size-4 text-brand-text" aria-hidden />}
            </button>
          ))}
        </div>
        {choice && choice === data.suggested_station_id && !picked && <p className="text-sm text-muted">Já marcamos a última cadeira que você usou.</p>}
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={skip}>Agora não</Button>
          <Button disabled={!choice} loading={save.isPending} onClick={() => choice && save.mutate(choice)}>Confirmar</Button>
        </div>
      </div>
    </Modal>
  )
}
