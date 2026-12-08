import { Building2, CalendarOff, Contact, History, Home, Palette, Scissors, Settings2, Users } from 'lucide-react'
import type { ReactNode } from 'react'

/** Ícone de cada tela (a lista de telas vem do servidor). */
export function screenIcon(key: string, className = 'size-5'): ReactNode {
  const props = { className, 'aria-hidden': true }
  switch (key) {
    case 'home': return <Home {...props} />
    case 'units': return <Building2 {...props} />
    case 'members': return <Users {...props} />
    case 'audit': return <History {...props} />
    case 'branding': return <Palette {...props} />
    case 'services': return <Scissors {...props} />
    case 'professionals': return <Contact {...props} />
    case 'time_blocks': return <CalendarOff {...props} />
    default: return <Settings2 {...props} />
  }
}
