# 8. Atendimento e comanda

[← Manual](README.md) · Entregas 1.6 e 1.10

A comanda **abre sozinha** quando o atendimento começa (**Iniciar** na fila). Ela já traz os serviços
do agendamento com o preço combinado, ou os do encaixe com o preço atual. O número (`#1`, `#2`…)
recomeça todo dia, para facilitar falar e achar. Não é documento fiscal.

![Comandas do dia](img/08-comandas.png)

## Dentro da comanda

![Comanda aberta](img/08-comanda.png)

- **+ Serviço / + Produto:** lança outro item. O preço é o da tabela agora e fica congelado no item.
  Produto vendido baixa o estoque ([cap. 12](12-produtos-e-estoque.md)).
  O **profissional** também lança serviço e produto, mas só nas comandas dele (o cliente que ele
  atende). Ele não dá desconto, não fecha e não vê as comandas dos outros.
- **Profissional do item:** quem fez aquele serviço. É o que vale para a comissão.
- **Desconto ou cortesia** no item, e **desconto geral ou acréscimo** na comanda:
  - exigem permissão e um motivo;
  - o preço do item nunca é editado: a diferença entra como desconto;
  - o desconto geral é rateado entre os itens pelo servidor.
- Os **tempos** (chegada, início, espera e atendimento) são registrados pelas mudanças na fila.
- **Fechar para pagamento** manda a comanda para o caixa ([cap. 9](09-caixa.md)). Ainda dá para
  reabrir antes de receber.
- **Cancelar comanda** exige motivo e devolve ao estoque os produtos lançados.

Os totais são sempre calculados pelo servidor. Se duas pessoas mexem na mesma comanda ao mesmo
tempo, a segunda recebe o aviso de que a comanda mudou e vê a versão nova.
