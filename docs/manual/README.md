# Manual de uso do BarberVix

Guia para quem usa o BarberVix no dia a dia: proprietário, gerência, recepção e profissionais.
Cada capítulo corresponde a uma entrega da Etapa 1 e mostra as telas como estão hoje.

> **Versão do manual:** entrega 1.37 (e-mail, páginas e cadastros) · fotos de 11/12/2026.
> As fotos usam só a **barbearia de demonstração**, com pessoas e números fictícios.

## Quem faz o quê

O BarberVix mostra a cada pessoa só as telas e os botões que o perfil dela permite. Quem decide é o
servidor; por isso, se um botão não aparece para você, é porque o seu perfil não tem essa permissão.

| Perfil | Para quem é | O que usa mais |
|---|---|---|
| **Proprietário** | dono da barbearia | tudo, inclusive marca, equipe, regras de comissão e relatórios |
| **Gerente** | quem administra a loja | o mesmo que o proprietário, menos mexer em proprietários |
| **Recepção/Caixa** | atendimento e caixa | agenda, fila, comandas, caixa, produtos, consumo da equipe |
| **Profissional** | barbeiro | Meu dia (só os próprios clientes), Meu perfil, a própria agenda, Meus horários, Meus ganhos e recibos |
| **Consulta** | contador, sócio que só acompanha | vê, sem alterar |

## Capítulos

| # | Capítulo | Entregas |
|---|---|---|
| 1 | [Primeiros passos: entrar, Início, busca e preferências](01-primeiros-passos.md) | 1.1, 1.1b e 1.19b |
| 2 | [Administração: unidades, equipe, marca e histórico](02-administracao.md) | 1.1, 1.1b, 1.1c e 1.21 |
| 3 | [Cadastros: profissionais, serviços, folgas e clientes](03-cadastros.md) | 1.2 |
| 4 | [Agenda](04-agenda.md) | 1.3 |
| 5 | [Presença, check-in e fila](05-presenca-e-fila.md) | 1.4, 1.12, 1.18 e 1.18b |
| 6 | [Painel da TV](06-painel-da-tv.md) | 1.5, 1.11 e 1.12 |
| 7 | [Cadeira do dia](07-cadeira-do-dia.md) | 1.13 |
| 8 | [Atendimento e comanda](08-comanda.md) | 1.6 |
| 9 | [Caixa](09-caixa.md) | 1.7 |
| 10 | [Comissão, conta do profissional e acerto](10-comissao-e-acerto.md) | 1.8, 1.14 e 1.15 |
| 11 | [Contingência sem internet](11-contingencia-offline.md) | 1.9 |
| 12 | [Produtos, estoque e consumo da equipe](12-produtos-e-estoque.md) | 1.10, 1.15, 1.20 e 1.20b |
| 13 | [Ficha técnica e margem dos serviços](13-ficha-tecnica-e-margem.md) | 1.16 |
| 14 | [Meus horários (barbeiro no celular)](14-meus-horarios.md) | 1.19 |
| 15 | [Painel BarberVix (equipe da plataforma)](15-painel-vixforge.md) | S3, 1.37 e 1.38 |
| 16 | [Financeiro: contas a pagar, gastos fixos e salário](16-financeiro.md) | 1.23 |
| 17 | [Financeiro completo: painel, DRE, a receber, lançamentos, conciliação, documentos](17-erp-financeiro.md) | 1.24–1.28 |
| 18 | [Fechamento do mês, portal e pacote do contador](18-fechamento-e-contador.md) | 1.29–1.31 |
| 19 | [NFS-e, cobrança externa e pagamento pelo celular](19-nfse-e-cobranca.md) | 1.32a–d, 1.33a–e |
| 20 | [Indicadores de atendimento](20-atendimento.md) | 1.26 |
| 21 | [Meu dia, Meu perfil, gráficos e o que o cliente vê](21-meu-dia.md) | 1.36 |
| 22 | [Páginas, cadastros, área do cliente e e-mails](22-paginas-e-cadastros.md) | 1.37 |

## Um dia na barbearia, em resumo

1. A recepção **abre o caixa** com o fundo de troco ([cap. 9](09-caixa.md)).
2. O profissional abre o app e confirma **em qual cadeira está** ([cap. 7](07-cadeira-do-dia.md)).
3. O cliente agendado faz **check-in** pelo link ou na recepção. Quem chega sem horário entra como
   **encaixe** ([cap. 5](05-presenca-e-fila.md)).
4. O profissional toca em **Chamar próximo**, e a TV mostra o nome do cliente e a cadeira
   ([cap. 6](06-painel-da-tv.md)).
5. Ao **iniciar** o atendimento, a comanda abre sozinha. Serviços e produtos entram nela
   ([cap. 8](08-comanda.md)).
6. A recepção **recebe** e registra a forma de pagamento informada pelo cliente. O BarberVix não
   cobra Pix nem cartão, só registra ([cap. 9](09-caixa.md)).
7. No fim do dia, o **fechamento do caixa** libera a comissão. A gerência faz o **acerto**, e o
   profissional **assina o recibo** no celular ([cap. 10](10-comissao-e-acerto.md)).

## Privacidade (LGPD)

- Telefone e e-mail de clientes e da equipe ficam cifrados. Só aparecem para quem tem permissão.
- A TV mostra só o primeiro nome com a inicial (ou o nome que o cliente escolheu). Nunca mostra
  telefone nem serviço.
- O check-in pelo link usa a localização **uma vez**, para conferir a distância, e não a guarda.
- Não anote dados de saúde ou outros dados sensíveis nas observações.

Mais detalhes em [docs/lgpd](../lgpd/inventario.md).

## Como atualizar as fotos

As fotos são tiradas automaticamente pelo roteiro `web/scripts/manual-capturas.mjs`. Ele usa a
barbearia de demonstração (S4), que já vem com duas semanas de histórico, caixa aberto, fila e gastos
fixos, e completa um dia de trabalho:
- três atendimentos pagos, com comissão e margem;
- TV conectada;
- recibo assinado.

1. Recrie a demonstração **local** com os dados de hoje:
   `cd backend && php artisan barbervix:demo-restore`. Num banco novo, use
   `php artisan migrate:fresh --seed`, que apaga tudo o que estiver nele.
2. Suba o sistema: `php artisan serve`, `php artisan reverb:start` e `cd web && npm run dev`.
3. Rode o roteiro `cd web && npm run manual:capturas` durante o expediente da unidade de demonstração
   (todos os dias, 8h–21h), para a agenda ter horários livres e a fila ter gente.

Fora do expediente, dá para rodar com o relógio adiantado só nas fotos: suba uma API local separada com
o relógio do Carbon adiantado, aponte o roteiro para ela com `MANUAL_WEB_URL` e informe o mesmo avanço
em `MANUAL_CLOCK_OFFSET_MS`, para o relógio do navegador (TV, agenda) acompanhar.

O roteiro só aceita endereço local (`localhost`) e falha se alguma tela não abrir. Nunca rode contra
um ambiente com dados reais, porque as fotos vão para o repositório público.

**A cada entrega nova:**
1. Acrescente as telas novas ao roteiro.
2. Escreva ou atualize o capítulo correspondente.
3. Atualize a versão no topo deste arquivo.

Faz parte da definição de pronto (ver `AGENTS.md`).

---
BarberVix · por [Vixforge Softwares](https://github.com/BiGSerial/barbervix) · licença AGPL-3.0
