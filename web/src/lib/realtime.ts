import { useQuery, useQueryClient } from '@tanstack/react-query'
import Pusher from 'pusher-js'
import { useEffect, useState } from 'react'
import { api } from '../api/client'

/**
 * Tempo real (Laravel Reverb, protocolo Pusher). O evento só diz "mudou na unidade X":
 * os dados vêm sempre da API, que aplica as regras. Sem conexão, as telas seguem consultando.
 */
export type RealtimeConfig = { key: string; host: string; port: number; scheme: string }
type Authorize = (socketId: string, channel: string) => Promise<{ auth: string }>

export function connectRealtime(cfg: RealtimeConfig, authorize: Authorize): Pusher {
  return new Pusher(cfg.key, {
    cluster: '',
    wsHost: cfg.host,
    wsPort: cfg.port,
    wssPort: cfg.port,
    forceTLS: cfg.scheme === 'https',
    enabledTransports: ['ws', 'wss'],
    disableStats: true,
    channelAuthorization: {
      transport: 'ajax',
      endpoint: '',
      customHandler: ({ socketId, channelName }, callback) => {
        authorize(socketId, channelName).then((r) => callback(null, r)).catch((e: Error) => callback(e, null))
      },
    },
  })
}

const connections = new Map<string, Pusher>()

/** Escuta a unidade e atualiza fila e agenda da organização quando algo muda. Devolve se está ao vivo. */
export function useUnitRealtime(orgId: string, unitId: string | undefined): boolean {
  const client = useQueryClient()
  const [live, setLive] = useState(false)
  const config = useQuery({
    queryKey: ['realtime-config'],
    queryFn: () => api.get<{ data: RealtimeConfig | null }>('/realtime/config'),
    staleTime: Infinity,
    retry: false,
  })
  const cfg = config.data?.data

  useEffect(() => {
    if (!cfg || !unitId) return
    let pusher = connections.get(orgId)
    if (!pusher) {
      pusher = connectRealtime(cfg, (socket_id, channel_name) => api.post(`/organizations/${orgId}/realtime/auth`, { socket_id, channel_name }))
      connections.set(orgId, pusher)
    }
    const name = `private-queue.${unitId}`
    const channel = pusher.subscribe(name)
    const refresh = () => {
      void client.invalidateQueries({ queryKey: ['queue', orgId] })
      void client.invalidateQueries({ queryKey: ['agenda', orgId] })
      void client.invalidateQueries({ queryKey: ['home', orgId] })
    }
    const onState = () => setLive(pusher.connection.state === 'connected' && channel.subscribed)
    channel.bind('pusher:subscription_succeeded', onState)
    channel.bind('queue.changed', refresh)
    channel.bind('agenda.changed', refresh)
    pusher.connection.bind('state_change', onState)
    onState()
    return () => {
      channel.unbind_all()
      pusher.connection.unbind('state_change', onState)
      pusher.unsubscribe(name)
      setLive(false)
    }
  }, [cfg, orgId, unitId, client])

  return live
}
