import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { StrictMode, Suspense, useEffect } from 'react'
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
import { CounterpartiesPage, FiscalEntitiesPage, FinancePage, PlatformPage, AgendaPage, BrandingPage, CashPage, ProductsPage, ContingencyPage, OfflineSettingsPage, CommissionRulesPage, CommissionsPage, EarningsPage, MySchedulePage, MarginsPage, AttendancePage, AccountingPage, ClientsPage, DisplaysPage, ReceiptPage, TabsPage, TvPage, HistoryPage, PublicCheckInPage, PublicCheckoutPage, PaymentIntegrationsPage, MyDayPage, MyProfilePage, PaymentOauthReturnPage, InvitePage, QueuePage, HomePage, MembersPage, PreferencesPage, ProfessionalsPage, ServicesPage, TimeBlocksPage, UnitsPage } from './pages/lazy'
import { HomeGate } from './pages/public/HomeGate'
import { useHost } from './lib/host'
import { BarbershopSiteRoute } from './pages/public/BarbershopSite'
import { SignupPage, ConfirmAccountPage, ForgotPasswordPage, ResetPasswordPage, ClientConfirmPage, ClientLoginLinkPage, ClientAreaPage } from './pages/lazy'

const cached = cachedAppearance()
if (cached) applyAppearance(cached)

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      // Erros de permissão/validação não melhoram tentando de novo.
      // Sem internet também não: mostra logo o aviso e o caminho para a contingência.
      retry: (count, error) => !(error instanceof ApiError && ((error.status >= 400 && error.status < 500) || (error.status === 0 && !navigator.onLine))) && count < 2,
      refetchOnWindowFocus: true,
    },
  },
})

const PLATFORM_HOST = 'barbervix.com.br'

function HostAwareRouter() {
  const host = useHost()
  const unknownHost = host.data?.kind === 'unknown'
  const shouldRedirect = unknownHost && window.location.hostname !== PLATFORM_HOST

  useEffect(() => {
    if (shouldRedirect) window.location.replace(`https://${PLATFORM_HOST}/`)
  }, [shouldRedirect])

  return shouldRedirect ? null : <RouterProvider router={router} />
}

const router = createBrowserRouter([
  { path: '/entrar', element: <LoginPage /> },
  { path: '/contingencia', element: <Suspense fallback={null}><ContingencyPage /></Suspense> },
  { path: '/tv', element: <Suspense fallback={null}><TvPage /></Suspense> },
  { path: '/c/:token', element: <Suspense fallback={null}><PublicCheckInPage /></Suspense> },
  { path: '/pagar/:token', element: <Suspense fallback={null}><PublicCheckoutPage /></Suspense> },
  { path: '/convite/:token', element: <Suspense fallback={null}><InvitePage /></Suspense> },
  { path: '/', element: <HomeGate />, errorElement: <ErrorPage /> },
  { path: '/b/:subdomain', element: <BarbershopSiteRoute /> },
  { path: '/cadastro', element: <Suspense fallback={null}><SignupPage /></Suspense> },
  { path: '/confirmar-conta/:token', element: <Suspense fallback={null}><ConfirmAccountPage /></Suspense> },
  { path: '/esqueci-senha', element: <Suspense fallback={null}><ForgotPasswordPage /></Suspense> },
  { path: '/nova-senha/:token', element: <Suspense fallback={null}><ResetPasswordPage /></Suspense> },
  { path: '/cliente/confirmar/:token', element: <Suspense fallback={null}><ClientConfirmPage /></Suspense> },
  { path: '/cliente/entrar/:token', element: <Suspense fallback={null}><ClientLoginLinkPage /></Suspense> },
  { path: '/minha-area', element: <Suspense fallback={null}><ClientAreaPage /></Suspense> },
  {
    element: <RequireAuth />,
    errorElement: <ErrorPage />,
    children: [
      { path: '/integracoes/mercadopago/retorno', element: <Suspense fallback={null}><PaymentOauthReturnPage /></Suspense> },
      { path: '/vixforge', element: <Suspense fallback={null}><PlatformPage /></Suspense> },
      { path: '/o/:orgId/recibo/:tabId', element: <Suspense fallback={null}><ReceiptPage /></Suspense> },
      {
        path: '/o/:orgId',
        element: <OrgLayout />,
        errorElement: <ErrorPage />,
        children: [
          { index: true, element: <OrgIndex /> },
          { path: 'inicio', element: <HomePage /> },
          { path: 'meu-dia', element: <MyDayPage /> },
          { path: 'meu-perfil', element: <MyProfilePage /> },
          { path: 'agenda', element: <AgendaPage /> },
          { path: 'fila', element: <QueuePage /> },
          { path: 'comandas', element: <TabsPage /> },
          { path: 'caixa', element: <CashPage /> },
          { path: 'comissoes', element: <CommissionsPage /> },
          { path: 'meus-ganhos', element: <EarningsPage /> },
          { path: 'meus-horarios', element: <MySchedulePage /> },
          { path: 'margens', element: <MarginsPage /> },
          { path: 'atendimento', element: <AttendancePage /> },
          { path: 'contabilidade', element: <AccountingPage /> },
          { path: 'financeiro', element: <FinancePage /> },
          { path: 'contrapartes', element: <CounterpartiesPage /> },
          { path: 'configuracoes/empresas', element: <FiscalEntitiesPage /> },
          { path: 'configuracoes/pagamentos', element: <PaymentIntegrationsPage /> },
          { path: 'configuracoes/comissao', element: <CommissionRulesPage /> },
          { path: 'produtos', element: <ProductsPage /> },
          { path: 'configuracoes/offline', element: <OfflineSettingsPage /> },
          { path: 'clientes', element: <ClientsPage /> },
          { path: 'servicos', element: <ServicesPage /> },
          { path: 'profissionais', element: <ProfessionalsPage /> },
          { path: 'folgas-e-bloqueios', element: <TimeBlocksPage /> },
          { path: 'unidades', element: <UnitsPage /> },
          { path: 'equipe', element: <MembersPage /> },
          { path: 'auditoria', element: <HistoryPage /> },
          { path: 'configuracoes/marca', element: <BrandingPage /> },
          { path: 'configuracoes/painel', element: <DisplaysPage /> },
          { path: 'preferencias', element: <PreferencesPage /> },
          { path: '*', element: <NotFoundPage /> },
        ],
      },
    ],
  },
  { path: '/trocar-senha', element: <ChangePasswordPage /> },
  { path: '*', element: <NotFoundPage /> },
])

// PWA (1.9): o service worker guarda os arquivos do app para abrir sem internet. Só no build.
if (import.meta.env.PROD && 'serviceWorker' in navigator) {
  window.addEventListener('load', () => void navigator.serviceWorker.register('/sw.js'))
}

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
      <Toaster position="top-center" richColors closeButton toastOptions={{ className: 'font-sans' }} />
    </QueryClientProvider>
  </StrictMode>,
)
