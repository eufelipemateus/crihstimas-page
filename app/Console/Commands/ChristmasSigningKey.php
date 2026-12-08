<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use App\Services\Christmas\SnapshotSigner;
final class ChristmasSigningKey extends Command {
 protected $signature='christmas:signing-key {--generate}';
 protected $description='Print the public key; optionally generate a private seed once';
 public function handle(SnapshotSigner $signer): int {
  if($this->option('generate')){
   $path=config('christmas.signing_seed_file');
   if(config('christmas.signing_seed') || file_exists($path)){ $this->error('Signing seed already exists');return self::FAILURE;}
   if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);
   $old=umask(0077);
   try {
    $fp=fopen($path,'x');
    if(!$fp)return self::FAILURE;
    try {
     $seed=base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES));
     if(fwrite($fp,$seed)!==strlen($seed))throw new \RuntimeException('Could not write signing seed');
    } finally {fclose($fp);}
   } finally {umask($old);}
  }
  $this->line($signer->publicKey());
  return self::SUCCESS;
 }
}
