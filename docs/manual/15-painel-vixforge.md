# 15. Painel BarberVix (equipe da plataforma)

[← Manual](README.md) · Base SaaS S3, S4 e 1.38 · Perfil: administrador da plataforma (equipe BarberVix)

Este capítulo é para a **equipe BarberVix**, não para a barbearia. O painel gerencia as barbearias
como **clientes** do BarberVix:
- o plano de cada uma;
- se as mensalidades foram pagas;
- quanto cada uma usa do sistema.

A equipe da barbearia (donos, gerentes, profissionais) e os dados dela são do próprio cliente. O
painel não mostra pessoas, clientes finais, agenda nem caixa.

O painel fica **só no endereço do BarberVix** (`barbervix.com.br`). Entre por ele, em **Equipe
BarberVix**, e o painel abre direto. Por esse endereço só entra a equipe BarberVix. O acesso é dado
no servidor, por comando, e nunca pela tela.

![Painel BarberVix](img/15-painel-vixforge.png)

No alto ficam os números do mês, só de clientes reais (a demonstração não entra):
- **Clientes**: quantos são e quantos têm plano;
- **Mensalidades por mês**: a soma dos planos;
- **Recebido no mês**: quanto já foi pago das cobranças do mês;
- **Em atraso**: o valor vencido e não pago, e de quantos clientes.

Na lista, cada cliente mostra o plano, o valor e a **situação de pagamento**. O filtro **Em atraso**
mostra só quem tem cobrança vencida.

## Cadastrar um cliente
Toque em **Novo cliente** e preencha:
- **Nome da barbearia**;
- **Endereço**: sugerido a partir do nome. A tela avisa se ele está livre;
- **Nome** e **e-mail do responsável**.

![Novo cliente](img/15-nova-barbearia.png)

Depois de **Cadastrar**:
- O responsável recebe por e-mail o link para **criar a senha** (vale 72 horas). Nenhuma senha
  aparece na tela. Se o link vencer, abra o cliente e toque em **Reenviar acesso ao responsável**.
- Se o e-mail já tem conta, nada muda nela. O responsável recebe o aviso e entra pelo endereço da
  barbearia com a senha de sempre.
- Em produção, a barbearia aparece como **Criando banco** por alguns instantes. O endereço passa a
  funcionar quando ela fica **Ativa**.

Daí em diante, quem convida e cuida da equipe é o próprio cliente.

## Planos
Na aba **Planos**, cada plano tem:
- a mensalidade;
- os limites: unidades, profissionais ativos, arquivos (MB) e e-mails por mês (vazio é sem limite);
- se inclui **personalização** (temas e cores).

![Planos](img/15-planos.png)

O que acontece com os limites:
- **Unidades** e **profissionais** acima do limite: o sistema não deixa criar novos e avisa o
  cliente para falar com a BarberVix. Os que já existem continuam funcionando.
- **Arquivos** e **e-mails** acima do limite: nada é bloqueado. O painel só mostra "acima do plano",
  para a equipe decidir.
- Mudar os limites de um plano vale na hora para todos os clientes dele. Mudar o preço só vale para
  as próximas cobranças.

Plano não se apaga: desative-o. Ele continua nos clientes que já o usam, mas não aparece para novos.

## Plano e cobrança de um cliente
Abra o cliente na lista e vá em **Plano e cobrança**.

![Plano e cobrança](img/15-cobranca.png)

- **Escolher plano** (ou **Alterar plano**):
  - **Preço próprio**: opcional, para desconto ou valor combinado;
  - **dia do vencimento**: de 1 a 28;
  - **mês em que a cobrança começa**;
  - **prazo extra**: opcional.
- **Cobranças:** a do mês é gerada sozinha todo dia às 5h. Também dá para gerar pelo botão **Gerar
  cobrança do mês**. Nunca sai duplicada.
- **Registrar pagamento:** informe a data, a forma (Pix, boleto, transferência, cartão, dinheiro ou
  outro) e, se quiser, uma referência. O painel **só registra** o que já foi recebido: nenhum
  pagamento passa por ele.
- **Desfazer pagamento** (registrado por engano) e **Cancelar** (cortesia, por exemplo) pedem um
  motivo. Uma cobrança paga precisa ter o pagamento desfeito antes de ser cancelada.

### Quando o cliente não paga
| Atraso | Situação | O que o cliente vê |
|---|---|---|
| até 4 dias | Vencida | nada |
| 5 dias ou mais | Aviso enviado | o **dono** vê um aviso com a data em que a barbearia fica só para consulta |
| 15 dias ou mais | Só leitura | **todos** veem o aviso. Dá para consultar tudo, mas não criar nem alterar |

![Aviso de mensalidade na barbearia](img/15-aviso-mensalidade.png)

No **só leitura**, continuam no ar:
- a página da barbearia;
- o cadastro e a área do cliente final;
- o painel da TV;
- a sincronização do modo sem internet.

Com o pagamento registrado ou a cobrança cancelada, tudo volta ao normal na hora. O **prazo extra**
segura o cliente em "Vencida" até a data escolhida.

Suspender de vez (ninguém entra) continua manual, em **Resumo**.

## Consumo
Em **Consumo** ficam:
- as chamadas ao sistema;
- as pessoas da equipe ativas por dia;
- as visitas à página da barbearia e os e-mails enviados nos últimos 30 dias;
- o uso comparado aos limites do plano (unidades, profissionais, arquivos e e-mails);
- o tamanho do banco;
- os agendamentos e as comandas fechadas no mês.

![Consumo](img/15-consumo.png)

São só contagens, sem nenhum dado de pessoas. Os números são aproximados e servem para acompanhar o
uso, não para cobrar por ele. Unidades, profissionais e arquivos são medidos uma vez por dia.

## Sistema
Em **Sistema** você acompanha como o BarberVix está agora. A tela se atualiza sozinha a cada 5 segundos.

![Sistema](img/15-sistema.png)

- **Requisições:** quantas chegam por minuto, o tempo típico e o das mais lentas, os erros do servidor e
  as barbearias que mais usam o sistema.
- **Fila e serviços:**
  - as tarefas esperando e as que falharam;
  - se o worker da fila, o agendador e o tempo real estão funcionando.

  "Parado" quer dizer que o serviço não dá sinal há mais de 3 minutos.
- **Servidor:** processador, memória, disco, o espaço dos arquivos das barbearias, o banco de dados e
  o Redis. Números em vermelho pedem atenção: pouca folga ou uso alto.
- **E-mails:** escolha o período (1 hora, 24 horas ou 7 dias). Para cada período aparecem:
  - quantos e-mails foram pedidos e aceitos;
  - quanto tempo levou do pedido ao envio, e a resposta da KingHost;
  - quantos voltaram (devolvidos) ou falharam;
  - os últimos e-mails, sem mostrar para quem foram.

  A KingHost avisa só as devoluções. "Aceito pelo provedor" quer dizer que ela recebeu o e-mail para
  enviar.

## Resumo de um cliente
Em **Resumo**:
- **Suspender** pede um motivo. Ninguém entra e o endereço mostra "indisponível", mas os dados
  ficam intactos. **Reativar** volta ao normal.
- **Tentar de novo** aparece quando a criação do banco falhou.
- **Endereço:** pode ser trocado. O endereço antigo continua levando ao novo por 90 dias, e só essa
  barbearia pode voltar a usá-lo.

![Cliente no painel](img/15-barbearia.png)

Toda ação do painel fica registrada na auditoria da plataforma: quem fez, quando e o que mudou.

## Excluir um cliente de vez
Quando uma barbearia deixa de ser cliente:
1. Em **Resumo**, toque em **Suspender** e informe o motivo.
2. Toque em **Excluir de vez…**, digite o endereço da barbearia para confirmar e toque em **Agendar exclusão**.

Os dados somem **7 dias** depois. Até lá, **Cancelar exclusão** desfaz o pedido, e a barbearia
continua suspensa.

São apagados de vez:
- a agenda, os clientes, o caixa e o financeiro;
- as fotos e os documentos;
- as contas de quem só trabalhava nessa barbearia.

Quem também trabalha em outra barbearia continua com a conta.

Ficam só:
- as **cobranças** da BarberVix, que ainda podem ser pagas;
- o registro na auditoria.

A barbearia passa para o filtro **Excluídas**, e o endereço dela fica livre.

## Barbearia de demonstração
Para apresentar o BarberVix a um cliente, cadastre uma barbearia com a opção **Barbearia de
demonstração** ligada. Ela já nasce **viva**, com tudo no dia e na hora de hoje:
- três barbeiros e a recepção;
- clientes;
- duas semanas de atendimentos pagos;
- caixa aberto;
- gente aguardando na fila e alguém na cadeira;
- agenda do dia e de amanhã.

A opção só existe no cadastro. Uma barbearia real nunca vira demonstração.

![Barbearia de demonstração](img/15-demonstracao.png)

Dentro dela, um aviso lembra que os dados são fictícios. Depois da apresentação, toque em
**Restaurar demonstração**:
- **Quem pode:** o proprietário, confirmando a senha, ou a equipe BarberVix, pelo painel.
- **O que acontece:** tudo o que foi feito é apagado, e a barbearia volta pronta para o próximo
  cliente, de novo com os dados de hoje. Leva alguns segundos.
- **Contas de equipe:** `recepcao@demo.barbervix.local` e `joao@demo.barbervix.local`, com senha
  `demo12345`. A cada restauração, elas voltam para essa senha.

### Senha do dono da demonstração
No painel, abra a demonstração e vá em **Acessos da demonstração**. Ali aparecem o e-mail do dono e
os da equipe fictícia. Em **Nova senha**, defina a senha do dono (de 8 a 72 caracteres) e toque em
**Definir senha**. Os acessos abertos no celular são encerrados.

![Acessos da demonstração](img/15-acessos-demo.png)

Por segurança, isso só funciona quando a conta do dono é **exclusiva de demonstração**. Se o mesmo
e-mail também está numa barbearia real ou na equipe BarberVix, o painel não troca a senha. Nesse
caso, use **Esqueci a senha** na tela de entrar.

Entre 21h e 8h a unidade está fechada. Por isso a fila aparece vazia, mas a agenda, o caixa e os
relatórios continuam lá.
