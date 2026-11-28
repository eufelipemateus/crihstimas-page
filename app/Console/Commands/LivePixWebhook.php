<?php
namespace App\Console\Commands;

use App\Services\LivePixClient;
use Illuminate\Console\Command;
use Throwable;

class LivePixWebhook extends Command
{
 protected $signature='natal:livepix-webhook {--register : Cadastrar o webhook se ainda não existir}';
 protected $description='Verificar a conta e a configuração do webhook LivePix, ou cadastrá-lo';

 public function handle(LivePixClient $client): int {
  $secret=config('campaign.webhook_secret');
  $url=rtrim((string)config('app.url'),'/');
  $parts=parse_url($url);
  if(!is_string($secret)||!preg_match('/^[A-Za-z0-9_-]{32,128}$/D',$secret)||!is_array($parts)||($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['query'],$parts['fragment'])||isset($parts['user'])||isset($parts['pass'])){
   $this->error('Configure APP_URL HTTPS e LIVEPIX_WEBHOOK_SECRET (32 a 128 caracteres seguros para URL).');
   return self::FAILURE;
  }
  $target=$url.'/api/natal-2026/livepix/'.$secret;
  try {
   $account=$client->request('GET','account')->json('data');
   if(!is_array($account)||!is_string($account['id']??null)||($account['username']??null)!=='eufelipemateus'){
    $this->error('As credenciais não identificam o perfil esperado eufelipemateus.');
    return self::FAILURE;
   }
   if(config('campaign.user_id')!==$account['id']){
    $this->warn('Configure LIVEPIX_USER_ID='.$account['id'].' no .env e execute php artisan optimize:clear.');
    return self::FAILURE;
   }
   // Verifica também a permissão de leitura sem exibir dados de apoiadores.
   $client->request('GET','messages',['limit'=>1,'page'=>1]);
   $found=false;
   for($page=1;$page<=100;$page++){
    $rows=$client->request('GET','webhooks',['page'=>$page,'limit'=>20])->json('data');
    if(!is_array($rows))throw new \RuntimeException('Lista de webhooks inválida.');
    foreach($rows as $row)if(($row['url']??null)===$target){$found=true;break 2;}
    if(count($rows)<20)break;
    if($page===100)throw new \RuntimeException('Limite de páginas atingido; revise webhooks existentes.');
   }
   if($found){$this->info('Conta verificada. Webhook já cadastrado.');return self::SUCCESS;}
   if(!$this->option('register')){$this->warn('Webhook ainda não cadastrado. Execute novamente com --register.');return self::FAILURE;}
   $result=$client->request('POST','webhooks',['url'=>$target])->json('data.id');
   if(!is_string($result)||$result==='')throw new \RuntimeException('ID do webhook ausente.');
   $this->info('Webhook cadastrado com sucesso para eufelipemateus.');
   return self::SUCCESS;
  }catch(Throwable $e){
   $this->error('Falha ao consultar/cadastrar LivePix. Confira credenciais, permissões e conectividade. Não foram exibidos segredos.');
   return self::FAILURE;
  }
 }
}
