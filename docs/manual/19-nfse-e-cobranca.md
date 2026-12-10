# 19. NFS-e e cobrança externa (simulador)

[← Manual](README.md) · Entregas 1.32a–d e 1.33a · Perfis: proprietário e gerente

> **Atenção:**
> - A **NFS-e** prepara a DPS validada no esquema oficial. A **transmissão** ao Sistema Nacional
>   existe, mas vem **desligada**: só funciona quando o servidor for configurado para isso, depois da
>   homologação com o certificado da barbearia. Até lá, o rascunho **não é nota fiscal**.
> - A **cobrança externa** usa um **SIMULADOR**: não cobra nada e não funciona em produção.

## NFS-e: configuração
Em **Financeiro → NFS-e → Configurar**, preencha os dados **com o contador**:
- série;
- situação no Simples Nacional;
- regimes;
- código de tributação nacional (060101 é a referência para barbearia);
- tributação e retenção do ISS;
- **IBS/CBS**: CST e classificação tributária. Obrigatórios a partir da competência 01/2027.
  O BarberVix não sugere códigos: quem define é o contador.

A empresa precisa ter o código IBGE do município no cadastro.

![Configuração da NFS-e](img/19-nfse-configuracao.png)

## NFS-e: certificado digital
No cartão **Certificado digital (A1)**, envie o arquivo `.pfx` ou `.p12` com a senha. Diga se o
certificado é **da própria empresa** ou **de terceiro com procuração eletrônica** (por exemplo, do
contador). O servidor confere o certificado e guarda cifrado; nada fica no navegador. A tela mostra
titular, emissor e validade. **Desativar** apaga o certificado guardado.

## NFS-e: DPS e notas
- A lista mostra as **comandas concluídas** (fechadas ou pagas) que têm serviço. O imposto nasce
  com o serviço prestado, então não é preciso esperar o pagamento. Produtos não entram: venda de
  produto usa NFC-e, que é outro documento.
- **Preparar DPS** numera a DPS e confere o XML no esquema oficial 1.02.
- **Descartar** pede um motivo. O número não volta a ser usado.
- Comanda com produto **e** desconto geral fica bloqueada até o contador dizer como dividir.
- Enquanto a comanda tem DPS ou nota em andamento, ela **não pode ser reaberta nem cancelada**.

Com a transmissão ligada no servidor:
- **Transmitir** assina a DPS com o certificado e envia. A situação muda para *Autorizada* ou
  *Recusada* (com o código e o motivo do governo).
- Se o governo não responder, a nota fica **Sem resposta** e o sistema consulta sozinho, sem reenviar
  às cegas. **Consultar** faz isso na hora.
- Nota autorizada: **DANFSe** (PDF), **XML da NFS-e**, **Substituir** (gera uma nova DPS que, ao ser
  autorizada, substitui a anterior) e **Cancelar nota** (código e descrição do motivo, com pelo menos
  15 caracteres). O governo pode recusar o cancelamento; aí a nota continua autorizada.
- **Distribuição (ADN) → Sincronizar** traz as notas e eventos em que a empresa aparece, inclusive
  cancelamentos feitos direto no portal do governo.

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
