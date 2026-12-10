# 19. NFS-e (rascunho) e cobrança externa (simulador)

[← Manual](README.md) · Entregas 1.32a e 1.33a · Perfis: proprietário e gerente

> **Atenção:** nenhuma das duas funções está ligada a governo ou operadora.
> - A **NFS-e** gera só um **rascunho**: validado no esquema oficial, sem assinatura e não
>   transmitido. **Não é nota fiscal.**
> - A **cobrança externa** usa um **SIMULADOR**: não cobra nada e não funciona em produção.

## NFS-e: configuração
Em **Financeiro → NFS-e → Configurar**, preencha os dados **com o contador**:
- série;
- situação no Simples Nacional;
- regimes;
- código de tributação nacional (060101 é a referência para barbearia);
- tributação e retenção do ISS.

A empresa precisa ter o código IBGE do município no cadastro.

![Configuração da NFS-e](img/19-nfse-configuracao.png)

## NFS-e: rascunhos
- A lista mostra as **comandas pagas** que têm serviço. Produtos não entram: venda de produto
  usa NFC-e, que é outro documento.
- **Preparar rascunho** numera a DPS e confere o XML no esquema oficial 1.02.
- **XML** baixa o arquivo, com "não transmitido" no nome.
- **Descartar** pede um motivo. O número não volta a ser usado.
- Comanda com produto **e** desconto geral fica bloqueada até o contador dizer como dividir.

![Rascunhos de DPS](img/19-nfse.png)

## Cobrança externa (simulador)
Aparece só em ambientes de teste. Ao receber uma comanda:
1. Escolha o canal (Pix ou maquininha) e a forma de pagamento que será registrada.
2. Clique em **Cobrar no simulador**.
3. **Simular: cliente pagou** faz o papel do cliente. Quem confirma o pagamento é o **servidor**,
   ao consultar a cobrança; aí a comanda fica paga.

Enquanto a cobrança está aguardando, não é possível receber manualmente nem reabrir a comanda.
**Cancelar cobrança** libera.

![Cobrança no simulador](img/19-cobranca-simulador.png)
