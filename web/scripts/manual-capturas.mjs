/**
 * Fotos do manual de uso (docs/manual/img).
 *
 * Percorre o sistema com os dados de DEMONSTRAÇÃO (fictícios) e salva uma foto de cada tela descrita
 * no manual. Nunca rode contra um ambiente com dados reais: as fotos vão para o repositório público.
 *
 * Pré-requisitos (ver docs/manual/README.md, "Como atualizar as fotos"):
 *   cd backend && php artisan barbervix:demo-restore   # demonstração com os dados de hoje (S4)
 *   php artisan serve · php artisan reverb:start · cd web && npm run dev
 *   cd web && npm run manual:capturas                  # ou: node scripts/manual-capturas.mjs [prefixo...]
 *
 * Argumentos opcionais filtram as fotos pelo início do nome (ex.: "13-" só refaz a 1.16).
 */
import { chromium } from 'playwright'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const WEB = process.env.MANUAL_WEB_URL ?? 'http://localhost:5173'
// Endereço da barbearia de demonstração (1.37, H1). Com a regra de endereço ligada (ambiente de
// teste), o painel da barbearia só abre nele; o WEB fica para a página e o painel do BarberVix.
const SITE = process.env.MANUAL_SITE_URL ?? WEB
const OUT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../docs/manual/img')
const ONLY = process.argv.slice(2)
const PASSWORD = 'demo12345'
// Opcional: adianta o relógio do navegador (ms), quando o servidor local também roda com o relógio adiantado.
const CLOCK_OFFSET = Number(process.env.MANUAL_CLOCK_OFFSET_MS ?? 0)

if (![WEB, SITE].every((u) => /^http:\/\/([a-z0-9-]+\.)?(localhost|127\.0\.0\.1)(:\d+)?$/.test(u))) {
  console.error('As fotos do manual só podem ser tiradas do ambiente local de demonstração.')
  process.exit(1)
}
fs.mkdirSync(OUT, { recursive: true })

// LANG faz os campos de data do navegador saírem no formato brasileiro (dd/mm/aaaa).
const browser = await chromium.launch({ args: ['--lang=pt-BR'], env: { ...process.env, LANG: 'pt_BR.UTF-8', LANGUAGE: 'pt_BR' } })
const failures = []
const saved = []
const DESKTOP = { viewport: { width: 1280, height: 800 }, locale: 'pt-BR', timezoneId: 'America/Sao_Paulo' }
const PHONE = { viewport: { width: 390, height: 844 }, locale: 'pt-BR', timezoneId: 'America/Sao_Paulo', isMobile: true, hasTouch: true, deviceScaleFactor: 2 }

const settle = async (p, ms = 500) => {
  await p.waitForLoadState('networkidle', { timeout: 6000 }).catch(() => {})
  await p.waitForTimeout(ms)
}
const shot = async (p, name, opts = {}) => {
  if (ONLY.length && !ONLY.some((o) => name.startsWith(o))) return
  await settle(p, 300)
  // Avisos passageiros (toasts) não entram na foto.
  await p.addStyleTag({ content: '[data-sonner-toaster]{display:none!important}' }).catch(() => {})
  await p.screenshot({ path: path.join(OUT, `${name}.png`), ...opts })
  saved.push(name)
}
const step = async (label, fn) => {
  try { await fn() } catch (e) { failures.push(`${label}: ${String(e.message ?? e).split('\n')[0]}`) }
}
const newPage = async (opts) => {
  const ctx = await browser.newContext(opts)
  if (CLOCK_OFFSET) await ctx.clock.install({ time: Date.now() + CLOCK_OFFSET })
  const p = await ctx.newPage()
  p.on('pageerror', (e) => failures.push(`erro na página: ${e.message}`))
  return p
}
const login = async (p, email) => {
  await p.goto(`${SITE}/entrar`)
  await p.fill('input[type=email]', email)
  await p.fill('input[autocomplete=current-password]', PASSWORD)
  await p.click('button[type=submit]')
  await p.waitForURL(/\/o\//)
  await settle(p)
  await dismiss(p)
  return p.url().replace(/(\/o\/[^/]+).*/, '$1')
}
/** Fecha convites de instalação/notificação que aparecem no primeiro acesso. */
const dismiss = async (p) => {
  for (const name of ['Agora não', 'Entendi']) {
    await p.getByRole('button', { name, exact: true }).first().click({ timeout: 800 }).catch(() => {})
  }
}
/** Envia um desenho (gerado no navegador, sem foto real) como imagem: avatares fictícios do manual. */
const uploadDrawing = (p) => async (url, field, extra = {}) => {
  const r = await p.evaluate(async ([url, field, extra]) => {
    const c = document.createElement('canvas'); c.width = 800; c.height = 1000; const g = c.getContext('2d')
    const sky = g.createLinearGradient(0, 0, 800, 1000); sky.addColorStop(0, '#57534e'); sky.addColorStop(1, '#1c1917'); g.fillStyle = sky; g.fillRect(0, 0, 800, 1000)
    g.fillStyle = '#c99a72'; g.beginPath(); g.arc(400, 420, 170, 0, 7); g.fill()
    g.fillStyle = '#1c1917'; g.beginPath(); g.arc(400, 350, 178, Math.PI, 0); g.fill()
    g.fillStyle = '#3f2a1d'; g.beginPath(); g.ellipse(400, 540, 125, 75, 0, 0, Math.PI); g.fill()
    g.fillStyle = '#0f172a'; g.beginPath(); g.ellipse(400, 1010, 340, 270, 0, 0, 7); g.fill()
    const blob = await new Promise((res) => c.toBlob(res, 'image/png'))
    const form = new FormData(); form.append(field, blob, 'desenho.png')
    for (const [k, v] of Object.entries(extra)) form.append(k, v)
    const xsrf = decodeURIComponent(document.cookie.split('; ').find((x) => x.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '')
    const res = await fetch('/api/v1' + url, { method: 'POST', credentials: 'include', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf }, body: form })
    return { status: res.status, body: await res.json().catch(() => null) }
  }, [url, field, extra])
  if (r.status >= 300) throw new Error(`POST ${url} → ${r.status} ${JSON.stringify(r.body).slice(0, 200)}`)
  return r.body?.data
}
const api = (p) => async (method, url, body) => {
  const r = await p.evaluate(async ([method, url, body]) => {
    const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '')
    const res = await fetch('/api/v1' + url, { method, credentials: 'include', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf }, body: body ? JSON.stringify(body) : undefined })
    return { status: res.status, body: await res.json().catch(() => null) }
  }, [method, url, body])
  if (r.status >= 300) throw new Error(`${method} ${url} → ${r.status} ${JSON.stringify(r.body).slice(0, 200)}`)
  return r.body?.data
}

// ---------------------------------------------------------------- 1.1 / 1.1b — entrar, início, preferências
const owner = await newPage(DESKTOP)
await owner.goto(`${SITE}/entrar`)
await shot(owner, '01-entrar')
const base = await login(owner, 'dono@demo.barbervix.local')
const call = api(owner)
const org = (await call('GET', '/me')).organizations[0].id
const O = `/organizations/${org}`
const unit = (await call('GET', `${O}/units`))[0].id
const pros = Object.fromEntries((await call('GET', `${O}/professionals`)).map((p) => [p.display_name, p.id]))
const services = Object.fromEntries((await call('GET', `${O}/services`)).map((s) => [s.name, s.id]))
const clients = (await call('GET', `${O}/clients`)) ?? []
const methods = await call('GET', `${O}/units/${unit}/payment-methods`)
const method = (kind) => methods.find((m) => m.kind === kind)?.id ?? methods[0].id

await step('início', async () => { await owner.goto(`${base}/inicio`); await shot(owner, '01-inicio') })
await step('busca rápida', async () => {
  await owner.keyboard.press('Control+k'); await owner.waitForTimeout(400)
  await owner.keyboard.type('caixa'); await owner.waitForTimeout(400)
  await shot(owner, '01-busca-rapida')
  await owner.keyboard.press('Escape')
})
await step('preferências', async () => { await owner.goto(`${base}/preferencias`); await shot(owner, '01-preferencias') })

// ---------------------------------------------------------------- 1.1 — unidades, equipe, marca
await step('unidades', async () => { await owner.goto(`${base}/unidades`); await shot(owner, '02-unidades') })
await step('equipe', async () => {
  await owner.goto(`${base}/equipe`); await settle(owner)
  await owner.getByRole('button', { name: 'Convidar pessoa' }).first().click(); await owner.waitForTimeout(500)
  await owner.getByLabel('Nome', { exact: true }).fill('Carla Recepção')
  await owner.getByLabel('E-mail de acesso').fill('carla@demo.barbervix.local')
  await owner.getByRole('radio', { name: /Recepção\/Caixa/ }).check()
  await shot(owner, '02-equipe-convidar')
  await owner.getByRole('button', { name: 'Enviar convite' }).click(); await settle(owner, 800)
  await owner.goto(`${base}/equipe`); await shot(owner, '02-equipe')
})
await step('convite pelo link', async () => {
  // Em desenvolvimento o e-mail vai para o log do Laravel (MAIL_MAILER=log): o link sai de lá.
  const log = fs.readFileSync(path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../backend/storage/logs/laravel.log'), 'utf8')
  const token = [...log.matchAll(/\/convite\/([A-Za-z0-9]{48})/g)].pop()?.[1]
  if (!token) throw new Error('link do convite não encontrado no log')
  const m = await newPage(PHONE)
  await m.goto(`${SITE}/convite/${token}`); await settle(m, 800)
  await shot(m, '02-convite')
})
await step('marca', async () => {
  await owner.goto(`${base}/configuracoes/marca`); await shot(owner, '02-marca')
  await owner.getByRole('radio', { name: /Grafite/ }).click(); await settle(owner, 800) // só prévia: não salva
  await owner.getByRole('heading', { name: 'Tema' }).scrollIntoViewIfNeeded()
  await shot(owner, '02-tema')
})

// ---------------------------------------------------------------- 1.2 — cadastros
await step('profissionais', async () => { await owner.goto(`${base}/profissionais`); await shot(owner, '03-profissionais') })
await step('serviços', async () => { await owner.goto(`${base}/servicos`); await shot(owner, '03-servicos') })
await step('folgas', async () => { await owner.goto(`${base}/folgas-e-bloqueios`); await shot(owner, '03-folgas') })
await step('clientes', async () => { await owner.goto(`${base}/clientes`); await shot(owner, '03-clientes') })

// ---------------------------------------------------------------- 1.3 — agenda (horários livres de verdade, calculados pelo servidor)
let appointmentId = null
await step('agendamentos', async () => {
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Sao_Paulo' }).format(new Date())
  let booked = 0
  for (const [i, svc] of ['Corte masculino', 'Corte + Barba'].entries()) {
    const av = await call('GET', `${O}/availability?unit_id=${unit}&date=${today}&service_ids[]=${services[svc]}`)
    const time = av.times[Math.min(av.times.length - 1, 1 + i * 2)]
    if (!time || !clients[i]) continue
    const a = await call('POST', `${O}/appointments`, { unit_id: unit, client_id: clients[i].id, service_ids: [services[svc]], professional_id: time.professional_ids[0], date: today, time: time.time })
    if (i === 0) appointmentId = a.id
    booked++
  }
  if (booked === 0) failures.push('agenda: sem horários livres hoje (rode durante o expediente da unidade de demonstração)')
})
await step('agenda', async () => {
  await owner.goto(`${base}/agenda`); await shot(owner, '04-agenda', { fullPage: true })
  await owner.getByRole('button', { name: 'Agendar' }).first().click(); await owner.waitForTimeout(600)
  await shot(owner, '04-agenda-novo')
  await owner.keyboard.press('Escape')
})

// ---------------------------------------------------------------- 1.4 — presença, check-in por link e fila
const visits = {}
await step('encaixes', async () => {
  for (const [name, display, pro] of [['Ana Clara', null, 'João S.'], ['Bruno Dias', 'Brunão', 'Pedro A.'], ['Diego Reis', null, null]]) {
    const v = await call('POST', `${O}/visits`, { unit_id: unit, name, display_name: display, ...(pro ? { professional_id: pros[pro] } : {}) })
    visits[name] = v.id
  }
})
await step('fila', async () => {
  await owner.goto(`${base}/fila`); await shot(owner, '05-fila', { fullPage: true })
  await owner.getByRole('button', { name: 'Encaixe' }).click(); await owner.waitForTimeout(500)
  await owner.getByLabel('Ou só o nome').fill('Rafael')
  await owner.getByRole('button', { name: 'Corte masculino', exact: true }).click(); await settle(owner, 800)
  await owner.getByRole('status').filter({ hasText: /Vai com|Com / }).waitFor({ timeout: 4000 }).catch(() => {})
  await shot(owner, '05-encaixe')
  await owner.keyboard.press('Escape')
})
await step('remanejar (1.18b)', async () => {
  await owner.goto(`${base}/fila`); await settle(owner)
  await owner.getByRole('button', { name: 'Remanejar' }).first().click(); await owner.waitForTimeout(500)
  await shot(owner, '05-remanejar')
  await owner.keyboard.press('Escape')
})
await step('encerrar fila (1.18)', async () => {
  // Encerra e reabre a fila da unidade só para a foto; o restante do roteiro segue com a fila aberta.
  await call('POST', `${O}/queue/close`, { unit_id: unit })
  await owner.goto(`${base}/fila`); await settle(owner)
  await shot(owner, '05-fila-encerrada')
  await call('POST', `${O}/queue/reopen`, { unit_id: unit })
})
await step('check-in por link', async () => {
  if (!appointmentId) return
  const link = await call('GET', `${O}/appointments/${appointmentId}/check-in-link`)
  const phone = await newPage(PHONE)
  await phone.goto(SITE + link.path)
  await shot(phone, '05-checkin-link')
  await phone.context().close()
})

// ---------------------------------------------------------------- 1.13 — cadeira do dia (profissional no celular)
const pro = await newPage(PHONE)
let proBase = null
await step('cadeira do dia', async () => {
  proBase = await login(pro, 'joao@demo.barbervix.local')
  await pro.goto(`${proBase}/fila`); await settle(pro, 800)
  await shot(pro, '07-cadeira-do-dia')
  await pro.getByRole('radio', { name: /Cadeira 2/ }).click()
  await pro.getByRole('button', { name: 'Confirmar' }).click(); await settle(pro)
  await shot(pro, '07-fila-profissional')
})

// ---------------------------------------------------------------- 1.19 — meus horários (barbeiro no celular)
await step('meus horários', async () => {
  await pro.goto(`${proBase}/meus-horarios`); await settle(pro, 800)
  await shot(pro, '14-meus-horarios')
  await pro.getByRole('button', { name: 'Folga ou férias' }).click(); await pro.waitForTimeout(400)
  await pro.getByLabel('Dia', { exact: true }).fill(new Date(Date.now() + 10 * 864e5).toISOString().slice(0, 10))
  await shot(pro, '14-pedir-folga')
  await pro.getByRole('button', { name: 'Pedir' }).click(); await settle(pro)
  await owner.goto(`${base}/folgas-e-bloqueios`); await settle(owner)
  await shot(owner, '14-pedidos-gerencia')
})

// ---------------------------------------------------------------- 1.5 / 1.11 / 1.12 — painel da TV
// A demonstração (S4) começa com o João atendendo: termina esse atendimento para ele chamar o próximo.
let called = null
await step('liberar o João', async () => {
  const { active } = await call('GET', `${O}/queue?unit_id=${unit}`)
  for (const v of active.filter((x) => x.professional?.id === pros['João S.'])) {
    if (v.status === 'called') await call('POST', `${O}/visits/${v.id}/transition`, { action: 'start' })
    await call('POST', `${O}/visits/${v.id}/transition`, { action: 'finish' })
  }
})
const tv = await newPage({ viewport: { width: 1920, height: 1080 }, locale: 'pt-BR', timezoneId: 'America/Sao_Paulo' })
await step('painel da TV', async () => {
  const display = await call('POST', `${O}/displays`, { unit_id: unit, name: 'TV da recepção', highlight_sec: 8 })
  await owner.goto(`${base}/configuracoes/painel`); await shot(owner, '06-painel-config')
  // 1.35: promoções que a TV alterna fora das chamadas (a demonstração já traz três)
  await owner.getByRole('heading', { name: 'Promoções na TV' }).scrollIntoViewIfNeeded(); await owner.waitForTimeout(800)
  await shot(owner, '06-promocoes')
  await owner.getByRole('button', { name: 'Nova promoção' }).click(); await owner.waitForTimeout(500)
  await owner.getByLabel('Título').fill('Hidratação de barba'); await owner.getByLabel('Destaque (opcional)').fill('R$ 25,00')
  await owner.getByLabel('Texto (opcional)').fill('Toalha quente e óleo. Peça ao seu barbeiro.')
  await shot(owner, '06-promocao-nova')
  await owner.keyboard.press('Escape')
  // 1.35: foto (desenho fictício) do João no painel e de um cliente que autorizou
  await uploadDrawing(pro)('/me/photo', 'photo'); await api(pro)('PATCH', '/me/photo', { visibility: 'team_and_tv' })
  const rafael = await call('POST', `${O}/clients`, { name: 'Rafael Moreira', phone: '27981234567' })
  await uploadDrawing(owner)(`${O}/clients/${rafael.id}/photo`, 'photo', { consent: '1' })
  await owner.goto(`${base}/clientes`); await settle(owner)
  await owner.getByRole('searchbox', { name: 'Buscar cliente' }).fill('Rafael Moreira'); await settle(owner, 1000)
  await owner.getByRole('button', { name: /Rafael Moreira/ }).first().click(); await settle(owner, 1000)
  await shot(owner, '03-cliente-foto-tv')
  await owner.keyboard.press('Escape')
  const rafaelVisit = await call('POST', `${O}/visits`, { unit_id: unit, client_id: rafael.id, professional_id: pros['João S.'] })
  await call('POST', `${O}/visits/${rafaelVisit.id}/reassign`, { professional_id: pros['João S.'], priority: true })
  const { code } = await call('POST', `${O}/displays/${display.id}/pairing`)
  await tv.goto(`${SITE}/tv`); await shot(tv, '06-tv-codigo')
  await tv.fill('#tv-code', code); await tv.click('button[type=submit]'); await settle(tv, 2000)
  await tv.mouse.click(5, 5)
  await shot(tv, '06-tv-cards')
  called = await call('POST', `${O}/queue/call-next`, { unit_id: unit, professional_id: pros['João S.'], request_id: crypto.randomUUID() })
  // sem tempo real a TV consulta a cada 5 s: espera o palco da chamada e as animações de entrada
  await tv.locator('section[aria-live="assertive"]').waitFor({ timeout: 12000 }); await tv.waitForTimeout(2500)
  await shot(tv, '06-tv-chamada')
})

// ---------------------------------------------------------------- 1.6 — atendimento e comanda
let tabId = null
await step('comanda', async () => {
  // quem o João chamou na TV
  await call('POST', `${O}/visits/${called.id}/transition`, { action: 'start' })
  const open = (await call('GET', `${O}/tabs`)).find((t) => t.status === 'open' && t.name === called.name)
  tabId = open.id
  let tab = await call('GET', `${O}/tabs/${tabId}`)
  tab = await call('POST', `${O}/tabs/${tabId}/items`, { version: tab.version, id: crypto.randomUUID(), service_id: services['Corte + Barba'], quantity: 1 })
  await owner.goto(`${base}/comandas`); await shot(owner, '08-comandas')
  await owner.getByRole('button', { name: new RegExp(called.name.split(' ')[0]) }).first().click(); await settle(owner, 800)
  await shot(owner, '08-comanda')
  await owner.keyboard.press('Escape')
  await call('POST', `${O}/visits/${called.id}/transition`, { action: 'finish' })
})

// ---------------------------------------------------------------- 1.7 — caixa, pagamento registrado e recibo
await step('caixa', async () => {
  // A demonstração (S4) já vem com o caixa aberto: fecha conferido para a foto do caixa fechado.
  const current = await call('GET', `${O}/cash?unit_id=${unit}`)
  if (current.session) {
    const { expected } = await call('GET', `${O}/cash-sessions/${current.session.id}`)
    await call('POST', `${O}/cash-sessions/${current.session.id}/close`, { request_id: crypto.randomUUID(), counts: expected.map((r) => ({ method_id: r.method_id, informed_cents: r.expected_cents })) })
  }
  await owner.goto(`${base}/caixa`); await shot(owner, '09-caixa-fechado')
  await owner.getByLabel('Dinheiro na gaveta (troco)').fill('100,00')
  await owner.getByRole('button', { name: 'Abrir caixa' }).click(); await settle(owner, 800)
  await shot(owner, '09-caixa-aberto')
  await owner.getByRole('button', { name: /Receber/ }).first().click(); await settle(owner, 800)
  await owner.getByRole('button', { name: /^Receber R\$/ }).click(); await settle(owner, 800)
  await owner.getByRole('button', { name: 'Pix' }).first().click().catch(() => {})
  await shot(owner, '09-receber')
  await owner.getByRole('button', { name: 'Confirmar recebimento' }).click(); await settle(owner, 1000)
  const [receipt] = await Promise.all([owner.context().waitForEvent('page'), owner.getByRole('link', { name: 'Recibo' }).click()])
  await settle(receipt, 1000); await shot(receipt, '09-recibo', { fullPage: true }); await receipt.close()
  await owner.keyboard.press('Escape')
})
// Mais dois atendimentos pagos, para comissão e margem terem números.
await step('atendimentos pagos', async () => {
  for (const name of ['Marcos Lima', 'Paulo Reis']) {
    await call('POST', `${O}/visits`, { unit_id: unit, name, professional_id: pros['João S.'] })
    const v = await call('POST', `${O}/queue/call-next`, { unit_id: unit, professional_id: pros['João S.'], request_id: crypto.randomUUID() })
    await call('POST', `${O}/visits/${v.id}/transition`, { action: 'start' })
    const open = (await call('GET', `${O}/tabs`)).find((t) => t.status === 'open' && t.name === v.name)
    let tab = await call('GET', `${O}/tabs/${open.id}`)
    tab = await call('POST', `${O}/tabs/${tab.id}/items`, { version: tab.version, id: crypto.randomUUID(), service_id: services['Corte masculino'], quantity: 1 })
    await call('POST', `${O}/visits/${v.id}/transition`, { action: 'finish' })
    tab = await call('GET', `${O}/tabs/${tab.id}`)
    await call('POST', `${O}/tabs/${tab.id}/pay`, { version: tab.version, request_id: crypto.randomUUID(), parts: [{ method_id: method('pix'), amount_cents: tab.totals.total_cents }] })
  }
})

// Cada pagamento do movimento abre a comanda com o que foi comprado (1.22).
await step('detalhe do pagamento (1.22)', async () => {
  await owner.goto(`${base}/caixa`); await settle(owner)
  await owner.getByRole('button', { name: /^Ver comanda/ }).first().click(); await owner.waitForTimeout(800)
  await shot(owner, '09-pagamento-detalhe')
  await owner.keyboard.press('Escape')
})

// Fechamento com conferência cega: a comissão só é liberada com o caixa fechado (1.8).
await step('fechar caixa', async () => {
  await owner.goto(`${base}/caixa`); await settle(owner)
  await owner.getByRole('button', { name: 'Fechar caixa' }).click(); await owner.waitForTimeout(600)
  // 1.34: passo a passo, com o somador de notas e moedas
  await owner.getByRole('button', { name: 'Contar notas e moedas' }).click()
  await owner.getByLabel('Quantidade de R$ 50,00').fill('2'); await owner.getByLabel('Quantidade de R$ 20,00').fill('3'); await owner.getByLabel('Quantidade de R$ 5,00').fill('4')
  await shot(owner, '09-fechar-caixa')
  await owner.keyboard.press('Escape')
  const { session } = await call('GET', `${O}/cash?unit_id=${unit}`)
  const { expected } = await call('GET', `${O}/cash-sessions/${session.id}`)
  await call('POST', `${O}/cash-sessions/${session.id}/close`, { request_id: crypto.randomUUID(), counts: expected.map((r) => ({ method_id: r.method_id, informed_cents: r.expected_cents })) })
  await owner.reload(); await shot(owner, '09-caixa-historico', { fullPage: true })
  await owner.getByRole('button', { name: /Sem diferença|Diferença/ }).first().click(); await settle(owner, 600)
  await shot(owner, '09-fechamento-resultado')
  await owner.keyboard.press('Escape')
})

// ---------------------------------------------------------------- 1.8 / 1.14 / 1.15 — comissão, conta do profissional e acerto
const rec = await newPage(DESKTOP)
await step('consumo da equipe', async () => {
  const rbase = await login(rec, 'recepcao@demo.barbervix.local')
  await rec.goto(`${rbase}/produtos`); await settle(rec)
  await rec.getByRole('button', { name: 'Retiradas da equipe' }).click(); await settle(rec)
  await rec.getByRole('button', { name: 'Lançar retirada' }).click(); await settle(rec)
  const dlg = rec.getByRole('dialog').last()
  await dlg.getByLabel('Profissional').selectOption(pros['João S.'])
  await dlg.getByRole('button', { name: /Refrigerante/ }).click(); await rec.waitForTimeout(300)
  await dlg.getByLabel('Quantidade').selectOption('2')
  await shot(rec, '12-consumo')
  await dlg.getByRole('button', { name: 'Lançar na conta' }).click(); await settle(rec)
})
await step('regras de comissão', async () => { await owner.goto(`${base}/configuracoes/comissao`); await shot(owner, '10-regras') })
await step('comissões e acerto', async () => {
  await owner.goto(`${base}/comissoes`); await settle(owner)
  await owner.getByRole('button', { name: 'Registrar vale ou bônus' }).click(); await owner.waitForTimeout(500)
  const d = owner.getByRole('dialog').last()
  await d.getByLabel('Profissional').selectOption(pros['João S.'])
  await d.getByLabel('Valor').fill('1000'); await d.getByLabel('Descrição').fill('Vale para o almoço')
  await shot(owner, '10-vale')
  await d.getByRole('button', { name: 'Registrar' }).click(); await settle(owner)
  await shot(owner, '10-comissoes') // com duas semanas de histórico (S4) a página inteira fica longa demais
  // 1.34: pagar profissional em 3 passos
  await owner.getByRole('button', { name: 'Pagar profissional' }).first().click(); await owner.waitForTimeout(500)
  const pay = owner.getByRole('dialog').last()
  await pay.getByText('João S.', { exact: true }).click()
  await pay.getByRole('button', { name: 'Continuar' }).click(); await settle(owner, 1200)
  await shot(owner, '10-acerto')
  await pay.getByRole('button', { name: 'Continuar' }).click(); await owner.waitForTimeout(300)
  await pay.getByRole('button', { name: 'Gerar recibo' }).click(); await settle(owner, 1000)
  await shot(owner, '10-recibo-gerado')
  await pay.getByRole('button', { name: 'Concluir' }).click(); await settle(owner)
})
await step('meus ganhos e assinatura', async () => {
  await pro.goto(`${proBase}/meus-ganhos`); await settle(pro, 1000); await dismiss(pro)
  await shot(pro, '10-meus-ganhos')
  await pro.getByRole('button', { name: /R-000001/ }).click(); await settle(pro)
  await pro.getByRole('button', { name: 'Assinar', exact: true }).click(); await pro.waitForTimeout(500)
  await pro.getByRole('checkbox').check()
  const box = await pro.locator('canvas').boundingBox()
  await pro.mouse.move(box.x + 30, box.y + 110); await pro.mouse.down()
  for (let i = 0; i <= 40; i++) await pro.mouse.move(box.x + 30 + i * 7, box.y + 95 - Math.sin(i / 4) * 35)
  await pro.mouse.up()
  await shot(pro, '10-assinar')
  await pro.getByLabel('Sua senha do BarberVix').fill(PASSWORD)
  await pro.getByRole('button', { name: 'Assinar recibo' }).click(); await settle(pro, 1000)
  await shot(pro, '10-assinado')
})

// ---------------------------------------------------------------- 1.10 — produtos e estoque
await step('produtos', async () => {
  await owner.goto(`${base}/produtos`); await shot(owner, '12-produtos')
  const search = owner.getByRole('searchbox', { name: 'Buscar por nome ou código' })
  await search.fill('7891000000014'); await search.press('Enter'); await settle(owner, 800)
  await shot(owner, '12-produto')
  await owner.getByRole('button', { name: 'Entrada' }).click(); await settle(owner)
  await owner.getByLabel('Quantas unidades estão entrando').fill('12')
  await owner.getByLabel('Valor total pago (opcional)').fill('199,90')
  await shot(owner, '12-reposicao')
  await owner.keyboard.press('Escape'); await owner.keyboard.press('Escape')
  await owner.getByRole('button', { name: 'Retiradas da equipe' }).click(); await settle(owner, 800)
  await shot(owner, '12-retiradas')
  await owner.keyboard.press('Escape')
  await owner.getByRole('button', { name: 'Preços e margem' }).click(); await settle(owner)
  await owner.getByRole('button', { name: 'Ver prévia' }).click(); await settle(owner, 800)
  await shot(owner, '12-precos')
  await owner.keyboard.press('Escape')
})
// 1.34: receber mercadoria da nota do fornecedor, com a conta da compra
await step('receber mercadoria', async () => {
  await owner.goto(`${base}/produtos?receber=1`); await settle(owner)
  const dlg = owner.getByRole('dialog').last()
  await dlg.getByLabel('Número da nota (opcional)').fill('4521')
  await dlg.getByRole('button', { name: 'Continuar' }).click(); await owner.waitForTimeout(300)
  for (const term of ['Pomada', 'Óleo']) {
    await dlg.getByLabel('Buscar produto').fill(term); await settle(owner, 900)
    await dlg.locator('ul.absolute button').first().click(); await owner.waitForTimeout(400)
  }
  await dlg.getByLabel('Quantidade').nth(0).fill('12'); await dlg.getByLabel('Valor pago (total)').nth(0).fill('19990')
  await dlg.getByLabel('Quantidade').nth(1).fill('6'); await dlg.getByLabel('Valor pago (total)').nth(1).fill('12000')
  await shot(owner, '12-receber-mercadoria')
  await dlg.getByRole('button', { name: 'Continuar' }).click(); await owner.waitForTimeout(300)
  await shot(owner, '12-receber-pagamento')
  await dlg.getByRole('button', { name: 'Dar entrada' }).click(); await settle(owner, 1000)
  await shot(owner, '12-mercadoria-recebida')
  await dlg.getByRole('button', { name: 'Concluir' }).click()
})

// ---------------------------------------------------------------- 1.16 — ficha técnica e margem
await step('ficha técnica', async () => {
  await owner.goto(`${base}/servicos`); await settle(owner)
  await owner.getByRole('button', { name: 'Opções de Barba' }).click()
  await owner.getByText('Ficha técnica e margem').click(); await settle(owner, 800)
  await shot(owner, '13-ficha')
  await owner.keyboard.press('Escape')
})
await step('margens', async () => { await owner.goto(`${base}/margens`); await shot(owner, '13-margens', { fullPage: true }) })

// ---------------------------------------------------------------- 1.9 — contingência offline
await step('contingência', async () => {
  await owner.goto(`${base}/configuracoes/offline`); await settle(owner)
  await owner.getByLabel('PIN', { exact: true }).fill('2580'); await owner.getByRole('button', { name: 'Salvar' }).click(); await settle(owner)
  await owner.getByRole('button', { name: 'Usar este aparelho como contingência' }).click(); await settle(owner, 1500)
  await shot(owner, '11-offline-config')
  await owner.goto(`${SITE}/contingencia`); await settle(owner, 1200)
  await owner.context().setOffline(true)
  await owner.getByLabel('PIN offline').fill('2580'); await owner.getByRole('button', { name: 'Entrar' }).click(); await owner.waitForTimeout(1200)
  await shot(owner, '11-contingencia')
  await owner.context().setOffline(false)
})

// ---------------------------------------------------------------- histórico (com tudo o que foi feito acima)
await step('histórico', async () => {
  await owner.goto(`${base}/auditoria`); await settle(owner)
  await owner.locator('li button[aria-expanded]').first().click().catch(() => {})
  await shot(owner, '02-historico')
})
// ---------------------------------------------------------------- 1.23 — financeiro
// Financeiro (1.23): contas a pagar e gastos fixos (cenário da demonstração).
await step('financeiro (1.23)', async () => {
  await owner.goto(`${base}/financeiro?area=accounts&ver=payable`); await settle(owner, 800) // a tela abre no Resumo
  await shot(owner, '16-contas-a-pagar', { fullPage: true })
  await owner.getByRole('button', { name: /Salário da recepção/ }).first().click(); await owner.waitForTimeout(800)
  await owner.getByRole('button', { name: 'Pagar', exact: true }).click(); await owner.waitForTimeout(600)
  await shot(owner, '16-pagar-conta')
  await owner.keyboard.press('Escape'); await owner.keyboard.press('Escape')
  await owner.goto(`${base}/financeiro?area=accounts&ver=recurring`); await settle(owner)
  await shot(owner, '16-gastos-fixos')
})

// ---------------------------------------------------------------- 1.24–1.33 — ERP (dados fictícios)
// Telas longas: janela alta em vez de fullPage (o menu lateral fixo não se repete no meio da foto).
const tall = async (p, name, height = 1500) => {
  await p.setViewportSize({ width: 1280, height }); await settle(p, 400)
  await shot(p, name)
  await p.setViewportSize(DESKTOP.viewport)
}
await step('erp financeiro', async () => {
  // Áreas e seções pelo endereço (?area=…&ver=…), o mesmo que os atalhos do Resumo usam.
  for (const [where, name, h] of [['', '17-painel', 1650], ['area=more&ver=dre', '17-dre', 1700], ['area=accounts&ver=receivable', '17-contas-a-receber', 800],
    ['area=more&ver=ledger', '17-lancamentos', 800], ['area=more&ver=reconciliation', '17-conciliacao', 800], ['area=accountant&ver=documents', '17-documentos', 800],
    ['area=more&ver=setup', '17-contas-e-plano', 1400]]) {
    await owner.goto(`${base}/financeiro${where ? `?${where}` : ''}`); await settle(owner, 800)
    await tall(owner, name, h)
  }
})
await step('fechamento e pacote', async () => {
  await owner.goto(`${base}/financeiro?area=accountant&ver=closing`); await settle(owner, 1000)
  await tall(owner, '18-fechamento', 1100)
  await owner.getByRole('button', { name: 'Gerar pacote' }).click({ timeout: 3000 }).catch(() => {})
  await owner.getByText('Pronto', { exact: true }).first().waitFor({ timeout: 30000 }).catch(() => {})
  await tall(owner, '18-pacote', 1450)
  await owner.goto(`${base}/contabilidade`); await settle(owner, 800)
  await tall(owner, '18-portal-contador', 1000)
})
await step('nfse', async () => {
  // um rascunho de DPS para a foto (validado no XSD; nada é transmitido)
  const entity = (await call('GET', `${O}/fiscal-entities`))[0]
  const month = new Date().toLocaleDateString('sv-SE').slice(0, 7)
  const view = await call('GET', `${O}/fiscal/nfse?fiscal_entity_id=${entity.id}&month=${month}`)
  const candidate = view.candidates.find((c) => !c.blocked)
  if (candidate && view.documents.length === 0) await call('POST', `${O}/fiscal/nfse/documents`, { tab_id: candidate.tab_id })
  await owner.goto(`${base}/financeiro?area=nfse`); await settle(owner, 1000)
  await tall(owner, '19-nfse', 1300)
  await owner.getByRole('button', { name: 'Configurar' }).click(); await settle(owner, 500)
  await tall(owner, '19-nfse-configuracao', 1300)
})
await step('cobrança externa (simulador)', async () => {
  // caixa aberto e uma comanda aguardando pagamento
  const current = await call('GET', `${O}/cash?unit_id=${unit}`)
  if (!current.session) await call('POST', `${O}/cash/open`, { unit_id: unit, opening_cents: 10000 })
  await call('POST', `${O}/visits`, { unit_id: unit, name: 'Rafael Souza', professional_id: pros['João S.'] })
  const v = await call('POST', `${O}/queue/call-next`, { unit_id: unit, professional_id: pros['João S.'], request_id: crypto.randomUUID() })
  await call('POST', `${O}/visits/${v.id}/transition`, { action: 'start' })
  const open = (await call('GET', `${O}/tabs`)).find((t) => t.status === 'open' && t.name === v.name)
  const tab = await call('GET', `${O}/tabs/${open.id}`)
  await call('POST', `${O}/tabs/${tab.id}/items`, { version: tab.version, id: crypto.randomUUID(), service_id: services['Corte masculino'], quantity: 1 })
  await call('POST', `${O}/visits/${v.id}/transition`, { action: 'finish' })
  await owner.goto(`${base}/caixa`); await settle(owner)
  await owner.getByRole('button', { name: /Receber/ }).first().click(); await settle(owner, 800)
  await owner.getByRole('button', { name: /^Receber R\$/ }).click(); await settle(owner, 800)
  await owner.getByRole('button', { name: 'Cobrar no simulador' }).click(); await settle(owner, 1000)
  await shot(owner, '19-cobranca-simulador')
  await owner.getByRole('button', { name: 'Cancelar cobrança' }).click(); await settle(owner, 800) // não deixa cobrança pendente
  // autoatendimento: QR do link na tela do balcão e a página do cliente no celular (simulador; nada é cobrado)
  await owner.getByRole('button', { name: 'Cliente paga pelo celular' }).click(); await settle(owner, 800)
  await owner.getByAltText('QR Code do link de pagamento').scrollIntoViewIfNeeded()
  await shot(owner, '19-link-cliente')
  await owner.keyboard.press('Escape')
  const link = await call('POST', `${O}/tabs/${tab.id}/checkout/link`, { version: (await call('GET', `${O}/tabs/${tab.id}`)).version })
  const phone = await newPage(PHONE)
  await phone.goto(link.url); await settle(phone, 800)
  await shot(phone, '19-pagar-celular')
  await phone.getByRole('button', { name: /Pix/ }).first().click(); await settle(phone, 1000)
  await shot(phone, '19-pagar-celular-pix')
  await phone.getByRole('button', { name: /Cancelar e escolher/ }).click().catch(() => {}); await settle(phone, 600)
  await phone.context().close()
})
await step('maquininhas e pix (integração desligada)', async () => {
  await owner.goto(`${base}/configuracoes/pagamentos`); await settle(owner, 800)
  await shot(owner, '19-maquininhas-e-pix')
})
await step('atendimento (1.26)', async () => { await owner.goto(`${base}/atendimento`); await settle(owner, 800); await tall(owner, '20-atendimento', 1300) })

// ---------------------------------------------------------------- S3/1.38 — painel BarberVix (conta da plataforma)
await step('painel barbervix', async () => {
  const v = await newPage()
  await v.goto(`${WEB}/entrar`)
  await v.fill('input[type=email]', 'vixforge@demo.barbervix.local')
  await v.fill('input[autocomplete=current-password]', PASSWORD)
  await v.click('button[type=submit]')
  await v.waitForURL(/\/vixforge/); await settle(v)
  await shot(v, '15-painel-vixforge')
  await v.getByRole('button', { name: 'Novo cliente' }).click()
  await v.getByLabel('Nome da barbearia').fill('Navalha de Ouro') // só preenche: não cadastra
  await v.getByLabel('Nome do responsável').fill('Carlos Lima')
  await v.getByLabel('E-mail do responsável').fill('carlos@exemplo.com')
  await settle(v, 900)
  await shot(v, '15-nova-barbearia')
  await v.keyboard.press('Escape')
  // 1.38: planos; ficha de um cliente real (o primeiro da lista que não é demonstração)
  await v.getByRole('tab', { name: 'Planos' }).click(); await settle(v, 600)
  await shot(v, '15-planos')
  await v.getByRole('tab', { name: 'Clientes' }).click(); await settle(v, 600)
  const real = v.locator('li button').filter({ hasNotText: 'Demonstração' }).first()
  if (await real.count()) {
    await real.click(); await settle(v, 600)
    await shot(v, '15-barbearia')
    await v.getByRole('tab', { name: 'Plano e cobrança' }).click(); await settle(v, 800)
    await shot(v, '15-cobranca')
    await v.getByRole('tab', { name: 'Consumo' }).click(); await settle(v, 900)
    await v.setViewportSize({ width: 1280, height: 1560 }); await settle(v, 500) // a ficha rola por dentro: tela alta mostra os gráficos
    await shot(v, '15-consumo')
    await v.setViewportSize({ width: 1280, height: 720 })
    await v.keyboard.press('Escape')
  }
  await v.getByText('Barbearia Demo').first().click(); await settle(v, 600)
  await v.getByRole('tab', { name: 'Acessos da demonstração' }).click(); await settle(v, 800)
  await shot(v, '15-acessos-demo')
  await v.keyboard.press('Escape')
  // 1.40: monitoramento do sistema (tela alta para mostrar as quatro partes)
  await v.getByRole('tab', { name: 'Sistema' }).click(); await settle(v, 1500)
  await v.setViewportSize({ width: 1280, height: 2300 }); await settle(v, 600)
  await shot(v, '15-sistema')
  await v.setViewportSize({ width: 1280, height: 720 })
  await v.context().close()
})
// 1.38: aviso de mensalidade visto pelo dono (só com uma barbearia real em atraso no banco local)
if (process.env.MANUAL_BILLING_OWNER) await step('aviso de mensalidade', async () => {
  const o = await newPage()
  await o.goto(`${process.env.MANUAL_BILLING_SITE ?? SITE}/entrar`)
  await o.fill('input[type=email]', process.env.MANUAL_BILLING_OWNER)
  await o.fill('input[autocomplete=current-password]', PASSWORD)
  await o.click('button[type=submit]')
  await o.waitForURL(/\/o\//); await settle(o, 900); await dismiss(o)
  await shot(o, '15-aviso-mensalidade')
  await o.context().close()
})
// ---------------------------------------------------------------- 1.36 — espaço do profissional, gráficos e link do cliente
await step('meu dia e meu perfil (1.36)', async () => {
  const pro = await newPage(DESKTOP)
  const pbase = await login(pro, 'joao@demo.barbervix.local')
  await pro.goto(`${pbase}/meu-dia`); await settle(pro, 900)
  await tall(pro, '21-meu-dia', 1250)
  await pro.goto(`${pbase}/meu-perfil`); await settle(pro, 900)
  await shot(pro, '21-meu-perfil')
  await pro.getByRole('button', { name: 'Editar apresentação' }).click(); await settle(pro, 500)
  await pro.getByLabel('Frase de destaque').fill('Degradê e barba na navalha')
  await shot(pro, '21-apresentacao')
  await pro.keyboard.press('Escape')
  await pro.context().close()
  const cel = await newPage(PHONE)
  const cbase = await login(cel, 'joao@demo.barbervix.local')
  await cel.goto(`${cbase}/meu-dia`); await settle(cel, 900)
  await shot(cel, '21-meu-dia-celular')
  await cel.context().close()
})
await step('gráficos do início (1.36)', async () => {
  await owner.goto(`${base}/inicio`); await settle(owner, 1200)
  await owner.getByRole('heading', { name: 'Como vai a barbearia' }).scrollIntoViewIfNeeded()
  await owner.setViewportSize({ width: 1280, height: 1250 }); await settle(owner, 500)
  await owner.getByRole('heading', { name: 'Como vai a barbearia' }).evaluate((h) => h.closest('section').scrollIntoView())
  await shot(owner, '21-graficos')
  await owner.setViewportSize(DESKTOP.viewport)
})
await step('páginas, cadastros e área do cliente (1.37)', async () => {
  // E-mails de teste caem no Mailpit local (docker compose); nada sai para a internet.
  const MAILPIT = process.env.MANUAL_MAILPIT_URL ?? 'http://localhost:8025'
  const lastLink = async (to, pattern) => {
    for (let i = 0; i < 20; i++) {
      const list = await (await fetch(`${MAILPIT}/api/v1/search?query=${encodeURIComponent('to:' + to)}`)).json()
      for (const m of list.messages ?? []) {
        const full = await (await fetch(`${MAILPIT}/api/v1/message/${m.ID}`)).json()
        const found = full.Text.match(pattern)
        if (found) return { link: found[0], id: m.ID }
      }
      await new Promise((r) => setTimeout(r, 1000))
    }
    throw new Error('e-mail não chegou ao Mailpit')
  }
  const sub = 'barbearia-demo'
  const visitor = await newPage(DESKTOP)
  await visitor.goto(`${WEB}/`); await settle(visitor, 800)
  await shot(visitor, '22-pagina-barbervix')
  await visitor.goto(SITE === WEB ? `${SITE}/b/${sub}` : `${SITE}/`); await settle(visitor, 900)
  await shot(visitor, '22-pagina-barbearia', { fullPage: true })
  const email = `cliente.manual.${Date.now()}@exemplo.com`
  await visitor.getByRole('button', { name: 'Quero me cadastrar' }).first().click()
  await visitor.getByLabel('Nome', { exact: true }).fill('Marina Rocha')
  await visitor.getByLabel('E-mail', { exact: true }).fill(email)
  await visitor.getByRole('checkbox').check()
  await shot(visitor, '22-cadastro-cliente')
  await visitor.getByRole('button', { name: 'Cadastrar' }).click()
  await visitor.getByText('Enviamos um link').waitFor()
  const mail = await lastLink(email, /http\S+\/cliente\/confirmar\/\S+/)
  await visitor.goto(`${MAILPIT}/view/${mail.id}.html`); await visitor.setViewportSize({ width: 700, height: 640 }); await settle(visitor, 400)
  await shot(visitor, '22-email-cliente')
  await visitor.setViewportSize(DESKTOP.viewport)
  await visitor.context().close()
  const phone = await newPage(PHONE)
  await phone.goto(mail.link.replace(/^http:\/\/[^/]+/, SITE)); await phone.getByRole('heading', { name: /Olá, Marina/ }).waitFor(); await settle(phone, 600)
  await shot(phone, '22-minha-area')
  await phone.goto(SITE === WEB ? `${SITE}/b/${sub}` : `${SITE}/`); await settle(phone, 800)
  await shot(phone, '22-pagina-barbearia-celular')
  await phone.context().close()

  const proPage = await newPage(DESKTOP)
  const proEmail = `pro.manual.${Date.now()}@exemplo.com`
  await proPage.goto(SITE === WEB ? `${SITE}/cadastro?barbearia=${sub}` : `${SITE}/cadastro`); await settle(proPage)
  await proPage.getByLabel('Seu nome').fill('Téo Navalha')
  await proPage.getByLabel('E-mail', { exact: true }).fill(proEmail)
  await proPage.getByLabel('Senha', { exact: true }).fill('Navalha2026x')
  await proPage.getByRole('checkbox').check()
  await shot(proPage, '22-criar-conta')
  await proPage.getByRole('button', { name: 'Criar conta' }).click(); await proPage.getByText('Confira seu e-mail').waitFor()
  const confirmLink = (await lastLink(proEmail, /http\S+\/confirmar-conta\/\S+/)).link
  await proPage.goto(confirmLink.replace(/^http:\/\/[^/]+/, SITE)); await proPage.getByText('Seu pedido foi enviado').waitFor(); await settle(proPage, 900)
  await shot(proPage, '22-pedido-entrada')
  await proPage.context().close()

  await owner.goto(`${base}/equipe`); await owner.getByText('Téo Navalha').first().waitFor(); await settle(owner, 600)
  await shot(owner, '22-pedidos-equipe')
  await owner.getByRole('button', { name: 'Aceitar' }).first().click(); await settle(owner, 600)
  await shot(owner, '22-aceitar-pedido')
  await owner.keyboard.press('Escape')
  await owner.goto(`${base}/configuracoes/marca`); await settle(owner, 900)
  await owner.getByText('Página da barbearia').first().scrollIntoViewIfNeeded(); await settle(owner, 300)
  await shot(owner, '22-marca-pagina')
})
await step('início no celular', async () => {
  const m = await newPage(PHONE)
  const mbase = await login(m, 'dono@demo.barbervix.local')
  await m.goto(`${mbase}/inicio`); await shot(m, '01-inicio-celular')
})

await browser.close()
console.log(`${saved.length} fotos em ${path.relative(process.cwd(), OUT)}`)
if (failures.length) {
  console.error('Falhas:\n- ' + failures.join('\n- '))
  process.exit(1)
}
