<?php
namespace App\Services;

use Illuminate\Support\Facades\{Cache,Http};
use Illuminate\Http\Client\Response;
use RuntimeException;

class LivePixClient
{
 private function cacheKey(): string {
  return 'livepix:oauth:'.hash('sha256',(string)config('campaign.client_id').'|'.(string)config('campaign.client_secret').'|'.config('campaign.scope'));
 }

 public function token(): string {
  $id=config('campaign.client_id'); $secret=config('campaign.client_secret');
  if (!$id || !$secret) throw new RuntimeException('Configure as credenciais LivePix.');
  $key=$this->cacheKey();
  if ($token=Cache::get($key)) return $token;
  return Cache::lock($key.':lock',30)->block(10,function() use($key,$id,$secret){
   if ($token=Cache::get($key)) return $token;
   $response=Http::asForm()->acceptJson()->connectTimeout(4)->timeout(10)
    ->post('https://oauth.livepix.gg/oauth2/token',[
     'grant_type'=>'client_credentials','client_id'=>$id,'client_secret'=>$secret,'scope'=>config('campaign.scope'),
    ]);
   if (!$response->successful()) throw new RuntimeException('OAuth LivePix HTTP '.$response->status());
   $token=$response->json('access_token');
   $expires=(int)$response->json('expires_in');
   if (!is_string($token)||$token===''||$expires<=0) throw new RuntimeException('Resposta OAuth inválida.');
   Cache::put($key,$token,max(1,$expires-60));
   return $token;
  });
 }

 public function request(string $method,string $path,array $data=[]): Response {
  $token=$this->token();
  $send=fn($t)=>Http::withToken($t)->acceptJson()->connectTimeout(4)->timeout(10)
   ->send($method,'https://api.livepix.gg/v2/'.$path,$method==='GET'?['query'=>$data]:['json'=>$data]);
  $response=$send($token);
  if ($response->status()===401) {
   $key=$this->cacheKey();
   Cache::lock($key.':lock',30)->block(10,function()use($key,$token){
    if(Cache::get($key)===$token) Cache::forget($key);
   });
   $response=$send($this->token());
  }
  if (!$response->successful()) throw new RuntimeException('API LivePix HTTP '.$response->status());
  return $response;
 }
}
