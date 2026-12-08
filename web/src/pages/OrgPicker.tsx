import { ChevronRight, Store } from 'lucide-react'
import { Link, Navigate } from 'react-router'
import { useAppearanceSync, useMe } from '../auth/session'
import { Credit } from '../components/shell/Credit'
import { BrandMark, Card, EmptyState } from '../components/ui'
import { useDocumentTitle } from '../lib/hooks'

const startOf = (o: { id: string; start_path: string | null }) => `/o/${o.id}/${o.start_path ?? 'preferencias'}`

export function OrgPicker() {
  const me = useMe()
  const orgs = me.data?.organizations ?? []
  useDocumentTitle('Escolha a barbearia')
  useAppearanceSync()

  if (orgs.length === 1) return <Navigate to={startOf(orgs[0])} replace />

  return (
    <main className="mx-auto flex min-h-dvh max-w-lg flex-col justify-center p-6">
      <h1 className="text-2xl font-semibold tracking-tight text-ink">Olá, {me.data?.user.name.split(' ')[0]}!</h1>
      <p className="mb-6 mt-1 text-muted">Em qual barbearia você vai trabalhar agora?</p>
      {orgs.length === 0 ? (
        <EmptyState
          icon={<Store className="size-6" />}
          title="Você ainda não faz parte de nenhuma equipe"
          description="Peça ao responsável pela barbearia para incluir seu e-mail na equipe."
        />
      ) : (
        <ul className="flex flex-col gap-3">
          {orgs.map((o) => (
            <li key={o.id}>
              <Link to={startOf(o)} className="block">
                <Card className="flex items-center gap-4 p-4 transition hover:border-brand-text">
                  <BrandMark name={o.branding.display_name} logoUrl={o.branding.logo_url} />
                  <span className="min-w-0 flex-1">
                    <span className="block truncate font-semibold text-ink">{o.branding.display_name}</span>
                    <span className="block text-sm text-muted">{o.role.name}</span>
                  </span>
                  <ChevronRight className="size-5 text-muted" aria-hidden />
                </Card>
              </Link>
            </li>
          ))}
        </ul>
      )}
      <Credit className="mt-10 text-center" />
    </main>
  )
}

