import { Compass } from 'lucide-react'
import { isRouteErrorResponse, Link, useRouteError } from 'react-router'
import { Button, EmptyState } from '../components/ui'

export function NotFoundPage() {
  return (
    <main className="mx-auto flex min-h-[60dvh] max-w-lg flex-col justify-center p-6">
      <EmptyState
        icon={<Compass className="size-6" />}
        title="Essa página não existe"
        description="O endereço pode ter mudado ou você não tem acesso a ele."
        action={<Link to="/"><Button tabIndex={-1}>Ir para o início</Button></Link>}
      />
    </main>
  )
}

/** Erro inesperado na tela: mensagem amigável em vez de tela em branco. */
export function ErrorPage() {
  const error = useRouteError()
  if (isRouteErrorResponse(error) && error.status === 404) return <NotFoundPage />
  return (
    <main className="mx-auto flex min-h-[60dvh] max-w-lg flex-col justify-center p-6">
      <EmptyState
        icon={<Compass className="size-6" />}
        title="Algo saiu do lugar"
        description="Recarregue a página. Se continuar, avise o responsável."
        action={<Button onClick={() => window.location.reload()}>Recarregar</Button>}
      />
    </main>
  )
}
