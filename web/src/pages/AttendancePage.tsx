import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Timer } from 'lucide-react'
import { useState } from 'react'
import { api } from '../api/client'
import { useCurrentOrg } from '../auth/session'
import { Button, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, SelectField, TextField } from '../components/ui'
import { Stat } from '../components/erp/common'
import { cx } from '../lib/cx'
import { useDocumentTitle } from '../lib/hooks'

type Stats = { count: number; avg: number | null; median: number | null; p90: number | null }
type Report = {
  data: {
    target_minutes: number
    totals: { visits: number; done: number; missed: number; left: number; wait_to_call: Stats; wait_to_start: Stats; duration: Stats; within_target: string | null }
    services: ({ name: string; count: number } & Stats)[]
    professionals: { name: string; count: number; minutes_in_service: number; duration: Stats; wait: Stats }[]
    days: { date: string; done: number; wait: Stats; within_target: string | null }[]
  }
  meta: { units: { id: string; name: string }[]; unit_id: string; from: string; to: string; can_set_target: boolean }
}

const min = (v: number | null) => (v === null ? '—' : `${v} min`)

/** Relatório de atendimento (1.26): espera e duração calculadas no servidor; a tela só escolhe unidade e período. */
export function AttendancePage() {
  const org = useCurrentOrg()!
  useDocumentTitle('Atendimento')
  const qc = useQueryClient()
  const [unitId, setUnitId] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [target, setTarget] = useState('')
  const params = new URLSearchParams(Object.entries({ unit_id: unitId, from, to }).filter(([, v]) => v !== ''))
  const report = useQuery({
    queryKey: ['attendance', org.id, unitId, from, to],
    queryFn: () => api.get<Report>(`/organizations/${org.id}/reports/attendance?${params}`),
    placeholderData: keepPreviousData,
  })
  const save = useMutation({
    mutationFn: () => api.put(`/organizations/${org.id}/reports/attendance/target`, { unit_id: report.data!.meta.unit_id, minutes: Number(target) }),
    onSuccess: () => { setTarget(''); void qc.invalidateQueries({ queryKey: ['attendance', org.id] }) },
  })
  const r = report.data?.data
  const m = report.data?.meta

  return (
    <>
      <PageHeader title="Atendimento" description="Quanto o cliente espera e quanto dura cada atendimento. Mediana e percentil 90 para que casos isolados não distorçam a leitura." />
      <div className="mb-5 grid gap-3 sm:grid-cols-3">
        <SelectField label="Unidade" value={unitId || m?.unit_id || ''} onChange={(e) => setUnitId(e.target.value)}>
          {(m?.units ?? []).map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
        </SelectField>
        <TextField label="De" type="date" value={from || m?.from || ''} onChange={(e) => setFrom(e.target.value)} />
        <TextField label="Até" type="date" value={to || m?.to || ''} onChange={(e) => setTo(e.target.value)} />
      </div>
      <ErrorAlert error={report.error ?? save.error} className="mb-4" />
      {report.isPending ? <ListSkeleton /> : r && (
        r.totals.visits === 0
          ? <EmptyState icon={<Timer className="size-6" />} title="Nenhum atendimento no período" description="Escolha outro período ou outra unidade." />
          : (
            <div className="flex flex-col gap-6">
              <div className="grid gap-3 grid-cols-[repeat(auto-fit,minmax(11rem,1fr))]">
                <Stat label="Chegadas" value={String(r.totals.visits)} hint={`${r.totals.done} atendidos · ${r.totals.missed} não compareceram à chamada · ${r.totals.left} desistiram`} />
                <Stat label="Espera até a chamada" value={min(r.totals.wait_to_call.median)} hint={`mediana · 90% até ${min(r.totals.wait_to_call.p90)}`} />
                <Stat label="Espera até o início" value={min(r.totals.wait_to_start.median)} hint={`mediana · 90% até ${min(r.totals.wait_to_start.p90)}`} />
                <Stat label="Duração" value={min(r.totals.duration.median)} hint={`mediana · média ${min(r.totals.duration.avg)}`} />
                <Stat label={`Dentro da meta (${r.target_minutes} min)`} value={r.totals.within_target ?? '—'} />
                {m?.can_set_target && (
                  <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
                    <TextField label="Nova meta (min)" type="number" min={1} max={240} value={target} onChange={(e) => setTarget(e.target.value)} />
                    <Button type="submit" variant="secondary" disabled={target === '' || save.isPending}>Salvar</Button>
                  </form>
                )}
              </div>
              <Table title="Duração por serviço" head={['Serviço', 'Atendimentos', 'Mediana', '90% até', 'Média']}
                rows={r.services.map((s) => [s.name, String(s.count), min(s.median), min(s.p90), min(s.avg)])} />
              <Table title="Por profissional" head={['Profissional', 'Atendimentos', 'Tempo atendendo', 'Duração (mediana)', 'Espera do cliente (mediana)']}
                rows={r.professionals.map((p) => [p.name, String(p.count), `${Math.floor(p.minutes_in_service / 60)}h${String(p.minutes_in_service % 60).padStart(2, '0')}`, min(p.duration.median), min(p.wait.median)])} />
              <Table title="Por dia" head={['Dia', 'Atendidos', 'Espera (mediana)', '90% até', 'Dentro da meta']}
                rows={r.days.map((d) => [d.date, String(d.done), min(d.wait.median), min(d.wait.p90), d.within_target ?? '—'])} />
            </div>
          )
      )}
    </>
  )
}

function Table({ title, head, rows }: { title: string; head: string[]; rows: string[][] }) {
  return (
    <Card className="overflow-x-auto p-0">
      <table className="w-full min-w-[36rem] text-sm">
        <caption className="px-4 pt-3 text-left font-semibold text-ink">{title}</caption>
        <thead><tr className="border-b border-line text-muted">{head.map((h, i) => <th key={h} scope="col" className={cx('px-4 py-2 font-medium', i === 0 ? 'text-left' : 'text-right')}>{h}</th>)}</tr></thead>
        <tbody>
          {rows.length === 0 ? <tr><td colSpan={head.length} className="px-4 py-3 text-muted">Sem dados no período.</td></tr> : rows.map((r, i) => (
            <tr key={`${r[0]}-${i}`} className="border-b border-line last:border-0">
              {r.map((c, j) => <td key={`${head[j]}-${i}`} className={cx('px-4 py-2 text-ink', j > 0 && 'text-right tabular-nums')}>{c}</td>)}
            </tr>
          ))}
        </tbody>
      </table>
    </Card>
  )
}
