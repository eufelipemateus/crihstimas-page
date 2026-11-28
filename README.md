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

## LivePix — recebimento automático por webhook
Crie uma aplicação em https://dashboard.livepix.gg (Configurações > API), na conta eufelipemateus. Configure no .env do servidor:
```dotenv
APP_URL=https://felipemateus.com
LIVEPIX_CLIENT_ID=
LIVEPIX_CLIENT_SECRET=
LIVEPIX_SCOPE="account:read messages:read webhooks"
LIVEPIX_USER_ID=
LIVEPIX_WEBHOOK_SECRET=
LIVEPIX_AUTO_PUBLISH=false
```
Gere um segredo independente com `openssl rand -hex 32` e guarde-o apenas no .env. Execute `php artisan optimize:clear` e `php artisan natal:livepix-webhook` para verificar conta, permissões e cadastro. Se o ID da conta estiver ausente/incorreto, o comando mostra o ID esperado; configure-o e limpe o cache de configuração. Depois execute `php artisan natal:livepix-webhook --register` para cadastrar automaticamente o endereço HTTPS /api/natal-2026/livepix/SEGREDO. O comando verifica se a URL já está cadastrada e não duplica em execuções sequenciais. Não compartilhe a URL completa; configure proxy/servidor/APM para ocultar seu segredo em logs. O cadastro não remove webhooks anteriores. Ao rotacionar o segredo, cadastre a nova URL e remova a antiga no LivePix.
 
O LivePix envia apenas metadados de um evento. O Laravel confirma os IDs da aplicação e da conta, consulta GET /v2/messages/{id} por OAuth2, exige comprovante, valida moeda, data e valor mínimo de R$ 15, salva nome/mensagem/valor e calcula a categoria. Uma chave única no banco impede duplicação; eventos de pagamento genérico e assinatura são ignorados para não duplicar contribuições. HTTP 200 confirma sucesso ou evento ignorado, HTTP 503 solicita nova tentativa em falhas temporárias. Segundo https://docs.livepix.gg/api, a LivePix tenta novamente a cada dez minutos por até 24 horas. O processamento é síncrono, sem necessidade de worker; configure timeouts do proxy/PHP adequadamente. Não há garantia de recuperação após a janela de retry nem sincronização histórica.
 
Por padrão os presentes aguardam moderação. Para publicação automática de mensagens não sinalizadas e suas caixas, configure LIVEPIX_AUTO_PUBLISH=true e limpe o cache de configuração. Mensagens sinalizadas não são armazenadas e suas caixas aguardam aprovação. A árvore consulta a API a cada 15 segundos; denúncias e ocultação continuam funcionando. A janela padrão é 01/12/2026 até 06/01/2027 inclusive (Brasília); ajuste CAMPAIGN_START se quiser aceitar contribuições anteriores. O perfil público não identifica campanhas: todos os apoios elegíveis da conta nesse período entram nesta campanha. Se houver outros projetos simultâneos, use referência de checkout ou conta dedicada. Os botões continuam levando exclusivamente ao perfil https://livepix.gg/eufelipemateus.
 
## Jogo Rust
No cristmans-game, em bevy/src/integrations/tiktok.rs, antes de descartar GiftMeta, publicar presentes individuais confirmados com coins > 10000. Para combo, aguardar final_event e publicar cada unidade com ID estável derivado da sala, grupo, usuário, gift_id e índice; não usar UUID aleatório por retry. Sem ID confiável, não publicar. Não somar moedas de presentes pequenos para passar o limite. Enviar fora da thread de renderização, com fila limitada, retry com backoff e mesmo ID. Sem persistência local, queda antes do ACK pode perder eventos. O jogo não foi alterado.

POST /api/natal-2026/tiktok, Authorization: Bearer GAME_TOKEN, Content-Type: application/json
`{"event_id":"room:message:123","donor":"apelido","coins":29999,"occurred_at":"2026-12-01T20:00:00-03:00"}`

## Moderação
Os presentes entram pendentes por padrão; LIVEPIX_AUTO_PUBLISH=true permite publicação automática de contribuições LivePix não sinalizadas. Acesse /natal-2026/admin por HTTPS e entre com e-mail e senha. Não existe cadastro público. Crie a conta com `php artisan natal:admin` (perguntas interativas, senha oculta, mínimo 12 caracteres) e redefina com `php artisan natal:admin seu@email.com --reset`. A senha é armazenada como hash no banco de dados. Rotas de moderação usam sessão e CSRF; o antigo token administrativo e as antigas rotas administrativas em /api foram removidos. O painel permite publicar, ocultar toda a caixa, ocultar só a mensagem, restaurar e encerrar denúncias. Denúncias não removem automaticamente; limite por IP e deduplicação por hash HMAC. Configure proxies confiáveis. Mensagens sinalizadas pelo LivePix não são guardadas. A API pública oculta mensagens a partir de 07/01/2027 00h Brasília; presentes ficam como memória. Defina consentimento, retenção e exclusão definitiva antes da produção.

## V3 — árvore procedural
Linhas triangulares de 100 unidades, sem limite fixo de slots. A posição deriva do ID persistido (IDs ocultos deixam lacunas); tamanho por tier. Canvas 2D, zoom, arraste, busca por nome, hover, clique/toque, denúncia. Atualização a cada 15 segundos em páginas de 200. A altura depende do maior ID publicado. Para volumes muito grandes será necessário implementar snapshots/deltas e testar carga. Execute node tests/layout.test.js.

## Testes pendentes
Testar OAuth e webhook real, duplicatas, limiar TikTok, moderação, expiração, carga, dependências Laravel e deploy no domínio antes de divulgar. Não há garantia de entrega/reconciliação de eventos perdidos.
