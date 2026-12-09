# 14. Meus horários (barbeiro no celular)

[← Manual](README.md) · Entrega 1.19

Quem atende e tem o cadastro de profissional ligado ao próprio acesso cuida da própria agenda em
**Meus horários**. Vale também para o **dono** ou o gerente que atende.

![Meus horários](img/14-meus-horarios.png)

A tela mostra os **próximos 14 dias**, com:
- o expediente de cada dia;
- os agendados;
- as folgas;
- os bloqueios;
- os horários extras.

## Bloquear horário
Escolha o dia e o período. Ninguém agenda com você nesse intervalo.
- **Não dá para bloquear por cima de cliente agendado:** a tela avisa quais horários são e pede para
  remarcar com a recepção. Bloquear nunca cancela cliente.
- Você remove os bloqueios que **você mesmo** fez (o **×** no dia). Folgas e bloqueios lançados pela
  gerência só a gerência remove.

## Encerrar o dia
Toque em **Encerrar o dia** quando não for pegar mais ninguém hoje:
- a agenda para de oferecer horários com você hoje;
- a sua fila é encerrada ([cap. 5](05-presenca-e-fila.md)), e clientes sem preferência vão para os
  outros;
- **quem já está marcado ou na sua fila continua.**

Mudou de ideia? **Reabrir o dia**, no mesmo dia.

## Horário extra
Abre mais horário só num dia: chegar mais cedo, ficar até mais tarde ou trabalhar num dia de folga.
- Precisa caber no **horário de funcionamento da unidade** naquele dia.
- Não pode coincidir com o seu expediente normal nem com outro extra.
- Remove-se pelo **×**, desde que não haja cliente agendado nele.

## Folga e férias
Toque em **Folga ou férias**, escolha o tipo e as datas.

![Pedir folga](img/14-pedir-folga.png)

- O pedido vai para a **gerência aprovar**. Você acompanha a situação em "Meus pedidos de folga"
  (aguardando, aprovado ou recusado, com o motivo) e pode cancelar enquanto estiver aguardando.
- **Dono ou gerente que atende:** a folga vale na hora.
- A observação é opcional. **Não é preciso dizer o motivo.** Só você e quem aprova veem.

## Para a gerência: decidir os pedidos
Os pedidos aparecem no alto de **Folgas e bloqueios**. A tela **Início** também mostra quantos estão
esperando.

![Pedidos de folga](img/14-pedidos-gerencia.png)

- **Aprovar** marca a folga ou as férias na agenda. Se houver cliente agendado no período, a tela
  avisa e não aprova: remarque antes.
- **Recusar** permite escrever o motivo, que a pessoa vê.

<!-- Fotos 14-*: tirar com `npm run manual:capturas` (banco de demonstração). -->
