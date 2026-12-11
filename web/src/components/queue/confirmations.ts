import type { ReactNode } from 'react'
import type { Visit } from '../../api/types'

export type ConfirmOpts = { title: string; description: ReactNode; confirmLabel: string; tone?: 'danger' | 'primary' }

/** Confirmações das ações que não voltam atrás. */
export const VISIT_CONFIRM: Record<string, (v: Visit) => ConfirmOpts> = {
  finish: (v) => ({ title: `Encerrar o atendimento de ${v.name}?`, confirmLabel: 'Encerrar atendimento', tone: 'primary',
    description: 'O atendimento vai para os finalizados e a comanda segue para o caixa. Confira se lançou todos os serviços e produtos.' }),
  missed: (v) => ({ title: `${v.name} não apareceu?`, confirmLabel: 'Marcar ausente',
    description: 'Sai da chamada e vai para os finalizados como ausente. Só a recepção consegue colocar de volta na fila.' }),
  left: (v) => ({ title: `${v.name} desistiu?`, confirmLabel: 'Marcar desistência',
    description: 'Sai da fila e vai para os finalizados. Só a recepção consegue colocar de volta.' }),
}

