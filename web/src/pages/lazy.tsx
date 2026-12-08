import { lazy } from 'react'

// Telas internas carregadas sob demanda (primeiro acesso mais rápido no celular).
export const HomePage = lazy(() => import('./HomePage').then((m) => ({ default: m.HomePage })))
export const UnitsPage = lazy(() => import('./UnitsPage').then((m) => ({ default: m.UnitsPage })))
export const MembersPage = lazy(() => import('./MembersPage').then((m) => ({ default: m.MembersPage })))
export const HistoryPage = lazy(() => import('./HistoryPage').then((m) => ({ default: m.HistoryPage })))
export const BrandingPage = lazy(() => import('./BrandingPage').then((m) => ({ default: m.BrandingPage })))
export const PreferencesPage = lazy(() => import('./PreferencesPage').then((m) => ({ default: m.PreferencesPage })))
export const ServicesPage = lazy(() => import('./ServicesPage').then((m) => ({ default: m.ServicesPage })))
export const ProfessionalsPage = lazy(() => import('./ProfessionalsPage').then((m) => ({ default: m.ProfessionalsPage })))
export const TimeBlocksPage = lazy(() => import('./TimeBlocksPage').then((m) => ({ default: m.TimeBlocksPage })))
export const AgendaPage = lazy(() => import('./AgendaPage').then((m) => ({ default: m.AgendaPage })))
export const ClientsPage = lazy(() => import('./ClientsPage').then((m) => ({ default: m.ClientsPage })))
export const QueuePage = lazy(() => import('./QueuePage').then((m) => ({ default: m.QueuePage })))
export const PublicCheckInPage = lazy(() => import('./PublicCheckInPage').then((m) => ({ default: m.PublicCheckInPage })))
export const DisplaysPage = lazy(() => import('./DisplaysPage').then((m) => ({ default: m.DisplaysPage })))
export const TvPage = lazy(() => import('./TvPage').then((m) => ({ default: m.TvPage })))
export const TabsPage = lazy(() => import('./TabsPage').then((m) => ({ default: m.TabsPage })))
