# 12. Produtos, estoque e consumo da equipe

[← Manual](README.md) · Entregas 1.10, 1.15, 1.16 e 1.20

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

- **Entrada (reposição):** bipe o produto, toque em **Entrada** e escolha como a mercadoria chegou:
  - *Unidades e valor total:* quantas unidades estão entrando e o **valor total pago**. Ex.: 12
    pomadas por R$ 199,90.
  - *Por caixa ou pack:* quantas caixas, quantas unidades vêm em cada uma e o valor de cada caixa.
    Ex.: 2 caixas de 100 lâminas a R$ 18,90. Bom para produto a granel. A embalagem fica sugerida
    na próxima reposição.

  O sistema calcula o **custo de cada unidade** (R$ 16,66 e R$ 0,19 nos exemplos) e atualiza o
  custo do produto. O custo do material dos serviços acompanha: meia lâmina passa a custar a
  metade do novo custo da lâmina.
- **Contagem:** acerta o estoque pelo que foi contado na prateleira.
- **Perda:** produto perdido, vencido ou usado na própria barbearia.
- **Variação do custo** (só gerência): cada reposição com valor, com a embalagem e quanto o custo
  subiu ou caiu.
- **Movimentações:** histórico de tudo, que não pode ser editado.

![Reposição pelo valor total](img/12-reposicao.png)

No cadastro do produto:
- **Uso:**
  - *Venda* é vendido na comanda;
  - *Insumo* é só de uso interno (lâmina, creme) e não tem preço de venda;
  - *Venda e insumo* serve aos dois.
- **Custo por unidade:** só a gerência vê. Muda sozinho a cada reposição com valor.
- **Preço de venda:**
  - *Eu digito:* o preço fixo. O sistema mostra a margem e sugere um preço pela margem padrão.
    Toque na sugestão para usar.
  - *Pela margem:* o preço é o custo mais a margem (a do produto ou a padrão), arredondado para
    cima. Ele **muda sozinho** quando o custo muda numa reposição.
- **Preço para a equipe:** opcional. Vazio segue a regra da barbearia (veja abaixo). Zero é sem
  custo para a equipe.

## Preços e margem

Em **Produtos › Preços e margem** (gerência):
- **Margem padrão** sobre o custo. Ex.: 100% faz o preço ser o dobro do custo.
- **Arredondamento** do preço calculado: centavo, R$ 0,10, R$ 0,50 ou R$ 1,00, sempre para cima.
- **Preço para a equipe**, para quem não tem valor fixo no produto:
  - o preço de venda;
  - o preço de custo (margem zero);
  - custo + margem mínima.

  Nunca passa do preço de venda.
- **Reajuste em lote:** escolha quais produtos e como reajustar:
  - um percentual sobre o preço (aumentar ou reduzir);
  - pela margem sobre o custo.

  Toque em **Ver prévia**. A lista mostra o preço atual e o novo de cada produto, e os produtos que
  ficam de fora com o motivo (ex.: sem custo). Toque em **Aplicar**. Se algum produto mudou depois
  da prévia, o sistema pede uma prévia nova.

![Preços e margem](img/12-precos.png)

Mudar as regras não reajusta os preços já cadastrados: só o reajuste em lote e as reposições
(nos produtos "pela margem") mudam preços.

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
