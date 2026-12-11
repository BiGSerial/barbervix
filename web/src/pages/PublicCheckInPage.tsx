import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { BellRing, CheckCircle2, Clock, MapPin, Navigation, Scissors } from 'lucide-react'
import { useEffect, useState } from 'react'
import { useParams } from 'react-router'
import { api } from '../api/client'
import type { PublicCheckIn } from '../api/types'
import { Credit } from '../components/shell/Credit'
import { Avatar, Button, ErrorAlert, Loading, TextField } from '../components/ui'
import { applyPalette } from '../lib/appearance'
import { useDocumentTitle } from '../lib/hooks'

/** Lê a posição uma única vez (sem acompanhar o cliente). */
function currentPosition(): Promise<GeolocationPosition> {
  return new Promise((resolve, reject) => {
    if (!('geolocation' in navigator)) return reject(new Error('Seu navegador não informa a localização.'))
    navigator.geolocation.getCurrentPosition(resolve, (e) => reject(new Error(
      e.code === e.PERMISSION_DENIED ? 'Permita o acesso à localização para avisar que chegou, ou fale com a recepção.' : 'Não conseguimos sua localização. Tente de novo.',
    )), { enableHighAccuracy: true, timeout: 15_000, maximumAge: 0 })
  })
}

export function PublicCheckInPage() {
  const { token = '' } = useParams()
  const client = useQueryClient()
  const key = ['public-checkin', token]
  const info = useQuery({
    queryKey: key, queryFn: () => api.get<{ data: PublicCheckIn }>(`/public/check-in/${encodeURIComponent(token)}`), retry: false,
    // Na fila, acompanha a chamada sozinho (o servidor só manda números, nunca outros clientes).
    refetchInterval: (q) => (q.state.data?.data.queue && ['waiting', 'called'].includes(q.state.data.data.queue.status) ? 15_000 : false),
  })
  const data = info.data?.data
  useDocumentTitle(data ? `Check-in · ${data.organization.name}` : 'Check-in')
  useEffect(() => { if (data) applyPalette(data.organization.palette) }, [data])
  const [displayName, setDisplayName] = useState<string | null>(null) // null = ainda não mexeu: usa o salvo

  const arrive = useMutation({
    mutationFn: async () => {
      const pos = await currentPosition()
      // A posição é enviada uma vez para o servidor conferir a distância e não fica guardada.
      return api.post<{ data: PublicCheckIn }>(`/public/check-in/${encodeURIComponent(token)}`, {
        latitude: pos.coords.latitude, longitude: pos.coords.longitude, accuracy: pos.coords.accuracy,
        display_name: (displayName ?? data?.display_name ?? '').trim() || null,
      })
    },
    onSuccess: (res) => client.setQueryData(key, res),
  })

  return (
    <div className="flex min-h-dvh flex-col bg-bg">
      <header className="barber-stripes h-2" aria-hidden />
      <main className="mx-auto flex w-full max-w-md flex-1 flex-col gap-6 px-5 py-10">
        {info.isPending ? <Loading /> : info.error ? <ErrorAlert error={info.error} /> : data && (
          <>
            <div>
              <p className="text-sm font-semibold uppercase tracking-wide text-brand-text">{data.organization.name}</p>
              <h1 className="mt-1 text-3xl font-semibold text-ink">Olá, {data.first_name}!</h1>
              <p className="mt-2 flex items-center gap-2 text-muted"><Clock className="size-4" aria-hidden /> {data.when_label}</p>
              <p className="flex items-center gap-2 text-muted"><MapPin className="size-4" aria-hidden /> {data.unit.name}{data.unit.city ? ` · ${data.unit.city}` : ''}</p>
            </div>

            <section aria-label="Seu horário" className="flex items-center gap-4 rounded-3xl border border-line bg-surface p-4 shadow-card">
              <Avatar name={data.professional.name} src={data.professional.photo_url} size="lg" />
              <div className="min-w-0 flex-1">
                <p className="text-xs font-medium uppercase tracking-wide text-muted">Com</p>
                <p className="truncate text-lg font-semibold text-ink">{data.professional.name}</p>
                <p className="flex items-center gap-1.5 truncate text-sm text-muted"><Scissors className="size-3.5" aria-hidden />{data.services.map((s) => s.name).join(' + ')}</p>
              </div>
              <p className="text-right text-sm text-muted">estimado<br /><span className="font-semibold tabular-nums text-ink">{data.estimated_total_label}</span></p>
            </section>

            {data.state === 'checked_in' && data.queue?.status === 'called' ? (
              <div role="alert" className="flex flex-col items-center gap-3 rounded-3xl bg-brand p-8 text-center text-on-brand">
                <BellRing className="size-14 animate-pulse" aria-hidden />
                <p className="text-2xl font-semibold">É a sua vez!</p>
                <p className="opacity-90">{data.queue.station ? `Vá para a ${data.queue.station}.` : 'Vá até o seu barbeiro.'}</p>
              </div>
            ) : data.state === 'checked_in' ? (
              <div role="status" aria-live="polite" className="flex flex-col items-center gap-3 rounded-3xl bg-success-soft p-8 text-center">
                <CheckCircle2 className="size-14 text-success" aria-hidden />
                <p className="text-xl font-semibold text-ink">{data.queue?.status === 'waiting' ? 'Chegada confirmada' : data.queue?.label ?? 'Chegada confirmada'}</p>
                {data.queue?.status === 'waiting' && data.queue.eta && (
                  <p className="text-lg text-ink">
                    {data.queue.ahead === 0 ? 'Você é o próximo' : `${data.queue.ahead} ${data.queue.ahead === 1 ? 'pessoa' : 'pessoas'} antes de você`}
                    {' · '}<span className="font-semibold">{data.queue.eta === 'agora' ? 'já já' : `previsão ${data.queue.eta}`}</span>
                  </p>
                )}
                <p className="text-muted">{data.presence_label}</p>
                {data.queue?.status === 'waiting' && <p className="text-xs text-muted">Esta tela atualiza sozinha. Também chamamos você na TV.</p>}
              </div>
            ) : data.state === 'open' ? (
              <div className="flex flex-col gap-3">
                <ErrorAlert error={arrive.error} />
                <p className="rounded-2xl bg-brand-soft p-4 text-sm font-medium text-ink">{data.deadline_label}</p>
                <TextField label="Como quer ser chamado no painel?" maxLength={20} placeholder={data.first_name}
                  value={displayName ?? data.display_name ?? ''} onChange={(e) => setDisplayName(e.target.value)}
                  hint="Opcional. Aparece na TV da barbearia e fica salvo para as próximas vezes." />
                <Button className="min-h-16 text-lg" icon={<Navigation className="size-5" aria-hidden />} loading={arrive.isPending} onClick={() => arrive.mutate()}>
                  Cheguei
                </Button>
                <p className="text-center text-sm text-muted">
                  Toque quando estiver na barbearia (até {data.radius_m} m). Usamos sua localização só agora, para conferir a distância, e não guardamos.
                </p>
              </div>
            ) : (
              <p className="rounded-2xl bg-surface-2 p-4 text-ink">
                {data.state === 'too_early' && `O check-in abre às ${data.opens_at}. Volte um pouco mais perto do horário. ${data.deadline_label}`}
                {data.state === 'reception_only' && 'Ao chegar, avise a recepção. Esta unidade faz o check-in no balcão.'}
                {data.state === 'closed' && 'Este horário não está mais ativo. Fale com a recepção.'}
              </p>
            )}
          </>
        )}
      </main>
      <footer className="pb-6 text-center"><Credit /></footer>
    </div>
  )
}
