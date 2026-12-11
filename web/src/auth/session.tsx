import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect } from 'react'
import { useParams } from 'react-router'
import { toast } from 'sonner'
import { api, ApiError } from '../api/client'
import type { Me, Palette, Preferences } from '../api/types'
import { applyAppearance, watchSystemTheme } from '../lib/appearance'
import { errorMessage } from '../lib/errors'

/** Sessão do usuário: vem sempre de GET /me (fonte da verdade é o servidor). */
export function useMe() {
  return useQuery({
    queryKey: ['me'],
    queryFn: async () => {
      try {
        return (await api.get<{ data: Me }>('/me')).data
      } catch (e) {
        if (e instanceof ApiError && e.status === 401) return null
        throw e
      }
    },
    staleTime: 60_000,
  })
}

export function useRefreshMe() {
  const client = useQueryClient()
  return () => client.invalidateQueries({ queryKey: ['me'] })
}

export function useCurrentOrg() {
  const { orgId } = useParams()
  const me = useMe()
  return me.data?.organizations.find((o) => o.id === orgId)
}

/** Permissões só decidem o que EXIBIR; o servidor checa novamente em cada ação. */
export function can(org: { permissions: string[] } | undefined, permission: string): boolean {
  return !!org?.permissions.includes(permission)
}

/** Mantém o <html> com as preferências da pessoa e a marca da organização atual. */
export function useAppearanceSync(palette?: Palette) {
  const me = useMe()
  const prefs = me.data?.user.preferences
  useEffect(() => {
    if (prefs) applyAppearance({ ...prefs, palette })
  }, [prefs, palette])
  useEffect(() => watchSystemTheme(), [])
}

/**
 * Salva preferências com resposta instantânea: aplica na hora e desfaz se o
 * servidor recusar. O valor que vale é sempre o devolvido pelo servidor.
 */
export function useUpdatePreferences() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: (changes: Partial<Preferences>) => api.patch<{ data: Preferences }>('/me/preferences', changes),
    onMutate: async (changes) => {
      await client.cancelQueries({ queryKey: ['me'] })
      const previous = client.getQueryData<Me | null>(['me'])
      if (previous) {
        client.setQueryData<Me>(['me'], { ...previous, user: { ...previous.user, preferences: { ...previous.user.preferences, ...changes } } })
      }
      return { previous }
    },
    onError: (error, _changes, ctx) => {
      if (ctx?.previous) client.setQueryData(['me'], ctx.previous)
      toast.error(errorMessage(error))
    },
    onSuccess: (res) => {
      client.setQueryData<Me | null>(['me'], (me) => (me ? { ...me, user: { ...me.user, preferences: res.data } } : me))
      // A tela inicial calculada pelo servidor pode ter mudado.
      void client.invalidateQueries({ queryKey: ['me'] })
    },
  })
}

/** Sair da conta: limpa o que estava em memória e volta à tela de entrar. */
export function useLogout() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: () => api.post('/auth/logout'),
    onSettled: () => {
      client.clear()
      window.location.assign('/entrar')
    },
  })
}
