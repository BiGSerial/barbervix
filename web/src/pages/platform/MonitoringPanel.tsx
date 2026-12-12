import { useQuery } from '@tanstack/react-query'
import { type ReactNode, useState } from 'react'
import { api } from '../../api/client'
import { ColumnChart } from '../../components/charts'
import { Badge, Card, ErrorAlert, ListSkeleton, Segmented } from '../../components/ui'
import { count } from './types'

/**
 * 1.40: monitoramento do sistema. Tudo vem pronto do servidor e é consultado a cada 5 segundos
 * enquanto a tela está aberta. Parte que o servidor não conseguiu medir aparece como "sem medida".
 */
type Window = '1h' | '24h' | '7d'
type Beat = { alive: boolean; last_seen: string | null }
type Monitoring = {
  generated_at: string
  requests: null | {
    per_minute: { minute: number; count: number; errors: number }[]
    last_5m: { count: number; per_minute: number; errors: number; error_rate: number; p50_ms: number | null; p95_ms: number | null; over_limit: boolean }
    by_organization: { id: string; name: string; count: number; errors: number }[]
  }
  services: null | {
    queue: { pending: number | null; failed_24h: number | null; failed_total: number | null }
    scheduler: Beat
    worker: Beat
    realtime: { configured: boolean; alive: boolean | null; connections: number | null }
  }
  server: null | {
    cpu: { load_1m: number; load_5m: number; load_15m: number; cores: number | null; usage: number | null } | null
    memory: { total_bytes: number; available_bytes: number; used_bytes: number } | null
    disk: { kind: 'local'; total_bytes: number; free_bytes: number; used_bytes: number } | { kind: 'remote' } | null
    files_bytes: number | null
    files_measured_on: string | null
    database: { central_bytes: number; tenants_bytes: number; tenant_databases: number; total_bytes: number } | null
    redis: { used_bytes: number; max_bytes: number | null } | null
  }
  emails: null | {
    window: Window
    total: number
    by_status: Record<MailStatus, number>
    bounce_rate: number
    timing: { queue_p50_s: number | null; queue_p95_s: number | null; api_p50_ms: number | null; api_p95_ms: number | null; delivery_p50_s: number | null; delivery_p95_s: number | null }
    delivery_confirmation: boolean
    webhook_configured: boolean
    by_organization: { id: string | null; name: string; count: number; bounced: number; failed: number }[]
    recent: { id: string; kind: string; organization: string; status: MailStatus; attempts: number; requested_at: string; sent_at: string | null; send_ms: number | null; delivered_at: string | null; bounced_at: string | null; failed_at: string | null; detail: string | null }[]
  }
}
type MailStatus = 'requested' | 'sent' | 'delivered' | 'bounced' | 'failed'

const STATUS: Record<MailStatus, { label: string; tone: 'neutral' | 'success' | 'warn' | 'danger' | 'brand' }> = {
  requested: { label: 'Na fila', tone: 'neutral' },
  sent: { label: 'Aceito pelo provedor', tone: 'brand' },
  delivered: { label: 'Entregue', tone: 'success' },
  bounced: { label: 'Devolvido', tone: 'danger' },
  failed: { label: 'Falhou', tone: 'danger' },
}

const bytes = (n: number | null | undefined) => {
  if (n === null || n === undefined) return 'sem medida'
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  let v = n
  let i = 0
  while (v >= 1024 && i < units.length - 1) { v /= 1024; i++ }
  return `${v.toLocaleString('pt-BR', { maximumFractionDigits: v < 10 && i > 0 ? 1 : 0 })} ${units[i]}`
}
const pct = (n: number) => `${(n * 100).toLocaleString('pt-BR', { maximumFractionDigits: 1 })}%`
const ms = (n: number | null) => (n === null ? '—' : n >= 1000 ? `${(n / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} s` : `${n} ms`)
const secs = (n: number | null) => (n === null ? '—' : n >= 120 ? `${Math.round(n / 60)} min` : `${n} s`)
const time = (iso: string | null) => (iso ? new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '—')
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' }) : '—')

function Tile({ label, value, detail, alert }: { label: string; value: string; detail?: string; alert?: boolean }) {
  return (
    <Card className="p-4">
      <p className="text-xs text-muted">{label}</p>
      <p className={`mt-1 text-xl font-semibold tabular-nums ${alert ? 'text-danger' : 'text-ink'}`}>{value}</p>
      {detail && <p className="text-xs text-muted">{detail}</p>}
    </Card>
  )
}

function Section({ title, children, note }: { title: string; children: ReactNode; note?: string }) {
  return (
    <section className="flex flex-col gap-3">
      <h2 className="text-base font-semibold text-ink">{title}</h2>
      {children}
      {note && <p className="text-xs text-muted">{note}</p>}
    </section>
  )
}

function Alive({ label, beat }: { label: string; beat: Beat }) {
  return (
    <Card className="flex items-center justify-between gap-3 p-4">
      <div><p className="text-sm font-medium text-ink">{label}</p><p className="text-xs text-muted">Último sinal: {when(beat.last_seen)}</p></div>
      <Badge tone={beat.alive ? 'success' : 'danger'}>{beat.alive ? 'Funcionando' : 'Parado'}</Badge>
    </Card>
  )
}

export function MonitoringPanel() {
  const [window, setWindow] = useState<Window>('24h')
  const q = useQuery({
    queryKey: ['platform', 'monitoring', window],
    queryFn: () => api.get<{ data: Monitoring }>(`/platform/monitoring?window=${window}`),
    refetchInterval: 5000,
    refetchIntervalInBackground: false,
  })
  if (q.isPending) return <ListSkeleton />
  if (q.isError) return <ErrorAlert error={q.error} />
  const d = q.data.data
  const r = d.requests
  const s = d.services
  const sv = d.server
  const e = d.emails

  return (
    <div className="flex flex-col gap-7">
      <p className="text-xs text-muted">Atualiza sozinho a cada 5 segundos · medido às {time(d.generated_at)}</p>

      <Section title="Requisições" note="Últimos 5 minutos. Os tempos são aproximados (faixa em que caem). Só contagens: nada de quem acessou.">
        {r === null ? <p className="text-sm text-muted">Sem medida agora.</p> : <>
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <Tile label="Por minuto" value={r.last_5m.per_minute.toLocaleString('pt-BR')} detail={`${count(r.last_5m.count)} em 5 min`} />
            <Tile label="Tempo típico (mediana)" value={r.last_5m.p50_ms === null ? '—' : `até ${ms(r.last_5m.p50_ms)}`} />
            <Tile label="Mais lentas (p95)" value={r.last_5m.p95_ms === null ? '—' : r.last_5m.over_limit ? `acima de ${ms(r.last_5m.p95_ms)}` : `até ${ms(r.last_5m.p95_ms)}`} alert={r.last_5m.over_limit} />
            <Tile label="Erros do servidor (5xx)" value={count(r.last_5m.errors)} detail={pct(r.last_5m.error_rate)} alert={r.last_5m.errors > 0} />
          </div>
          <Card className="p-4">
            <h3 className="mb-2 text-sm font-semibold text-ink">Requisições por minuto (últimos 30 minutos)</h3>
            <ColumnChart title="Requisições por minuto" emptyText="Nenhuma requisição nos últimos 30 minutos." data={r.per_minute.map((m) => ({
              key: String(m.minute), label: time(new Date(m.minute * 1000).toISOString()).slice(0, 5), value: m.count,
              valueLabel: `${count(m.count)} requisições`, detail: m.errors > 0 ? `${count(m.errors)} com erro` : undefined,
            }))} />
          </Card>
          {r.by_organization.length > 0 && (
            <Card className="p-4">
              <h3 className="mb-2 text-sm font-semibold text-ink">Barbearias com mais requisições (5 min)</h3>
              <ul className="divide-y divide-line text-sm">
                {r.by_organization.map((o) => (
                  <li key={o.id} className="flex justify-between gap-3 py-2"><span className="text-ink">{o.name}</span>
                    <span className="tabular-nums text-muted">{count(o.count)}{o.errors > 0 && <span className="text-danger"> · {count(o.errors)} erros</span>}</span></li>
                ))}
              </ul>
            </Card>
          )}
        </>}
      </Section>

      <Section title="Fila e serviços">
        {s === null ? <p className="text-sm text-muted">Sem medida agora.</p> : <>
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-3">
            <Tile label="Tarefas na fila" value={s.queue.pending === null ? 'sem medida' : count(s.queue.pending)} detail="e-mails e tarefas esperando" alert={(s.queue.pending ?? 0) > 100} />
            <Tile label="Falharam (24 h)" value={s.queue.failed_24h === null ? 'sem medida' : count(s.queue.failed_24h)} detail={s.queue.failed_total === null ? undefined : `${count(s.queue.failed_total)} guardadas no total`} alert={(s.queue.failed_24h ?? 0) > 0} />
            <Tile label="Conexões em tempo real" value={s.realtime.connections === null ? '—' : count(s.realtime.connections)} detail="telas de fila, agenda e TV abertas" />
          </div>
          <div className="grid gap-3 lg:grid-cols-3">
            <Alive label="Worker da fila" beat={s.worker} />
            <Alive label="Agendador" beat={s.scheduler} />
            <Card className="flex items-center justify-between gap-3 p-4">
              <div><p className="text-sm font-medium text-ink">Tempo real (Reverb)</p><p className="text-xs text-muted">{s.realtime.configured ? 'Consultado agora' : 'Não configurado neste ambiente'}</p></div>
              <Badge tone={!s.realtime.configured ? 'neutral' : s.realtime.alive ? 'success' : 'danger'}>{!s.realtime.configured ? 'Desligado' : s.realtime.alive ? 'Funcionando' : 'Sem resposta'}</Badge>
            </Card>
          </div>
        </>}
      </Section>

      <Section title="Servidor" note="Carga, memória e disco são da máquina onde o sistema roda. Arquivos: soma medida uma vez por dia por barbearia.">
        {sv === null ? <p className="text-sm text-muted">Sem medida agora.</p> : (
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-3">
            <Tile label="Processador" value={sv.cpu?.usage == null ? (sv.cpu ? sv.cpu.load_1m.toLocaleString('pt-BR') : 'sem medida') : pct(sv.cpu.usage)}
              detail={sv.cpu ? `carga ${sv.cpu.load_1m} / ${sv.cpu.load_5m} / ${sv.cpu.load_15m}${sv.cpu.cores ? ` · ${sv.cpu.cores} núcleos` : ''}` : undefined} alert={(sv.cpu?.usage ?? 0) >= 0.9} />
            <Tile label="Memória" value={sv.memory ? `${bytes(sv.memory.used_bytes)} de ${bytes(sv.memory.total_bytes)}` : 'sem medida'}
              detail={sv.memory ? `${bytes(sv.memory.available_bytes)} livres` : undefined} alert={!!sv.memory && sv.memory.available_bytes / sv.memory.total_bytes < 0.1} />
            <Tile label="Disco" value={sv.disk === null ? 'sem medida' : sv.disk.kind === 'remote' ? 'externo' : `${bytes(sv.disk.used_bytes)} de ${bytes(sv.disk.total_bytes)}`}
              detail={sv.disk && sv.disk.kind === 'local' ? `${bytes(sv.disk.free_bytes)} livres` : undefined} alert={!!sv.disk && sv.disk.kind === 'local' && sv.disk.free_bytes / sv.disk.total_bytes < 0.1} />
            <Tile label="Arquivos das barbearias" value={bytes(sv.files_bytes)} detail={sv.files_measured_on ? `medido em ${new Date(`${sv.files_measured_on}T12:00:00`).toLocaleDateString('pt-BR')}` : 'ainda não medido'} />
            <Tile label="Banco de dados" value={bytes(sv.database?.total_bytes)} detail={sv.database ? `central ${bytes(sv.database.central_bytes)} · ${sv.database.tenant_databases} bancos de barbearias ${bytes(sv.database.tenants_bytes)}` : undefined} />
            <Tile label="Redis (cache e fila)" value={sv.redis ? bytes(sv.redis.used_bytes) : 'não usado'} detail={sv.redis?.max_bytes ? `limite ${bytes(sv.redis.max_bytes)}` : undefined} />
          </div>
        )}
      </Section>

      <Section title="E-mails" note={e && !e.delivery_confirmation
        ? 'A KingHost avisa só as devoluções. A confirmação de entrega ainda não é consultada: "Aceito pelo provedor" quer dizer que a KingHost recebeu o e-mail para enviar.'
        : undefined}>
        <Segmented label="Período" value={window} onChange={setWindow} options={[{ value: '1h', label: '1 hora' }, { value: '24h', label: '24 horas' }, { value: '7d', label: '7 dias' }]} />
        {e === null ? <p className="text-sm text-muted">Sem medida agora.</p> : <>
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <Tile label="Pedidos" value={count(e.total)} detail={`${count(e.by_status.sent + e.by_status.delivered)} aceitos · ${count(e.by_status.requested)} na fila`} />
            <Tile label="Do pedido ao envio" value={secs(e.timing.queue_p50_s)} detail={`mais lentos (p95): ${secs(e.timing.queue_p95_s)}`} />
            <Tile label="Resposta da API do provedor" value={ms(e.timing.api_p50_ms)} detail={`mais lentas (p95): ${ms(e.timing.api_p95_ms)}`} />
            <Tile label="Devolvidos e falhas" value={`${count(e.by_status.bounced)} · ${count(e.by_status.failed)}`} detail={`taxa de devolução ${pct(e.bounce_rate)}`} alert={e.by_status.bounced + e.by_status.failed > 0} />
          </div>
          {!e.webhook_configured && <p className="rounded-xl bg-warn-soft p-3 text-sm text-warn">O aviso de devolução da KingHost ainda não está ligado (falta o token do aviso no servidor).</p>}
          {e.by_organization.length > 0 && (
            <Card className="p-4">
              <h3 className="mb-2 text-sm font-semibold text-ink">Por barbearia</h3>
              <ul className="divide-y divide-line text-sm">
                {e.by_organization.map((o) => (
                  <li key={o.id ?? 'platform'} className="flex justify-between gap-3 py-2"><span className="text-ink">{o.name}</span>
                    <span className="tabular-nums text-muted">{count(o.count)}{o.bounced + o.failed > 0 && <span className="text-danger"> · {count(o.bounced)} devolvidos · {count(o.failed)} falhas</span>}</span></li>
                ))}
              </ul>
            </Card>
          )}
          <Card className="overflow-x-auto p-4">
            <h3 className="mb-2 text-sm font-semibold text-ink">Últimos e-mails</h3>
            {e.recent.length === 0 ? <p className="text-sm text-muted">Nenhum e-mail no período.</p> : (
              <table className="w-full min-w-[640px] text-left text-sm">
                <thead className="text-xs text-muted"><tr><th className="py-1 pr-3 font-medium">Tipo</th><th className="pr-3 font-medium">Barbearia</th><th className="pr-3 font-medium">Pedido</th><th className="pr-3 font-medium">Enviado</th><th className="pr-3 font-medium">API</th><th className="font-medium">Situação</th></tr></thead>
                <tbody className="divide-y divide-line">
                  {e.recent.map((m) => (
                    <tr key={m.id}>
                      <td className="py-2 pr-3 text-ink">{m.kind.replace(/Mail$/, '')}</td>
                      <td className="pr-3 text-muted">{m.organization}</td>
                      <td className="pr-3 tabular-nums text-muted">{when(m.requested_at)}</td>
                      <td className="pr-3 tabular-nums text-muted">{time(m.sent_at)}</td>
                      <td className="pr-3 tabular-nums text-muted">{ms(m.send_ms)}</td>
                      <td><Badge tone={STATUS[m.status].tone}>{STATUS[m.status].label}</Badge>{m.attempts > 1 && <span className="ml-1 text-xs text-muted">{m.attempts} tentativas</span>}
                        {m.detail && <p className="mt-1 max-w-xs text-xs text-muted">{m.detail}</p>}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </Card>
        </>}
      </Section>
    </div>
  )
}
