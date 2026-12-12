# Domínio BarberVix e Caddy

Domínio da plataforma: `barbervix.com.br`. Endereços das barbearias:
`<subdominio>.barbervix.com.br`.

## Aplicação

Configure no arquivo de ambiente do backend:

```dotenv
TENANT_DOMAIN=barbervix.com.br
PLATFORM_HOST=barbervix.com.br
TENANCY_HOSTS=true
```

O exemplo de produção para `SANCTUM_STATEFUL_DOMAINS` deve incluir
`barbervix.com.br,*.barbervix.com.br`. Preserve `SESSION_DOMAIN=null` para que
os cookies sejam limitados ao host que os criou.

A SPA consulta `/api/v1/public/site-host`. Se o servidor classificar o host como
`unknown`, o navegador é levado a `https://barbervix.com.br/`, qualquer que
seja a rota da SPA. O código dessa decisão fica na aplicação web. Chamadas a
`/api/*` continuam sendo encaminhadas ao backend e recebem as respostas JSON
da API; o redirecionamento não é uma regra HTTP do Caddy nem do backend.

## Caddy — exemplo para revisão

O Caddy da produção roda como serviço do host, atrás do proxy Cloudflare, e faz proxy para
`127.0.0.1:8081`. A premissa operacional informada é o Caddy encerrar TLS na origem.
O bloco abaixo é um esboço de host para revisão, não está pronto para colar/carregar:
ao migrá-lo para o Caddyfile real, preserve a allowlist Cloudflare e a resposta 403
do site atual. Não foi aplicado ao servidor.

```caddyfile
barbervix.com.br, *.barbervix.com.br {
    import /etc/caddy/bulai/cloudflare-ips.caddy

    reverse_proxy 127.0.0.1:8081
}
```

O import referencia a allowlist de IPs da Cloudflare já usada no host; ela não é
credencial DNS nem configura desafio DNS-01. O matcher e o fallback 403 existentes
precisam continuar ativos para bloquear acesso direto à origem. O conteúdo do arquivo
importado e o bloco completo atual não estão registrados neste repositório, então este
esboço não os reproduz. Confira a configuração resultante com `caddy adapt` antes de
carregar qualquer alteração.

### TLS wildcard é um pré-requisito separado

Um certificado para `*.barbervix.com.br` não é obtido por HTTP-01. O módulo
`dns.providers.cloudflare` ainda precisa ser confirmado no binário instalado. Antes de
carregar o bloco de produção, escolha e valide uma das opções:

1. **DNS-01:** confirmar que o binário Caddy tem um módulo DNS para o provedor e
   configurar credencial de API somente no servidor (por exemplo, variável de
   ambiente protegida). O import de IPs da Cloudflare não habilita DNS-01.
2. **Cloudflare Origin CA:** confirmar que o tráfego Cloudflare → origem está
   configurado para confiar no certificado e instalar certificado e chave
   privados com permissões restritas.

O certificado e as credenciais não devem ser gravados no repositório. A
configuração de DNS precisa apontar o apex e o curinga para a origem; isso
também não foi alterado nesta branch.
