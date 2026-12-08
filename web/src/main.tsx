import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { createBrowserRouter, RouterProvider } from 'react-router'
import { Toaster } from 'sonner'
import { ApiError } from './api/client'
import { OrgIndex, OrgLayout, RequireAuth } from './components/shell/AppShell'
import './index.css'
import { applyAppearance, cachedAppearance } from './lib/appearance'
import { ChangePasswordPage } from './pages/ChangePasswordPage'
import { LoginPage } from './pages/LoginPage'
import { ErrorPage, NotFoundPage } from './pages/NotFoundPage'
import { AgendaPage, BrandingPage, ClientsPage, HistoryPage, HomePage, MembersPage, PreferencesPage, ProfessionalsPage, ServicesPage, TimeBlocksPage, UnitsPage } from './pages/lazy'
import { OrgPicker } from './pages/OrgPicker'

const cached = cachedAppearance()
if (cached) applyAppearance(cached)

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      // Erros de permissão/validação não melhoram tentando de novo.
      retry: (count, error) => !(error instanceof ApiError && error.status >= 400 && error.status < 500) && count < 2,
      refetchOnWindowFocus: true,
    },
  },
})

const router = createBrowserRouter([
  { path: '/entrar', element: <LoginPage /> },
  {
    element: <RequireAuth />,
    errorElement: <ErrorPage />,
    children: [
      { path: '/', element: <OrgPicker /> },
      {
        path: '/o/:orgId',
        element: <OrgLayout />,
        errorElement: <ErrorPage />,
        children: [
          { index: true, element: <OrgIndex /> },
          { path: 'inicio', element: <HomePage /> },
          { path: 'agenda', element: <AgendaPage /> },
          { path: 'clientes', element: <ClientsPage /> },
          { path: 'servicos', element: <ServicesPage /> },
          { path: 'profissionais', element: <ProfessionalsPage /> },
          { path: 'folgas-e-bloqueios', element: <TimeBlocksPage /> },
          { path: 'unidades', element: <UnitsPage /> },
          { path: 'equipe', element: <MembersPage /> },
          { path: 'auditoria', element: <HistoryPage /> },
          { path: 'configuracoes/marca', element: <BrandingPage /> },
          { path: 'preferencias', element: <PreferencesPage /> },
          { path: '*', element: <NotFoundPage /> },
        ],
      },
    ],
  },
  { path: '/trocar-senha', element: <ChangePasswordPage /> },
  { path: '*', element: <NotFoundPage /> },
])

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
      <Toaster position="top-center" richColors closeButton toastOptions={{ className: 'font-sans' }} />
    </QueryClientProvider>
  </StrictMode>,
)
