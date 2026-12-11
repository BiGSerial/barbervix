import { CircleUserRound, Sun, CreditCard, Building, BookUser, Building2, CalendarCheck, CalendarDays, CalendarClock, CalendarOff, Contact, Palmtree, History, Home, ListOrdered, MonitorPlay, ReceiptText, Wallet, Landmark, HandCoins, PiggyBank, Percent, CloudOff, Timer, Calculator, TrendingUp, Package, Palette, Scissors, Settings2, UserRound, Users } from 'lucide-react'
import type { ReactNode } from 'react'

/** Ícone de cada tela (a lista de telas vem do servidor). */
export function screenIcon(key: string, className = 'size-5'): ReactNode {
  const props = { className, 'aria-hidden': true }
  switch (key) {
    case 'home': return <Home {...props} />
    case 'my_day': return <Sun {...props} />
    case 'my_profile': return <CircleUserRound {...props} />
    case 'agenda': return <CalendarDays {...props} />
    case 'appointments_today': return <CalendarCheck {...props} />
    case 'clients': return <UserRound {...props} />
    case 'queue': return <ListOrdered {...props} />
    case 'tabs': return <ReceiptText {...props} />
    case 'cash': return <Wallet {...props} />
    case 'finance': return <Landmark {...props} />
    case 'products': return <Package {...props} />
    case 'commissions': return <HandCoins {...props} />
    case 'earnings': return <PiggyBank {...props} />
    case 'my_schedule': return <CalendarClock {...props} />
    case 'time_off_pending': return <Palmtree {...props} />
    case 'margins': return <TrendingUp {...props} />
    case 'attendance': return <Timer {...props} />
    case 'accounting': return <Calculator {...props} />
    case 'commission_rules': return <Percent {...props} />
    case 'offline': return <CloudOff {...props} />
    case 'displays': return <MonitorPlay {...props} />
    case 'units': return <Building2 {...props} />
    case 'members': return <Users {...props} />
    case 'audit': return <History {...props} />
    case 'branding': return <Palette {...props} />
    case 'services': return <Scissors {...props} />
    case 'professionals': return <Contact {...props} />
    case 'time_blocks': return <CalendarOff {...props} />
    case 'counterparties': return <BookUser {...props} />
    case 'fiscal_entities': return <Building {...props} />
    case 'payment_integrations': return <CreditCard {...props} />
    default: return <Settings2 {...props} />
  }
}
