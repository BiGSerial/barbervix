# Arquivos privados e migração para S3

## Configuração

Uploads privados usam um único disco resolvido em `App\\Support\\PrivateStorage`. O padrão permanece local:

```dotenv
PRIVATE_FILESYSTEM_DISK=local
```

O disco `local` continua apontando para `storage/app/private`. Para usar S3, configure `PRIVATE_FILESYSTEM_DISK=s3` e as variáveis `AWS_*` no ambiente do servidor (ou credenciais de role, quando disponíveis). Use bucket privado, bloqueio de acesso público, criptografia em repouso e permissões mínimas. Os arquivos continuam sendo entregues apenas por endpoints autenticados/assinados da aplicação; não use URL pública do bucket.

**Pendência:** o repositório declara o disco S3, mas ainda não inclui `league/flysystem-aws-s3-v3`/AWS SDK no `composer.json` e no lock. Não altere a variável para `s3` até adicionar a dependência e atualizar o lock.

## Chaves e isolamento

A troca do disco não muda os caminhos gravados no banco nem exige migração dos registros:

- logos: `branding/{organization_id}/...`;
- fotos de clientes: `client-photos/{organization_id}/...`;
- promoções: `promotions/{organization_id}/...`;
- documentos: `documents/{organization_id}/{ano}/...`;
- pacotes do contador: `exports/{organization_id}/...`;
- fotos de perfil: `photos/{user_id}/...` (identidade global da conta).

Os nomes são gerados no servidor. Os prefixos existentes são mantidos e não devem ser reformatados durante a cópia.

## Corte com cópia e rollback

1. Adicione o adapter S3 e atualize/verifique `composer.lock`; configure bucket privado, região, criptografia, versionamento, lifecycle/backup e credenciais fora do repositório.
2. Faça backup consistente do banco central e cópia íntegra do diretório local privado antes da janela. Pause uploads, exclusões e jobs que criam/expiram arquivos durante o espelhamento.
3. Copie cada objeto sem mudar sua chave relativa para o bucket; gere manifestos SHA-256 antes/depois e compare quantidade, tamanho e hash. Não use ETag como substituto universal do SHA-256.
4. Configure `PRIVATE_FILESYSTEM_DISK=s3`, recarregue a configuração do Laravel e valide leitura, upload, download assinado/autorizado e exclusão para logos, fotos, documentos e exportações.
5. Mantenha a cópia local intacta e sem escrita por uma janela de verificação. Se houver falha, volte `PRIVATE_FILESYSTEM_DISK=local` e recarregue a configuração; os caminhos do banco continuam iguais.
6. Só remova a cópia local depois de confirmar acesso a todos os objetos, backup recuperável e aprovação operacional. Defina retenção e descarte também no bucket para respeitar os prazos da aplicação.

Não habilite escrita dual durante o corte: sem reconciliação transacional, isso pode deixar cópias divergentes. A cópia local é o fallback de rollback até o encerramento da janela.
