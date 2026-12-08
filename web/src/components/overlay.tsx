import * as Dialog from '@radix-ui/react-dialog'
import { X } from 'lucide-react'
import { type ReactNode, useEffect, useRef, useState } from 'react'
import { Button } from './ui'
import { cx } from '../lib/cx'

/** Painel lateral para formulários: mantém o contexto da lista visível atrás. */
export function Sheet({ open, onOpenChange, title, description, children, footer }: {
  open: boolean
  onOpenChange: (open: boolean) => void
  title: string
  description?: string
  children: ReactNode
  footer?: ReactNode
}) {
  return (
    <Dialog.Root open={open} onOpenChange={onOpenChange}>
      <Dialog.Portal>
        <Dialog.Overlay className="fixed inset-0 z-40 animate-fade-in bg-black/40 backdrop-blur-[2px]" />
        <Dialog.Content
          className={cx(
            'fixed inset-y-0 right-0 z-50 flex w-full max-w-lg animate-sheet-in flex-col bg-surface shadow-float',
            'sm:inset-y-2 sm:right-2 sm:rounded-2xl',
          )}
          aria-describedby={description ? undefined : undefined}
        >
          <header className="flex items-start justify-between gap-4 border-b border-line p-5">
            <div>
              <Dialog.Title className="font-display text-xl font-semibold text-ink">{title}</Dialog.Title>
              {description ? (
                <Dialog.Description className="mt-0.5 text-sm text-muted">{description}</Dialog.Description>
              ) : (
                <Dialog.Description className="sr-only">{title}</Dialog.Description>
              )}
            </div>
            <Dialog.Close asChild>
              <Button variant="ghost" size="icon" aria-label="Fechar"><X className="size-5" /></Button>
            </Dialog.Close>
          </header>
          <div className="flex-1 overflow-y-auto p-5">{children}</div>
          {footer && <footer className="flex flex-wrap justify-end gap-2 border-t border-line p-4">{footer}</footer>}
        </Dialog.Content>
      </Dialog.Portal>
    </Dialog.Root>
  )
}

export function Modal({ open, onOpenChange, title, description, children, className }: {
  open: boolean
  onOpenChange: (open: boolean) => void
  title: string
  description?: ReactNode
  children: ReactNode
  className?: string
}) {
  return (
    <Dialog.Root open={open} onOpenChange={onOpenChange}>
      <Dialog.Portal>
        {/* Acima do painel lateral: o modal pode abrir sobre uma Sheet (ex.: comanda). */}
        <Dialog.Overlay className="fixed inset-0 z-[60] animate-fade-in bg-black/40 backdrop-blur-[2px]" />
        <Dialog.Content
          className={cx(
            'fixed left-1/2 top-1/2 z-[70] w-[calc(100%-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2',
            'animate-pop-in rounded-2xl bg-surface p-6 shadow-float',
            className,
          )}
        >
          <Dialog.Title className="font-display text-xl font-semibold text-ink">{title}</Dialog.Title>
          {description ? <Dialog.Description asChild><div className="mt-1 text-muted">{description}</div></Dialog.Description>
            : <Dialog.Description className="sr-only">{title}</Dialog.Description>}
          <div className="mt-5">{children}</div>
        </Dialog.Content>
      </Dialog.Portal>
    </Dialog.Root>
  )
}

/** Confirmação para ações que afetam outras pessoas (ex.: desativar acesso). */
export function ConfirmDialog({ open, onOpenChange, title, description, confirmLabel, tone = 'danger', loading, onConfirm }: {
  open: boolean
  onOpenChange: (open: boolean) => void
  title: string
  description: ReactNode
  confirmLabel: string
  tone?: 'danger' | 'primary'
  loading?: boolean
  onConfirm: () => void
}) {
  return (
    <Modal open={open} onOpenChange={onOpenChange} title={title} description={description}>
      <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
        <Button variant="secondary" onClick={() => onOpenChange(false)}>Cancelar</Button>
        <Button
          variant={tone === 'danger' ? 'secondary' : 'primary'}
          className={tone === 'danger' ? 'border-transparent bg-danger text-white hover:bg-danger hover:opacity-90 dark:text-black' : undefined}
          loading={loading}
          onClick={onConfirm}
        >
          {confirmLabel}
        </Button>
      </div>
    </Modal>
  )
}

/** Menu suspenso simples e acessível (Esc fecha, clique fora fecha, foco volta ao botão). */
export function Menu({ trigger, label, children, align = 'end', side = 'bottom' }: {
  trigger: (props: { onClick: () => void; 'aria-expanded': boolean; 'aria-haspopup': 'menu'; 'aria-label': string }) => ReactNode
  label: string
  children: (close: () => void) => ReactNode
  align?: 'start' | 'end'
  side?: 'top' | 'bottom'
}) {
  const [open, setOpen] = useState(false)
  const ref = useRef<HTMLDivElement>(null)

  useEffect(() => {
    if (!open) return
    const onDown = (e: MouseEvent) => !ref.current?.contains(e.target as Node) && setOpen(false)
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        setOpen(false)
        ref.current?.querySelector<HTMLElement>('[aria-haspopup]')?.focus()
      }
    }
    document.addEventListener('mousedown', onDown)
    document.addEventListener('keydown', onKey)
    ref.current?.querySelector<HTMLElement>('[role="menuitem"]')?.focus()
    return () => {
      document.removeEventListener('mousedown', onDown)
      document.removeEventListener('keydown', onKey)
    }
  }, [open])

  return (
    <div ref={ref} className="relative">
      {trigger({ onClick: () => setOpen((o) => !o), 'aria-expanded': open, 'aria-haspopup': 'menu', 'aria-label': label })}
      {open && (
        <div
          role="menu"
          aria-label={label}
          className={cx(
            'absolute z-30 min-w-52 animate-pop-in rounded-2xl border border-line bg-surface p-1.5 shadow-float',
            align === 'end' ? 'right-0' : 'left-0',
            side === 'bottom' ? 'top-full mt-2' : 'bottom-full mb-2',
          )}
        >
          {children(() => setOpen(false))}
        </div>
      )}
    </div>
  )
}

export function MenuItem({ icon, children, onSelect, tone }: { icon?: ReactNode; children: ReactNode; onSelect: () => void; tone?: 'danger' }) {
  return (
    <button
      type="button"
      role="menuitem"
      onClick={onSelect}
      className={cx(
        'flex min-h-10 w-full items-center gap-3 rounded-xl px-3 text-left text-sm font-medium hover:bg-surface-2 focus:bg-surface-2',
        tone === 'danger' ? 'text-danger' : 'text-ink',
      )}
    >
      {icon}
      {children}
    </button>
  )
}
