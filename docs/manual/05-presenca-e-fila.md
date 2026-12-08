# 5. Presença, check-in e fila

[← Manual](README.md) · Entregas 1.4 e 1.12

**Regra de ouro:** só entra na fila quem está **presente**. Um cliente agendado que ainda não chegou
**não trava** a fila.

## A tela Fila

![Fila](img/05-fila.png)

- **No alto:** um cartão por profissional, com quantas pessoas esperam por ele, a cadeira e o botão
  **Chamar próximo**.
- **Aguardando:** quem já chegou, na ordem em que vai ser chamado.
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
- se quiser, informe o nome de exibição para a TV e o profissional preferido.

![Encaixe](img/05-encaixe.png)

## Ordem da fila e chamada

1. Primeiro vêm os **agendados cujo horário já chegou**, pelo horário marcado.
2. Depois vêm os demais (encaixes e agendados adiantados), por ordem de chegada.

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
