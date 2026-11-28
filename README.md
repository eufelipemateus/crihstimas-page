# Natal 2026 — cr ihstimas-page
MVP Laravel 12, PHP 8.2+, SQLite ou MySQL. Página /natal-2026, árvore procedural, LivePix, TikTok e moderação. Não contém vendor. Não é uma implantação pronta.

## Instalação
```sh
composer install
cp .env.example .env
touch database/database.sqlite
php artisan key:generate
php artisan migrate
php artisan natal:admin
php artisan serve
```
Configure GAME_TOKEN e LIVEPIX_WEBHOOK_SECRET com valores aleatórios independentes de 32+ caracteres (ex.: openssl rand -hex 32). Configure credenciais e escopos habilitados no painel LivePix; confirme o ID da conta com GET /v2/account. Em produção configure HTTPS, document root public/, proteção de logs (redigir caminho do webhook), backup e APP_DEBUG=false. Não publique segredos.

## Atualização de uma instalação existente
Após atualizar o código, altere no .env existente `SESSION_DRIVER=file`, `SESSION_COOKIE=natal_2026_session`, `SESSION_LIFETIME=120`, `SESSION_SAME_SITE=lax` e, em produção HTTPS, `SESSION_SECURE_COOKIE=true`. Remova `CAMPAIGN_ADMIN_TOKEN`. Não altere a APP_KEY existente. Execute `php artisan optimize:clear`, `php artisan migrate --force` e `php artisan natal:admin`. Garanta que storage/framework/sessions seja gravável pelo PHP; em múltiplas instâncias utilize um armazenamento de sessão compartilhado, como Redis. A sessão `array` não persiste entre requisições. Em desenvolvimento HTTP mantenha SESSION_SECURE_COOKIE=false. Não há recuperação pública de senha; utilize o comando de reset no servidor.

## LivePix
https://docs.livepix.gg/api — cadastre via POST https://api.livepix.gg/v2/webhooks a URL https://felipemateus.com/api/natal-2026/livepix/SEGREDO. Use token OAuth com permissão webhooks. O webhook consulta GET /v2/messages/{id} com token da própria conta; ignora pagamento genérico para evitar dupla contagem. O MVP considera todas as mensagens BRL elegíveis da conta durante a janela como campanha. Para outras campanhas simultâneas, separe por referência de checkout ou use conta dedicada. Os botões apontam exclusivamente para https://livepix.gg/eufelipemateus e não preenchem automaticamente valores. Não há sincronização histórica implementada; reconciliar mensagens via GET /v2/messages antes do lançamento.

## Jogo Rust
No cristmans-game, em bevy/src/integrations/tiktok.rs, antes de descartar GiftMeta, publicar presentes individuais confirmados com coins > 10000. Para combo, aguardar final_event e publicar cada unidade com ID estável derivado da sala, grupo, usuário, gift_id e índice; não usar UUID aleatório por retry. Sem ID confiável, não publicar. Não somar moedas de presentes pequenos para passar o limite. Enviar fora da thread de renderização, com fila limitada, retry com backoff e mesmo ID. Sem persistência local, queda antes do ACK pode perder eventos. O jogo não foi alterado.

POST /api/natal-2026/tiktok, Authorization: Bearer GAME_TOKEN, Content-Type: application/json
`{"event_id":"room:message:123","donor":"apelido","coins":29999,"occurred_at":"2026-12-01T20:00:00-03:00"}`

## Moderação
Todos os presentes entram pendentes. Acesse /natal-2026/admin por HTTPS e entre com e-mail e senha. Não existe cadastro público. Crie a conta com `php artisan natal:admin` (perguntas interativas, senha oculta, mínimo 12 caracteres) e redefina com `php artisan natal:admin seu@email.com --reset`. A senha é armazenada como hash no banco de dados. Rotas de moderação usam sessão e CSRF; o antigo token administrativo e as antigas rotas administrativas em /api foram removidos. O painel permite publicar, ocultar toda a caixa, ocultar só a mensagem, restaurar e encerrar denúncias. Denúncias não removem automaticamente; limite por IP e deduplicação por hash HMAC. Configure proxies confiáveis. Mensagens sinalizadas pelo LivePix não são guardadas. A API pública oculta mensagens a partir de 07/01/2027 00h Brasília; presentes ficam como memória. Defina consentimento, retenção e exclusão definitiva antes da produção.

## V3 — árvore procedural
Linhas triangulares de 100 unidades, sem limite fixo de slots. A posição deriva do ID persistido (IDs ocultos deixam lacunas); tamanho por tier. Canvas 2D, zoom, arraste, busca por nome, hover, clique/toque, denúncia. Atualização a cada 15 segundos em páginas de 200. A altura depende do maior ID publicado. Para volumes muito grandes será necessário implementar snapshots/deltas e testar carga. Execute node tests/layout.test.js.

## Testes pendentes
Testar OAuth e webhook real, duplicatas, limiar TikTok, moderação, expiração, carga, dependências Laravel e deploy no domínio antes de divulgar. Não há garantia de entrega/reconciliação de eventos perdidos.
