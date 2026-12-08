# ADR-0004 — Autenticação e segurança base

**Status:** aceita (2026-12-07)

## Decisão
- **Equipe na web:** sessão por cookie (Sanctum SPA, `HttpOnly`, `SameSite=Lax`, sessão cifrada no Redis,
  CSRF obrigatório). Nada de token em `localStorage`. Login por sessão só aceito da origem da SPA.
- **Apps nativos/dispositivos (futuro):** tokens Sanctum por dispositivo, com prefixo `bvx_`, expiração
  (30 dias por padrão) e revogação.
- **Senhas:** Argon2id. Mínimo 10 caracteres com letras e números. Sem checagem em base de senhas vazadas
  (exigiria enviar prefixo de hash a serviço externo; reavaliar com o controlador).
- **Contas:** sem cadastro público na Etapa 1. Gestor cadastra pessoa → senha provisória gerada no servidor,
  exibida uma vez, troca obrigatória no 1º acesso (endpoints da organização bloqueados até a troca).
  Redefinição pelo suporte via comando, com motivo auditado.
- **Login:** mensagem única para e-mail inexistente/senha errada/conta desativada; tempo de resposta
  equalizado; limite de 5/min por e-mail+IP e 30/min por IP. Falhas e sucessos auditados.
- **Troca de senha:** revoga tokens; demais sessões web caem (hash de senha na sessão).
- **Cabeçalhos:** CSP restritiva na API, `nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`,
  `Cache-Control: no-store` na API, HSTS em HTTPS. `X-Request-Id` para correlação.
- **Erros:** formato único; detalhes internos nunca em produção (código de correlação no lugar).
- **Logs:** processador remove e-mail, telefone, CPF, coordenadas e segredos (defesa em profundidade).
- **Permissões:** catálogo em código (`Permission`); perfis padrão por organização (`SystemRole`);
  ninguém concede perfil/unidade além do que tem, altera o próprio acesso ou o de perfil superior;
  sempre há proprietário ativo.
