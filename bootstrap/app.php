<?php

use App\Http\Middleware\EnsureCommercialCompanyAccess;
use App\Http\Middleware\EnsureCommercialManager;
use App\Http\Middleware\EnsureCommercialWorkspace;
use App\Http\Middleware\EnsureUserAccessActiveV3038;
use App\Http\Middleware\VerifyHubSpotWebhookSignature;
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
        // EC_ACCESS_USERS_V3038: block revoked accounts even on non-commercial web routes.
        $middleware->web(append: [EnsureUserAccessActiveV3038::class]);

        $middleware->validateCsrfTokens(
            except: [
                'webhooks/hubspot',
                'email/descadastro/*', // EC_CAMPAIGN_RELEASE_V8: HMAC; POST sem CSRF para RFC 8058
            ]
        );

        $middleware->alias([
            'commercial.manager' => EnsureCommercialManager::class,
            'commercial.workspace' => EnsureCommercialWorkspace::class,

            'commercial.company-access' => EnsureCommercialCompanyAccess::class,

            'hubspot.signature' => VerifyHubSpotWebhookSignature::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
