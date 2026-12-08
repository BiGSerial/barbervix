import { BarberVixIcon } from './BarberVixLogo'

/** Crédito do produto e da empresa: discreto, a marca principal é a da barbearia. */
export function Credit({ className = '' }: { className?: string }) {
  return (
    <p className={`flex items-center gap-1.5 text-xs text-muted ${className}`}>
      <BarberVixIcon className="size-4 rounded" />
      <span>
        <span className="font-display font-semibold text-ink">BarberVix</span> · por{' '}
        <span className="font-medium text-accent">Vixforge Softwares</span>
      </span>
    </p>
  )
}
