import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { createBrowserRouter, Navigate, RouterProvider } from 'react-router'
import { ApiError } from './api/client'
import { OrgLayout, OrgPicker, RequireAuth } from './components/Layout'
import './index.css'
import { AuditPage } from './pages/AuditPage'
import { ChangePasswordPage } from './pages/ChangePasswordPage'
import { LoginPage } from './pages/LoginPage'
import { MembersPage } from './pages/MembersPage'
import { UnitsPage } from './pages/UnitsPage'

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      // Erros de permissão/validação não melhoram tentando de novo.
      retry: (count, error) => !(error instanceof ApiError && error.status >= 400 && error.status < 500) && count < 2,
    },
  },
})

const router = createBrowserRouter([
  { path: '/entrar', element: <LoginPage /> },
  { path: '/trocar-senha', element: <ChangePasswordPage /> },
  {
    element: <RequireAuth />,
    children: [
      { path: '/', element: <OrgPicker /> },
      {
        path: '/o/:orgId',
        element: <OrgLayout />,
        children: [
          { index: true, element: <Navigate to="unidades" replace /> },
          { path: 'unidades', element: <UnitsPage /> },
          { path: 'equipe', element: <MembersPage /> },
          { path: 'auditoria', element: <AuditPage /> },
        ],
      },
    ],
  },
  { path: '*', element: <Navigate to="/" replace /> },
])

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>
  </StrictMode>,
)
