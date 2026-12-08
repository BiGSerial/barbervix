import { useQuery } from '@tanstack/react-query'
import { Command } from 'cmdk'
import * as Dialog from '@radix-ui/react-dialog'
import { KeyRound, LogOut, Monitor, Moon, Plus, Search, SlidersHorizontal, Sun } from 'lucide-react'
import { useNavigate } from 'react-router'
import { api } from '../../api/client'
import type { HomeData, MeOrganization } from '../../api/types'
import { useUpdatePreferences } from '../../auth/session'
import { screenIcon } from './icons'

/** Busca rápida (Ctrl/⌘+K): ir para telas, ações rápidas e preferências. */
export function CommandPalette({ org, open, onOpenChange, onLogout }: {
  org: MeOrganization
  open: boolean
  onOpenChange: (open: boolean) => void
  onLogout: () => void
}) {
  const navigate = useNavigate()
  const prefs = useUpdatePreferences()
  // Ações rápidas são decididas pelo servidor (mesma fonte da tela de Início).
  const home = useQuery({
    queryKey: ['home', org.id],
    queryFn: () => api.get<{ data: HomeData }>(`/organizations/${org.id}/home`),
    enabled: open,
    staleTime: 60_000,
  })

  const run = (fn: () => void) => {
    onOpenChange(false)
    fn()
  }
  const go = (path: string) => run(() => navigate(`/o/${org.id}/${path}`))

  const item = 'flex min-h-11 cursor-pointer items-center gap-3 rounded-xl px-3 text-ink data-[selected=true]:bg-brand-soft data-[selected=true]:text-brand-text'
  const group = 'px-1 pb-2 [&_[cmdk-group-heading]]:px-3 [&_[cmdk-group-heading]]:py-2 [&_[cmdk-group-heading]]:text-xs [&_[cmdk-group-heading]]:font-semibold [&_[cmdk-group-heading]]:uppercase [&_[cmdk-group-heading]]:tracking-wide [&_[cmdk-group-heading]]:text-muted'

  return (
    <Dialog.Root open={open} onOpenChange={onOpenChange}>
      <Dialog.Portal>
        <Dialog.Overlay className="fixed inset-0 z-40 animate-fade-in bg-black/40 backdrop-blur-[2px]" />
        <Dialog.Content className="fixed left-1/2 top-[12vh] z-50 w-[calc(100%-2rem)] max-w-xl -translate-x-1/2 animate-pop-in overflow-hidden rounded-2xl border border-line bg-surface shadow-float">
          <Dialog.Title className="sr-only">Busca rápida</Dialog.Title>
          <Dialog.Description className="sr-only">Digite para encontrar telas e ações.</Dialog.Description>
          <Command label="Busca rápida" loop>
            <div className="flex items-center gap-3 border-b border-line px-4">
              <Search className="size-5 text-muted" aria-hidden />
              <Command.Input placeholder="O que você procura?" className="h-14 flex-1 bg-transparent text-base text-ink outline-none placeholder:text-muted" />
            </div>
            <Command.List className="max-h-[60vh] overflow-y-auto p-2">
              <Command.Empty className="p-6 text-center text-muted">Nada encontrado.</Command.Empty>
              <Command.Group heading="Ir para" className={group}>
                {org.navigation.map((n) => (
                  <Command.Item key={n.key} value={`ir ${n.label}`} onSelect={() => go(n.path)} className={item}>
                    {screenIcon(n.key)} {n.label}
                  </Command.Item>
                ))}
                <Command.Item value="ir preferencias aparencia tema" onSelect={() => go('preferencias')} className={item}>
                  <SlidersHorizontal className="size-5" aria-hidden /> Minhas preferências
                </Command.Item>
              </Command.Group>
              {(home.data?.data.quick_actions.length ?? 0) > 0 && (
                <Command.Group heading="Ações" className={group}>
                  {home.data!.data.quick_actions.map((a) => (
                    <Command.Item key={a.key} value={a.label} onSelect={() => go(a.path)} className={item}>
                      <Plus className="size-5" aria-hidden /> {a.label}
                    </Command.Item>
                  ))}
                </Command.Group>
              )}
              <Command.Group heading="Aparência" className={group}>
                <Command.Item value="tema claro" onSelect={() => run(() => prefs.mutate({ theme: 'light' }))} className={item}>
                  <Sun className="size-5" aria-hidden /> Tema claro
                </Command.Item>
                <Command.Item value="tema escuro" onSelect={() => run(() => prefs.mutate({ theme: 'dark' }))} className={item}>
                  <Moon className="size-5" aria-hidden /> Tema escuro
                </Command.Item>
                <Command.Item value="tema automatico sistema" onSelect={() => run(() => prefs.mutate({ theme: 'system' }))} className={item}>
                  <Monitor className="size-5" aria-hidden /> Tema automático
                </Command.Item>
              </Command.Group>
              <Command.Group heading="Conta" className={group}>
                <Command.Item value="trocar senha" onSelect={() => run(() => navigate('/trocar-senha'))} className={item}>
                  <KeyRound className="size-5" aria-hidden /> Trocar senha
                </Command.Item>
                <Command.Item value="sair logout" onSelect={() => run(onLogout)} className={item}>
                  <LogOut className="size-5" aria-hidden /> Sair
                </Command.Item>
              </Command.Group>
            </Command.List>
          </Command>
        </Dialog.Content>
      </Dialog.Portal>
    </Dialog.Root>
  )
}
