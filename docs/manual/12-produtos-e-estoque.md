# 12. Produtos, estoque e consumo da equipe

[← Manual](README.md) · Entregas 1.10, 1.15 e 1.16

## Produtos

A lista mostra o estoque da unidade e avisa quando um produto está **sem estoque** ou com **estoque
baixo**. Os filtros são **Ativos**, **Estoque baixo** e **Inativos**.

![Produtos](img/12-produtos.png)

Para achar um produto, use o nome ou o **código de barras / QR code**:
- **Leitor USB ou Bluetooth:** com o cursor na busca, bipe o produto. O leitor digita o código e
  aperta Enter, e o produto abre.
- **Câmera:** toque em **Ler código** e aponte para o código.
- Se o código não existir, o sistema oferece **Cadastrar com este código**.

## Ficha do produto e estoque

![Ficha do produto](img/12-produto.png)

- **Entrada:** compra recebida, com o custo e uma observação (ex.: número da nota).
- **Contagem:** acerta o estoque pelo que foi contado na prateleira.
- **Perda:** produto perdido, vencido ou usado na própria barbearia.
- **Movimentações:** histórico de tudo, que não pode ser editado.

No cadastro do produto:
- **Uso:**
  - *Venda* é vendido na comanda;
  - *Insumo* é só de uso interno (lâmina, creme) e não tem preço de venda;
  - *Venda e insumo* serve aos dois.
- **Custo:** só a gerência vê.
- **Preço para a equipe:** opcional. Vazio significa o mesmo preço de venda.

Produto vendido na comanda baixa o estoque. Remover o item ou cancelar a comanda devolve o produto.

## Consumo da equipe

Quando um profissional pega um produto da loja, a recepção abre **Consumo da equipe › Lançar
consumo**:
1. escolha o profissional;
2. escolha o produto e a quantidade;
3. toque em **Lançar na conta**.

O próprio profissional também pode lançar em **Meus ganhos › Lancei um consumo**.

![Lançar consumo](img/12-consumo.png)

O valor usa o preço para a equipe (no exemplo, R$ 4,00 em vez de R$ 6,00) e é descontado no próximo
acerto ([cap. 10](10-comissao-e-acerto.md)). O estoque baixa na hora. Lançamento feito por engano
pode ser cancelado pela recepção ou pela gerência, com motivo, e o estoque volta.

Insumo não pode ser vendido na comanda nem lançado como consumo.
