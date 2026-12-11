import { ArrowRight, BadgeDollarSign, CalendarClock, Check, LayoutDashboard, MonitorPlay, Scissors, Smartphone, Store, Users } from 'lucide-react'
import type { ReactNode } from 'react'
import { Link } from 'react-router'
import { BarberVixLogo } from '../../components/shell/BarberVixLogo'
import { Credit } from '../../components/shell/Credit'
import { useDocumentTitle } from '../../lib/hooks'

const FEATURES: { icon: ReactNode; title: string; text: string }[] = [
  { icon: <CalendarClock className="size-6" />, title: 'Agenda e fila de chegada', text: 'Agendados e quem chega sem horário na mesma fila, com previsão de espera e chamada por cadeira.' },
  { icon: <MonitorPlay className="size-6" />, title: 'Painel na TV', text: 'A chamada aparece na TV da recepção, com as cores e o logo da barbearia.' },
  { icon: <Scissors className="size-6" />, title: 'Comanda e caixa', text: 'Serviços e produtos na comanda; o caixa registra cada forma de pagamento e fecha o dia conferido.' },
  { icon: <BadgeDollarSign className="size-6" />, title: 'Comissões claras', text: 'Cada profissional vê quanto ganhou, e a gerência acerta os valores sem planilha.' },
  { icon: <LayoutDashboard className="size-6" />, title: 'Números da barbearia', text: 'Faturamento, atendimentos e horários de movimento em gráficos simples.' },
  { icon: <Smartphone className="size-6" />, title: 'No celular ou no computador', text: 'Cada pessoa vê só o que é da função dela: recepção, caixa, profissional ou dono.' },
]

/** Página do BarberVix (endereço principal): apresenta o produto e leva aos cadastros. */
export function PlatformLanding() {
  useDocumentTitle('Sistema para barbearias')
  return (
    <div className="min-h-dvh bg-bg">
      <header className="relative overflow-hidden bg-bvx-black text-bvx-cream">
        <div aria-hidden className="absolute inset-0 bg-[radial-gradient(ellipse_at_70%_20%,rgb(245_233_211/0.14),transparent_60%)]" />
        <nav className="relative mx-auto flex max-w-6xl items-center justify-between px-5 py-5" aria-label="Principal">
          <BarberVixLogo className="w-40" wordmarkClassName="text-2xl" />
          <div className="flex items-center gap-2">
            <Link to="/entrar" className="rounded-xl px-4 py-2 text-sm font-semibold hover:bg-white/10">Entrar</Link>
            <Link to="/cadastro?perfil=barbearia" className="hidden rounded-xl bg-bvx-cream px-4 py-2 text-sm font-semibold text-bvx-black hover:opacity-90 sm:inline-flex">Cadastrar barbearia</Link>
          </div>
        </nav>
        <div className="relative mx-auto grid max-w-6xl gap-10 px-5 pb-20 pt-10 lg:grid-cols-[1.2fr_1fr] lg:items-center">
          <div>
            <p className="text-sm font-semibold uppercase tracking-[0.2em] text-bvx-copper">Sistema para barbearias</p>
            <h1 className="mt-3 font-display text-4xl font-semibold leading-tight sm:text-5xl">Sua barbearia organizada, do agendamento ao caixa.</h1>
            <p className="mt-4 max-w-xl text-lg text-bvx-cream/75">Agenda, fila, comandas, caixa e equipe no mesmo lugar. Simples para quem atende, claro para quem cuida do negócio.</p>
            <div className="mt-8 flex flex-col gap-3 sm:flex-row">
              <Link to="/cadastro?perfil=barbearia" className="inline-flex min-h-12 items-center justify-center gap-2 rounded-xl bg-bvx-cream px-6 font-semibold text-bvx-black hover:opacity-90">
                <Store className="size-5" aria-hidden /> Cadastrar minha barbearia
              </Link>
              <Link to="/cadastro?perfil=profissional" className="inline-flex min-h-12 items-center justify-center gap-2 rounded-xl border border-bvx-cream/40 px-6 font-semibold hover:bg-white/10">
                <Scissors className="size-5" aria-hidden /> Sou profissional
              </Link>
            </div>
          </div>
          <div aria-hidden className="hidden rounded-3xl border border-white/10 bg-white/5 p-6 backdrop-blur lg:block">
            <p className="text-sm text-bvx-cream/60">Agora na fila</p>
            {[['Chamando', 'Cadeira 2', 'bg-bvx-copper text-bvx-black'], ['Próximo', '~10:40', 'bg-white/10'], ['Em seguida', '~11:05', 'bg-white/10']].map(([a, b, c]) => (
              <div key={a} className={`mt-3 flex items-center justify-between rounded-2xl px-4 py-3 ${c}`}>
                <span className="font-semibold">{a}</span><span className="tabular-nums">{b}</span>
              </div>
            ))}
          </div>
        </div>
        <div aria-hidden className="barber-stripes relative h-2.5" />
      </header>

      <main>
        <section aria-labelledby="recursos" className="mx-auto max-w-6xl px-5 py-16">
          <h2 id="recursos" className="font-display text-3xl font-semibold text-ink">O dia a dia da barbearia, sem papel</h2>
          <ul className="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            {FEATURES.map((f) => (
              <li key={f.title} className="rounded-3xl border border-line bg-surface p-6 shadow-card">
                <span className="grid size-11 place-items-center rounded-2xl bg-brand-soft text-brand-text" aria-hidden>{f.icon}</span>
                <h3 className="mt-4 text-lg font-semibold text-ink">{f.title}</h3>
                <p className="mt-1 text-muted">{f.text}</p>
              </li>
            ))}
          </ul>
        </section>

        <section aria-labelledby="dois-caminhos" className="bg-surface-2">
          <div className="mx-auto grid max-w-6xl gap-6 px-5 py-16 lg:grid-cols-2">
            <h2 id="dois-caminhos" className="sr-only">Como começar</h2>
            <article className="flex flex-col rounded-3xl border border-line bg-surface p-7 shadow-card">
              <Store className="size-8 text-brand-text" aria-hidden />
              <h3 className="mt-4 font-display text-2xl font-semibold text-ink">Tenho uma barbearia</h3>
              <ol className="mt-4 flex flex-col gap-3 text-ink">
                {['Crie sua conta com o seu e-mail.', 'Informe o nome e o endereço que a barbearia vai usar.', 'A equipe da Vixforge confere e libera; você recebe o aviso por e-mail.'].map((t, i) => (
                  <li key={t} className="flex gap-3"><span className="grid size-7 shrink-0 place-items-center rounded-full bg-brand text-sm font-semibold text-on-brand">{i + 1}</span>{t}</li>
                ))}
              </ol>
              <p className="mt-4 text-sm text-muted">Cada barbearia ganha uma página própria, com as suas cores, o seu logo e o seu tema, onde os clientes se cadastram.</p>
              <Link to="/cadastro?perfil=barbearia" className="mt-6 inline-flex min-h-12 items-center justify-center gap-2 self-start rounded-xl bg-brand px-6 font-semibold text-on-brand hover:bg-brand-hover">
                Cadastrar minha barbearia <ArrowRight className="size-4" aria-hidden />
              </Link>
            </article>
            <article className="flex flex-col rounded-3xl border border-line bg-surface p-7 shadow-card">
              <Users className="size-8 text-brand-text" aria-hidden />
              <h3 className="mt-4 font-display text-2xl font-semibold text-ink">Sou profissional</h3>
              <ul className="mt-4 flex flex-col gap-3 text-ink">
                {['Uma conta só, sua, para trabalhar em quantas barbearias quiser.', 'Peça para entrar numa barbearia pelo endereço dela, ou aceite o convite que ela mandar.', 'Em cada uma, você vê só a sua agenda, a sua fila e os seus ganhos.'].map((t) => (
                  <li key={t} className="flex gap-3"><Check className="mt-0.5 size-5 shrink-0 text-success" aria-hidden />{t}</li>
                ))}
              </ul>
              <Link to="/cadastro?perfil=profissional" className="mt-6 inline-flex min-h-12 items-center justify-center gap-2 self-start rounded-xl border border-line bg-surface px-6 font-semibold text-ink hover:border-brand-text">
                Criar minha conta de profissional <ArrowRight className="size-4" aria-hidden />
              </Link>
            </article>
          </div>
        </section>

        <section aria-labelledby="dados" className="mx-auto max-w-6xl px-5 py-16">
          <h2 id="dados" className="font-display text-2xl font-semibold text-ink">Seus dados ficam com a sua barbearia</h2>
          <p className="mt-2 max-w-3xl text-muted">Cada barbearia tem os próprios dados, separados das outras. O BarberVix não recebe nem movimenta o dinheiro da barbearia: o caixa registra o que foi pago, na forma que o cliente escolheu.</p>
        </section>
      </main>

      <footer className="border-t border-line">
        <div className="mx-auto flex max-w-6xl flex-col items-center justify-between gap-3 px-5 py-8 sm:flex-row">
          <Credit />
          <Link to="/entrar" className="text-sm font-semibold text-brand-text hover:underline">Entrar na minha conta</Link>
        </div>
      </footer>
    </div>
  )
}
