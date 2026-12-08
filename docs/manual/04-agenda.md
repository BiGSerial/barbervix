# 4. Agenda

[← Manual](README.md) · Entrega 1.3

A agenda mostra o dia por profissional: expediente, pausas (cinza), bloqueios e horários marcados.
A linha vermelha marca a hora atual. Ela atualiza sozinha quando alguém agenda em outro aparelho.

![Agenda do dia](img/04-agenda.png)

## Agendar

1. Toque em **Agendar**, ou num espaço livre na coluna do profissional.
2. Escolha o **cliente**. Se ele não tiver cadastro, toque em **Cadastrar cliente novo**.
3. Marque um ou mais **serviços** (até 5).
4. Escolha o **profissional** ("Qualquer um" mostra todos) e o **dia**.
5. Escolha um dos **horários livres** e toque em **Agendar**.

![Novo agendamento](img/04-agenda-novo.png)

Os horários livres são calculados pelo servidor, considerando:
- funcionamento da unidade;
- expediente e pausas do profissional;
- folgas e bloqueios;
- os outros agendamentos.

Se duas pessoas tentarem o mesmo horário ao mesmo tempo, só uma consegue. A outra recebe o aviso de
que o horário acabou de ser ocupado.

A duração é a soma dos serviços para aquele profissional. O intervalo de limpeza fica reservado
depois do atendimento.

## Remarcar e cancelar

Toque no horário marcado para ver os detalhes e as opções **Remarcar** e **Cancelar** (com motivo).
Só aparecem as ações que ainda são possíveis: um horário que já passou não pode ser remarcado.

O profissional vê só a própria agenda, sem o telefone do cliente.
