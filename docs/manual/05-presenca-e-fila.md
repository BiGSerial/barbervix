# 5. Presença, check-in e fila

[← Manual](README.md) · Entregas 1.4, 1.12, 1.18 e 1.18b

**Regra de ouro:** só entra na fila quem está **presente**. Um cliente agendado que ainda não chegou
**não trava** a fila.

## A tela Fila

![Fila](img/05-fila.png)

- **No alto:** um cartão por barbeiro, com quantos clientes estão na fila dele, quando fica livre
  ("Livre às ~10:25"), a cadeira e o botão **Chamar próximo**.
- **Aguardando:** quem já chegou, na ordem da fila, com **com quem e quando** vai ser atendido
  ("Com João S. · ~10:40" ou "Sem preferência → Pedro A. · agora").
- **Chamados e em atendimento:** quem está sendo atendido agora.
- **Chegam hoje:** agendados que ainda não fizeram check-in. O botão **Chegou** faz o check-in pela
  recepção. O botão de link copia o **link de check-in** para mandar ao cliente.

## Check-in

- **Na recepção:** toque em **Chegou**. O check-in abre 2 horas antes do horário e fecha no fim
  previsto do atendimento.
- **Pelo link:** a recepção manda o link pelo canal que preferir (WhatsApp, SMS). Ao chegar, o
  cliente toca em **Cheguei**.
  - O servidor confere se o cliente está dentro do raio da unidade.
  - A localização é usada só nesse momento e **não é guardada**.
  - O cliente também pode dizer como quer ser chamado na TV.

<img src="img/05-checkin-link.png" alt="Check-in pelo link, no celular do cliente" width="320">

## Encaixe

Para quem chegou sem horário, toque em **Encaixe**:
- escolha um cliente cadastrado ou digite só o nome;
- se quiser, informe o nome de exibição para a TV e os **serviços** (ajudam a escolher o barbeiro certo
  e a prever o tempo);
- escolha o barbeiro ou deixe **Sem preferência**.

Antes de confirmar, a tela mostra a **previsão**: "Vai com Pedro A., por volta das 10:25 (~15 min)".

![Encaixe](img/05-encaixe.png)

## Cliente sem preferência: a melhor fila

Quem chega sem escolher barbeiro vai para a fila de **quem vai atender mais cedo**. O sistema leva em
conta:
- quem está livre agora e quando cada um termina o atendimento atual;
- o expediente, as pausas e os bloqueios de cada barbeiro;
- os **agendados que ainda vão chegar** (o horário deles fica reservado);
- quem faz os serviços pedidos.

Até ser chamado, o cliente pode **mudar de fila sozinho**: se outro barbeiro ficar livre antes, é ele
quem chama. A previsão é sempre uma estimativa (por isso o "~").

Se ninguém puder atender hoje (todos fora do horário, por exemplo), o cliente aparece como
**"Aguardando um barbeiro livre"**, e qualquer barbeiro que faça o serviço pode chamá-lo.

## Encerrar a fila

**Encerrar** significa: a partir de agora, **não entra mais ninguém** além de quem já está.
- **Fila da unidade** (recepção e gerência): botão **Encerrar fila** no alto. Não entra mais encaixe
  nem agendamento para hoje.
- **Fila de um barbeiro:** botão **Encerrar** no cartão dele. O próprio barbeiro encerra a dele pelo
  celular, inclusive o dono que também atende. A recepção e a gerência também podem encerrar.
  Clientes sem preferência passam a ir para os outros barbeiros.

Nos dois casos, **quem já está na fila e os agendados de hoje continuam** sendo atendidos. Dá para
**reabrir** no mesmo dia. No dia seguinte a fila abre sozinha. A TV mostra "Fila encerrada por hoje".

<!-- Foto 05-fila-encerrada e nova 05-encaixe: tirar com `npm run manual:capturas` no horário de expediente da demonstração. -->

## Ordem da fila: o agendamento garante a prioridade, não o horário

O cliente agendado precisa fazer o **check-in dentro do prazo** do salão. O padrão é **até 15 minutos
antes** do horário.
- **No prazo:** entra na fila com a **prioridade** do agendamento (selo ⭐ **Prioridade**). Isso vale
  mesmo que a barbearia esteja atrasada e ele seja atendido depois do horário.
- **Depois do prazo:** entra no **fim da fila**, como um encaixe. A tela mostra "Chegou depois do
  prazo · fim da fila", e o link de check-in avisa o cliente.

A ordem fica assim:
1. primeiro, quem tem prioridade, pela ordem do horário marcado;
2. depois, todos os outros, por ordem de chegada.

Exemplos:
- O cliente das 10:00 chegou às 09:40 e o das 09:30 faltou. Se o barbeiro está livre, já atende o das
  10:00.
- O barbeiro ficou livre e o próximo agendado ainda não chegou: ele chama o encaixe. Isso vale para o
  horário de quem cancelou, faltou ou passou do prazo.

O prazo e a partir de quando vale a prioridade ("desde o check-in" ou "a partir do horário marcado")
são escolhidos pelo salão em **Unidades → Editar dados** ([cap. 2](02-administracao.md)).

## Remanejar

Em quem está aguardando, a recepção e a gerência tocam em **Remanejar** para:
- trocar o barbeiro, ou deixar **Sem preferência** para o sistema escolher a melhor fila;
- dar ou tirar a **prioridade**. O agendado volta para a ordem do horário marcado; o encaixe passa à
  frente a partir de agora.

Tudo fica registrado no histórico. Use, por exemplo, quando o check-in feito sem internet só
sincronizou depois do prazo.

<!-- Foto 05-remanejar: tirar com `npm run manual:capturas` no horário de expediente da demonstração. -->

## Chamada

Ao tocar em **Chamar próximo**, o servidor reserva a pessoa com trava: dois profissionais nunca
chamam o mesmo cliente.

Na chamada, o profissional pode:
- **rechamar**, até 3 vezes;
- **iniciar** o atendimento, o que abre a comanda ([cap. 8](08-comanda.md));
- **finalizar** o atendimento;
- marcar **não apareceu**:
  - na 1ª vez, o cliente volta para a fila na mesma posição e é o próximo a ser chamado;
  - se não aparecer na **2ª chamada**, sai da fila.

**Desistiu** tira da fila quem foi embora. Depois da tolerância de atraso da unidade (padrão 15 min),
um agendado que não fez check-in pode ser marcado como **não compareceu**, o que libera o horário.

## Confirmações e a fila do profissional (1.36)

**Finalizar**, **Ausente**, **Desistiu** e **Não veio** pedem confirmação, porque não dá para desfazer
na hora. O profissional não usa esta tela: ele tem o [Meu dia](21-meu-dia.md), com só os clientes dele.
