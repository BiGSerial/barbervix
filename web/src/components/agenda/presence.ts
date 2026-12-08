import { toast } from 'sonner'
import { api } from '../../api/client'
import type { Appointment } from '../../api/types'
import { errorMessage } from '../../lib/errors'

/** Pede o link assinado ao servidor e copia para a recepção enviar ao cliente. */
export async function copyCheckInLink(orgId: string, a: Appointment) {
  try {
    const res = await api.get<{ data: { path: string; has_location: boolean } }>(`/organizations/${orgId}/appointments/${a.id}/check-in-link`)
    const url = `${window.location.origin}${res.data.path}`
    await navigator.clipboard.writeText(url)
    toast.success('Link de check-in copiado.', {
      description: res.data.has_location ? `Envie para ${a.client.name}. Ele toca em "Cheguei" quando estiver na porta.` : 'A unidade não tem localização: o link só mostra o horário.',
    })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
