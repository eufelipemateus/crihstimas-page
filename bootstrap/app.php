<?php
$app = Illuminate\Foundation\Application::configure(basePath: dirname(__DIR__))
 ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')
 ->withCommands([App\Console\Commands\CreateAdmin::class, App\Console\Commands\LivePixWebhook::class, App\Console\Commands\ChristmasPublish::class, App\Console\Commands\ChristmasSigningKey::class, App\Console\Commands\LivePixReconcile::class, App\Console\Commands\ChristmasBackfill::class, App\Console\Commands\ConsumeChristmasDirectorOutbox::class, App\Console\Commands\ChristmasReadiness::class])
 ->withMiddleware(function(Illuminate\Foundation\Configuration\Middleware $middleware) {})
 ->withExceptions(function(Illuminate\Foundation\Configuration\Exceptions $exceptions) {})
 ->create();
$app->booting(function() use ($app) {
 $config=$app->make('config');
 $redis=$config->get('database.redis.default',[]);
 $config->set('database.redis.christmas_sse',array_replace($redis,['persistent'=>false,'read_timeout'=>3]));
});
$app->bind(\App\Services\Christmas\DirectorWorkerGateway::class, \App\Services\Christmas\DirectorCoordinator::class);
return $app;
