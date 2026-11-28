<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Atrás de túnel/proxy (Cloudflare, Herd Share), o HTTPS chega por cabeçalho:
        // sem isso os links e arquivos de estilo saem em http e o navegador bloqueia.
        $middleware->trustProxies(at: '*');

        // Tema escolhido (claro/escuro): lido pelo servidor para já mandar a página
        // com a classe certa e não piscar ao navegar. Não guarda nada sensível.
        $middleware->encryptCookies(except: ['educadin_theme']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
