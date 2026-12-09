# S4 — Barbearia de demonstração restaurável

[← Plano](plano.md) · ADR-0008

## Objetivo
A Vixforge apresenta o BarberVix a donos de barbearia com uma barbearia **viva**:
- gente aguardando na fila e alguém sendo atendido agora;
- agenda do dia e de amanhã;
- caixa aberto e comandas pagas;
- duas semanas de histórico para relatórios, margens e comissões.

Depois da apresentação, ou a qualquer momento, **Restaurar demonstração** volta tudo ao estado
original, com os dados **relativos ao dia e à hora de hoje**, pronto para o próximo cliente.

## Regras
| # | Regra |
|---|---|
| D1 | Uma barbearia é de demonstração **só se foi cadastrada assim** (opção "Barbearia de demonstração" no cadastro pelo painel, ou o seeder local). A marca não pode ser ligada depois: uma barbearia real **nunca** vira demonstração, porque restaurar apaga tudo. |
| D2 | **Quem restaura:** o proprietário da barbearia de demonstração (com a senha confirmada) e o administrador da plataforma (pelo painel). Em barbearia que não é de demonstração, a ação não existe (`not_demo`, 404). |
| D3 | **Restaurar** apaga **toda** a operação da barbearia: unidades, equipe e vínculos, clientes, agenda, fila, comandas, caixa, comissões, produtos, estoque, TVs, contingência, convites e auditoria. Depois recria o cenário. A marca volta ao padrão (nome, cor, tema, logo), mas as chaves e o limite definidos pela Vixforge ficam. |
| D4 | **Contas:** a conta do proprietário continua, com a mesma senha. As contas de equipe da demonstração (`@demo.barbervix.local`) são recriadas ou reaproveitadas, com a senha de demonstração `demo12345`. Sessões abertas de outras pessoas na demonstração caem para a escolha de barbearia. |
| D5 | **Cenário** (fuso da unidade, America/Sao_Paulo):<br>- **Unidade:** "Centro", aberta todos os dias das 08:00 às 21:00, para a demonstração funcionar em qualquer dia.<br>- **Equipe:** três barbeiros (João S., Pedro A. e Lucas M.) e uma recepção.<br>- **Catálogo:** serviços, produtos de bar e de loja, insumos com ficha técnica e regra de comissão de 40%.<br>- **Últimos 13 dias:** a cada dia, caixa aberto e fechado, atendimentos agendados e encaixes finalizados e pagos (dinheiro, Pix, débito e crédito), com produtos vendidos.<br>- **Hoje:** atendimentos já pagos até agora, um cliente sendo atendido, duas pessoas aguardando, agendados para o resto do dia e caixa **aberto**.<br>- **Amanhã:** agenda com horários marcados.<br>Tudo é gerado pelas **mesmas regras do sistema** (agenda, fila, comanda, caixa, comissão, estoque), não por inserção direta. Os números batem entre si. |
| D6 | Fora do horário (antes das 08:00 ou depois das 21:00), o "hoje" fica sem fila e sem ninguém em atendimento, e o caixa do dia continua aberto. |
| D7 | Uma restauração por vez em cada barbearia (`demo_restoring`, 409). Ela leva alguns segundos, e a tela mostra o andamento. |
| D8 | A restauração vai para a **auditoria da plataforma** (quem e quando). A auditoria da própria barbearia recomeça do zero, com o registro "Demonstração restaurada". |
| D9 | Só dados **fictícios**: nomes inventados e telefones de exemplo. Nunca usar dados de clientes reais numa demonstração. |

## Estados de erro
| Código | Quando |
|---|---|
| `not_demo` (404) | restaurar barbearia que não é de demonstração |
| `demo_restoring` (409) | já há uma restauração em andamento |
| `invalid_password` (422) | o proprietário errou a senha na confirmação (5 tentativas a cada 15 min) |

## Limitações
- No modo de banco único (desenvolvimento), a restauração apaga linha por linha, na ordem das chaves
  estrangeiras. Com banco por barbearia, apaga dentro do banco dela. O código é o mesmo nos dois.
- O logo enviado durante a demonstração é apagado do disco. As fotos de perfil são das contas, que
  continuam (D4), então ficam.
