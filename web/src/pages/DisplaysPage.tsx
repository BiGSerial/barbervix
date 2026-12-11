import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { MonitorPlay, MoreHorizontal, Pencil, Plug, PlugZap, Plus, Tv } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'
import { ApiError, api } from '../api/client'
import type { DisplayScreen, Option } from '../api/types'
import { useCurrentOrg } from '../auth/session'
import { ChipSelect } from '../components/forms'
import { PromotionsPanel } from '../components/tv/PromotionsPanel'
import { ConfirmDialog, Menu, MenuItem, Modal, Sheet } from '../components/overlay'
import { Badge, Button, Card, EmptyState, ErrorAlert, ListSkeleton, PageHeader, SelectField, Switch, TextField, Segmented } from '../components/ui'
import { useDocumentTitle } from '../lib/hooks'

type ListResponse = { data: DisplayScreen[]; meta: { sectors_by_unit: Record<string, string[]>; allowed_actions: string[] } }
type Pairing = { code: string; expires_in_sec: number; display: DisplayScreen }

const TONE: Record<DisplayScreen['connection'], 'success' | 'warn' | 'neutral' | 'danger'> = {
  paired: 'success', pairing: 'warn', unpaired: 'neutral', inactive: 'danger',
}

export function DisplaysPage() {
  const org = useCurrentOrg()!
  const client = useQueryClient()
  useDocumentTitle('Painel da TV')
  const [editing, setEditing] = useState<DisplayScreen | 'new' | null>(null)
  const [pairing, setPairing] = useState<Pairing | null>(null)
  const [disconnecting, setDisconnecting] = useState<DisplayScreen | null>(null)

  const list = useQuery({ queryKey: ['displays', org.id], queryFn: () => api.get<ListResponse>(`/organizations/${org.id}/displays`) })
  const units = useQuery({ queryKey: ['units', org.id, 'options'], queryFn: () => api.get<{ data: (Option & { status: string })[] }>(`/organizations/${org.id}/units`) })
  const refresh = () => void client.invalidateQueries({ queryKey: ['displays', org.id] })

  const pair = useMutation({
    mutationFn: (d: DisplayScreen) => api.post<{ data: Pairing }>(`/organizations/${org.id}/displays/${d.id}/pairing`),
    onSuccess: (res) => { setPairing(res.data); refresh() },
    onError: (e) => toast.error(e instanceof ApiError ? e.message : 'Erro ao gerar o código.'),
  })
  const disconnect = useMutation({
    mutationFn: (d: DisplayScreen) => api.post(`/organizations/${org.id}/displays/${d.id}/disconnect`),
    onSuccess: () => { setDisconnecting(null); refresh(); toast.success('TV desconectada.') },
  })

  const tvUrl = `${window.location.origin}/tv`

  return (
    <>
      <PageHeader title="Painel da TV" description="Mostra na TV quem foi chamado, com a cadeira. Só primeiro nome e inicial, nunca telefone ou serviço."
        action={list.data?.meta.allowed_actions.includes('create') && <Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')}>Nova tela</Button>} />

      <Card className="mb-6 flex flex-wrap items-center gap-4 p-4">
        <MonitorPlay className="size-8 text-brand-text" aria-hidden />
        <div className="min-w-0 flex-1">
          <p className="font-semibold text-ink">Na TV, abra o navegador neste endereço</p>
          <p className="font-mono text-lg text-brand-text">{tvUrl}</p>
          <p className="text-sm text-muted">Depois toque em “Conectar TV” aqui e digite o código que aparecer.</p>
        </div>
      </Card>

      {list.isPending ? <ListSkeleton /> : list.error ? <ErrorAlert error={list.error} /> : list.data.data.length === 0 ? (
        <EmptyState icon={<Tv className="size-6" aria-hidden />} title="Nenhuma tela ainda" description="Crie uma tela para cada TV da barbearia."
          action={<Button icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')}>Nova tela</Button>} />
      ) : (
        <Card><ul className="divide-y divide-line">
          {list.data.data.map((d) => (
            <li key={d.id} className="flex flex-wrap items-center gap-3 p-4">
              <Tv className="size-5 text-muted" aria-hidden />
              <div className="min-w-0 flex-1">
                <p className="font-semibold text-ink">{d.name}</p>
                <p className="text-sm text-muted">{d.unit.name}{d.sectors.length ? ` · setores: ${d.sectors.join(', ')}` : ' · todos os setores'}{d.last_seen_label ? ` · ${d.last_seen_label}` : ''}</p>
              </div>
              <Badge tone={TONE[d.connection]}>{d.connection_label}</Badge>
              {d.allowed_actions.includes('pair') && (
                <Button size="sm" variant={d.connection === 'paired' ? 'secondary' : 'primary'} icon={<PlugZap className="size-4" aria-hidden />}
                  loading={pair.isPending && pair.variables?.id === d.id} onClick={() => pair.mutate(d)}>
                  {d.connection === 'paired' ? 'Trocar TV' : 'Conectar TV'}
                </Button>
              )}
              <Menu label={`Opções de ${d.name}`} trigger={(p) => <Button {...p} variant="ghost" size="icon"><MoreHorizontal className="size-5" /></Button>}>
                {(close) => (
                  <>
                    <MenuItem icon={<Pencil className="size-4" />} onSelect={() => { close(); setEditing(d) }}>Editar</MenuItem>
                    {d.allowed_actions.includes('disconnect') && <MenuItem tone="danger" icon={<Plug className="size-4" />} onSelect={() => { close(); setDisconnecting(d) }}>Desconectar TV</MenuItem>}
                  </>
                )}
              </Menu>
            </li>
          ))}
        </ul></Card>
      )}

      {units.data && <PromotionsPanel orgId={org.id} units={units.data.data.filter((u) => u.status === 'active')} />}

      {editing && list.data && units.data && (
        <DisplaySheet orgId={org.id} display={editing === 'new' ? null : editing} units={units.data.data.filter((u) => u.status === 'active')}
          sectorsByUnit={list.data.meta.sectors_by_unit} onClose={() => setEditing(null)}
          onSaved={() => { setEditing(null); refresh(); toast.success('Tela salva.') }} />
      )}
      {pairing && <PairingModal pairing={pairing} tvUrl={tvUrl} onClose={() => { setPairing(null); refresh() }} />}
      <ConfirmDialog open={!!disconnecting} onOpenChange={(o) => !o && setDisconnecting(null)} title="Desconectar a TV?"
        description="A TV volta para a tela de código e para de mostrar as chamadas." confirmLabel="Desconectar"
        loading={disconnect.isPending} onConfirm={() => disconnecting && disconnect.mutate(disconnecting)} />
    </>
  )
}

function PairingModal({ pairing, tvUrl, onClose }: { pairing: Pairing; tvUrl: string; onClose: () => void }) {
  const [left, setLeft] = useState(pairing.expires_in_sec)
  useEffect(() => {
    const id = window.setInterval(() => setLeft((s) => Math.max(0, s - 1)), 1000)
    return () => window.clearInterval(id)
  }, [])
  const mm = `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`
  return (
    <Modal open onOpenChange={(o) => !o && onClose()} title={`Conectar TV · ${pairing.display.name}`}
      description={<>Na TV, abra <strong>{tvUrl}</strong> e digite:</>}>
      <div className="flex flex-col items-center gap-3 py-4">
        <p aria-label={`Código ${pairing.code.split('').join(' ')}`} className="font-mono text-6xl font-bold tracking-[0.3em] text-ink">{pairing.code}</p>
        <p className="text-sm text-muted">{left > 0 ? `Vale por ${mm} e serve uma vez.` : 'Código vencido. Gere outro.'}</p>
        <p className="text-center text-xs text-muted">Gerar um código desconecta a TV que estava nesta tela.</p>
        <Button className="mt-2" onClick={onClose}>Pronto</Button>
      </div>
    </Modal>
  )
}

function DisplaySheet({ orgId, display, units, sectorsByUnit, onClose, onSaved }: {
  orgId: string; display: DisplayScreen | null; units: Option[]; sectorsByUnit: Record<string, string[]>; onClose: () => void; onSaved: () => void
}) {
  const [form, setForm] = useState({
    unit_id: display?.unit.id ?? (units.length === 1 ? units[0].id : ''),
    name: display?.name ?? '',
    sectors: display?.sectors ?? [],
    show_professional: display?.show_professional ?? true,
    sound: display?.sound ?? true,
    highlight_sec: String(display?.highlight_sec ?? 20),
    history_count: String(display?.history_count ?? 6),
    layout: display?.layout ?? 'professionals',
    status: display?.status ?? 'active',
  })
  const save = useMutation({
    mutationFn: () => {
      const body = {
        name: form.name, sectors: form.sectors, show_professional: form.show_professional, sound: form.sound,
        highlight_sec: Number(form.highlight_sec), history_count: Number(form.history_count), layout: form.layout,
      }
      return display
        ? api.patch(`/organizations/${orgId}/displays/${display.id}`, { ...body, status: form.status })
        : api.post(`/organizations/${orgId}/displays`, { ...body, unit_id: form.unit_id })
    },
    onSuccess: onSaved,
  })
  const errors = save.error instanceof ApiError ? save.error.fields : {}
  const sectors = sectorsByUnit[form.unit_id] ?? []
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()} title={display ? 'Editar tela' : 'Nova tela'}
      footer={<><Button variant="secondary" onClick={onClose}>Cancelar</Button><Button loading={save.isPending} onClick={() => save.mutate()}>Salvar</Button></>}>
      <div className="flex flex-col gap-5">
        <ErrorAlert error={save.error && Object.keys(errors).length === 0 ? save.error : null} />
        <TextField label="Nome" placeholder="Ex.: TV da recepção" maxLength={40} value={form.name} error={errors.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
        {!display && units.length > 1 && (
          <SelectField label="Unidade" value={form.unit_id} error={errors.unit_id} onChange={(e) => setForm({ ...form, unit_id: e.target.value, sectors: [] })}>
            <option value="">Escolha…</option>
            {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </SelectField>
        )}
        {sectors.length > 0 && (
          <div>
            <ChipSelect legend="Setores mostrados" options={sectors.map((s) => ({ id: s, name: s }))} selected={form.sectors} error={errors.sectors}
              onToggle={(s) => setForm({ ...form, sectors: form.sectors.includes(s) ? form.sectors.filter((x) => x !== s) : [...form.sectors, s] })} />
            <p className="mt-1 text-sm text-muted">Nenhum marcado = todos. Chamada sem cadeira aparece em todas as telas.</p>
          </div>
        )}
        <div>
          <Segmented label="Modelo da tela" value={form.layout} onChange={(v) => setForm({ ...form, layout: v })}
            options={[{ value: 'professionals', label: 'Profissionais' }, { value: 'calls', label: 'Chamadas' }]} />
          <p className="mt-1 text-sm text-muted">{form.layout === 'professionals'
            ? 'Cards dos profissionais no alto (passam em carrossel se não couberem). Na chamada, a tela mostra a foto grande do profissional e o cliente; fora dela, as promoções.'
            : 'Chamada atual em destaque e lista das últimas chamadas.'}</p>
        </div>
        {form.layout === 'calls' && <Switch label="Mostrar o profissional" checked={form.show_professional} onChange={(v) => setForm({ ...form, show_professional: v })} />}
        <Switch label="Tocar som a cada chamada" description="A TV precisa de um toque na tela depois de ligada para liberar o som." checked={form.sound} onChange={(v) => setForm({ ...form, sound: v })} />
        <div className="grid gap-4 sm:grid-cols-2">
          <SelectField label="Destaque da chamada" value={form.highlight_sec} error={errors.highlight_sec} onChange={(e) => setForm({ ...form, highlight_sec: e.target.value })}>
            {[10, 15, 20, 30, 45, 60, 90, 120].map((s) => <option key={s} value={s}>{s} segundos</option>)}
          </SelectField>
          <SelectField label="Chamadas anteriores" value={form.history_count} error={errors.history_count} onChange={(e) => setForm({ ...form, history_count: e.target.value })}>
            {[0, 3, 4, 5, 6, 8, 10].map((n) => <option key={n} value={n}>{n === 0 ? 'Não mostrar' : n}</option>)}
          </SelectField>
        </div>
        {display && <Switch label="Tela ativa" description="Desativar desconecta a TV na hora." checked={form.status === 'active'} onChange={(v) => setForm({ ...form, status: v ? 'active' : 'inactive' })} />}
      </div>
    </Sheet>
  )
}
