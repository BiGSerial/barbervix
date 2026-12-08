import { useQuery } from '@tanstack/react-query'
import { Printer } from 'lucide-react'
import { useEffect } from 'react'
import { useParams } from 'react-router'
import { api } from '../api/client'
import type { Receipt } from '../api/types'
import { Button, ErrorAlert, Loading } from '../components/ui'
import { useDocumentTitle } from '../lib/hooks'

/** Recibo não fiscal da comanda paga (F18). Tudo vem pronto do servidor. */
export function ReceiptPage() {
  const { orgId = '', tabId = '' } = useParams()
  const query = useQuery({ queryKey: ['receipt', orgId, tabId], queryFn: () => api.get<{ data: Receipt }>(`/organizations/${orgId}/tabs/${tabId}/receipt`) })
  const r = query.data?.data
  useDocumentTitle(r ? `Recibo ${r.number}` : 'Recibo')
  useEffect(() => { document.documentElement.dataset.theme = 'light' }, [])

  return (
    <div className="min-h-dvh bg-bg py-8 print:bg-white print:py-0">
      <div className="mx-auto mb-4 flex max-w-sm justify-end print:hidden">
        <Button icon={<Printer className="size-4" aria-hidden />} onClick={() => window.print()} disabled={!r}>Imprimir</Button>
      </div>
      <article className="mx-auto max-w-sm bg-white p-6 font-mono text-[13px] leading-snug text-black shadow-card print:max-w-none print:p-0 print:shadow-none">
        {query.isPending ? <Loading /> : query.error ? <ErrorAlert error={query.error} /> : r && (
          <>
            <header className="text-center">
              <p className="text-base font-bold">{r.organization.name}</p>
              {r.organization.legal_name !== r.organization.name && <p>{r.organization.legal_name}</p>}
              <p>{r.unit.name}</p>
              {r.unit.address && <p>{r.unit.address}</p>}
            </header>
            <hr className="my-3 border-dashed border-black" />
            <p>Comanda {r.number} · {r.date_label}</p>
            <p>Cliente: {r.client}</p>
            <hr className="my-3 border-dashed border-black" />
            {r.items.map((i, n) => (
              <div key={n} className="mb-1">
                <div className="flex justify-between gap-2"><span>{i.name}</span><span>{i.gross_label}</span></div>
                <div className="flex justify-between gap-2 text-[12px]"><span>  {i.professional ?? ""}</span>{i.adjust_label && <span>{i.adjust_label}</span>}</div>
              </div>
            ))}
            <hr className="my-3 border-dashed border-black" />
            {r.totals.map((t) => <div key={t.label} className="flex justify-between"><span>{t.label}</span><span>{t.value}</span></div>)}
            <div className="mt-1 flex justify-between text-base font-bold"><span>TOTAL</span><span>{r.total_label}</span></div>
            <hr className="my-3 border-dashed border-black" />
            {r.payments.length === 0 ? <p>Sem valor cobrado.</p> : r.payments.map((p, n) => (
              <div key={n}>
                <div className="flex justify-between"><span>{p.method}{p.reference ? ` (${p.reference})` : ''}</span><span>{p.amount_label}</span></div>
                {p.change_label && <div className="flex justify-between text-[12px]"><span>  Recebido {p.received_label}</span><span>Troco {p.change_label}</span></div>}
              </div>
            ))}
            <hr className="my-3 border-dashed border-black" />
            <p className="text-center text-[12px]">{r.notice}</p>
            <p className="mt-2 text-center text-[11px]">BarberVix · por Vixforge Softwares</p>
          </>
        )}
      </article>
    </div>
  )
}
