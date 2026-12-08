import { Monitor, Moon, Sun } from 'lucide-react'
import { useMe, useUpdatePreferences } from '../auth/session'
import { Card, PageHeader, Segmented, SelectField, Switch } from '../components/ui'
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
