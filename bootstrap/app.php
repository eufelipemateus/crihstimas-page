<?php
return Illuminate\Foundation\Application::configure(basePath: dirname(__DIR__))
 ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', health: '/up')
 ->withMiddleware(function(Illuminate\Foundation\Configuration\Middleware $middleware) {})
 ->withExceptions(function(Illuminate\Foundation\Configuration\Exceptions $exceptions) {})
 ->create();
