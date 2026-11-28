<?php
namespace App\Console\Commands;

use App\Models\Admin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class CreateAdmin extends Command
{
 protected $signature = 'natal:admin {email? : E-mail do administrador} {--reset : Alterar senha de uma conta existente}';
 protected $description = 'Criar administrador da campanha ou redefinir sua senha';

 public function handle(): int
 {
  $email = mb_strtolower(trim((string) ($this->argument('email') ?? $this->ask('E-mail do administrador'))));
  if (Validator::make(['email'=>$email],['email'=>'required|email:rfc|max:254'])->fails()) {
   $this->error('Informe um e-mail válido.');
   return self::FAILURE;
  }
  $admin = Admin::where('email',$email)->first();
  if ($admin && !$this->option('reset')) {
   $this->error('Conta existente. Use --reset para alterar a senha.');
   return self::FAILURE;
  }
  if (!$admin && $this->option('reset')) {
   $this->error('Conta não encontrada.');
   return self::FAILURE;
  }
  $password = $this->secret('Senha (mínimo de 12 caracteres)');
  if (!is_string($password) || mb_strlen($password)<12 || strlen($password)>72) {
   $this->error('Use ao menos 12 caracteres e no máximo 72 bytes.');
   return self::FAILURE;
  }
  if ($password !== $this->secret('Confirme a senha')) {
   $this->error('As senhas não conferem.');
   return self::FAILURE;
  }
  $admin ??= new Admin(['email'=>$email]);
  $admin->password = Hash::make($password);
  $admin->save();
  $this->info('Administrador salvo. Acesse /natal-2026/admin/login.');
  return self::SUCCESS;
 }
}
