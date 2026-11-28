<!doctype html>
<html lang="pt-BR">
<head>
 <meta charset="utf-8">
 <meta name="viewport" content="width=device-width,initial-scale=1">
 <meta name="robots" content="noindex,nofollow">
 <title>Login • Administração Natal 2026</title>
 <link rel="stylesheet" href="{{ asset('natal-assets/tree.css') }}">
</head>
<body class="admin-login">
 <main class="login-wrap">
  <a class="back-link" href="{{ url('/natal-2026') }}">← Voltar à árvore pública</a>
  <section class="login-card" aria-labelledby="login-title">
   <div class="login-mark" aria-hidden="true">✦</div>
   <p class="eyebrow">FELIPE MATEUS · NATAL 2026</p>
   <h1 id="login-title">Área administrativa</h1>
   <p class="hint login-intro">Entre para gerenciar os presentes, mensagens e denúncias da comunidade.</p>
   <form method="POST" action="{{ route('natal.admin.login') }}">
    @csrf
    @if($errors->any())
     <div class="login-error" role="alert">{{ $errors->first() }}</div>
    @endif
    <label for="email">E-mail</label>
    <input id="email" name="email" type="email" value="{{ old('email') }}" placeholder="Seu e-mail" autocomplete="username" maxlength="254" required autofocus>
    <label for="password">Senha</label>
    <input id="password" name="password" type="password" placeholder="Sua senha" autocomplete="current-password" maxlength="72" required>
    <button class="cta login-submit" type="submit">Entrar no painel <span aria-hidden="true">→</span></button>
   </form>
   <p class="login-note">Acesso exclusivo para administradores autorizados.</p>
  </section>
  <p class="hint">Campanha de Natal 2026 · Área restrita</p>
 </main>
</body>
</html>
