import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Camera, Monitor, Moon, Sun, Trash2 } from 'lucide-react'
import { useRef } from 'react'
import { toast } from 'sonner'
import { api } from '../api/client'
import { errorMessage } from '../lib/errors'
import { useMe, useUpdatePreferences } from '../auth/session'
import { Avatar, Button, Card, PageHeader, Segmented, SelectField, Switch } from '../components/ui'
import { useDocumentTitle } from '../lib/hooks'

export function PreferencesPage() {
  const me = useMe()
  const update = useUpdatePreferences()
  useDocumentTitle('Minhas preferências')
  const prefs = me.data!.user.preferences

  return (
    <>
      <PageHeader title="Minhas preferências" description="Só mudam a sua tela. Ficam salvas na sua conta e valem em qualquer aparelho." />
      <div className="flex max-w-2xl flex-col gap-6">
        <PhotoCard />
        <Card as="section" className="flex flex-col gap-6 p-5 sm:p-6">
          <h2 className="text-lg font-semibold text-ink">Aparência</h2>
          <Segmented
            label="Tema"
            value={prefs.theme}
            onChange={(theme) => update.mutate({ theme })}
            options={[
              { value: 'light', label: 'Claro', icon: <Sun className="size-4" aria-hidden /> },
              { value: 'dark', label: 'Escuro', icon: <Moon className="size-4" aria-hidden /> },
              { value: 'system', label: 'Automático', icon: <Monitor className="size-4" aria-hidden /> },
            ]}
          />
          <Segmented
            label="Tamanho do texto"
            value={prefs.text_size}
            onChange={(text_size) => update.mutate({ text_size })}
            options={[
              { value: 'normal', label: 'Normal' },
              { value: 'large', label: 'Grande' },
              { value: 'xlarge', label: 'Maior' },
            ]}
          />
          <Segmented
            label="Espaçamento"
            value={prefs.density}
            onChange={(density) => update.mutate({ density })}
            options={[
              { value: 'comfortable', label: 'Confortável' },
              { value: 'compact', label: 'Compacto' },
            ]}
          />
          <Switch
            label="Reduzir animações"
            description="Deixa transições e efeitos praticamente instantâneos."
            checked={prefs.reduce_motion}
            onChange={(reduce_motion) => update.mutate({ reduce_motion })}
          />
        </Card>

        <Card as="section" className="flex flex-col gap-4 p-5 sm:p-6">
          <h2 className="text-lg font-semibold text-ink">Ao entrar</h2>
          <SelectField
            label="Abrir primeiro"
            hint="Se você não tiver acesso à tela escolhida em alguma barbearia, abrimos a primeira disponível."
            value={prefs.start_page ?? ''}
            onChange={(e) => update.mutate({ start_page: e.target.value || null })}
          >
            <option value="">Padrão (Início)</option>
            {me.data!.preference_options.start_page.map((o) => <option key={o.key} value={o.key}>{o.label}</option>)}
          </SelectField>
        </Card>
      </div>
    </>
  )
}

/** Foto de perfil (1.19b): a pessoa escolhe a foto e onde ela aparece. Tratamento da imagem no servidor. */
export function PhotoCard() {
  const me = useMe()
  const client = useQueryClient()
  const input = useRef<HTMLInputElement>(null)
  const user = me.data!.user
  const done = (msg: string) => () => { void client.invalidateQueries(); toast.success(msg) }
  const upload = useMutation({
    mutationFn: (file: File) => { const form = new FormData(); form.append('photo', file); return api.upload('/me/photo', form) },
    onSuccess: done('Foto atualizada.'),
    onError: (e) => toast.error(errorMessage(e)),
  })
  const remove = useMutation({ mutationFn: () => api.delete('/me/photo'), onSuccess: done('Foto removida.'), onError: (e) => toast.error(errorMessage(e)) })
  const visibility = useMutation({
    mutationFn: (v: string) => api.patch('/me/photo', { visibility: v }),
    onSuccess: done('Pronto.'),
    onError: (e) => toast.error(errorMessage(e)),
  })
  return (
    <Card as="section" className="flex flex-col gap-5 p-5 sm:p-6">
      <h2 className="text-lg font-semibold text-ink">Foto de perfil</h2>
      <div className="flex flex-wrap items-center gap-4">
        <Avatar name={user.name} src={user.photo_url} size="xl" />
        <div className="flex flex-wrap gap-2">
          <Button icon={<Camera className="size-4" aria-hidden />} loading={upload.isPending} onClick={() => input.current?.click()}>
            {user.photo_url ? 'Trocar foto' : 'Colocar foto'}
          </Button>
          {user.photo_url && (
            <Button variant="ghost" icon={<Trash2 className="size-4" aria-hidden />} loading={remove.isPending} onClick={() => remove.mutate()}>Remover</Button>
          )}
        </div>
        <input ref={input} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" aria-label="Escolher foto"
          onChange={(e) => { const f = e.target.files?.[0]; if (f) upload.mutate(f); e.target.value = '' }} />
      </div>
      <Segmented
        label="Onde a foto aparece"
        value={user.photo_visibility}
        onChange={(v) => visibility.mutate(v)}
        options={[
          { value: 'team', label: 'Só para a equipe' },
          { value: 'team_and_tv', label: 'Equipe e TV' },
        ]}
      />
      <p className="text-sm text-muted">
        A foto é cortada em quadrado e guardada sem localização nem dados do aparelho. Na TV, os clientes veem. Você pode remover quando quiser.
      </p>
    </Card>
  )
}
