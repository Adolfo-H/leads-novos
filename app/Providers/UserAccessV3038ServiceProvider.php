<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

final class UserAccessV3038ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The authentication provider is scoped; historical Eloquent relations remain unfiltered.
        Auth::provider('prospector-active-users', static function (Application $app, array $config): EloquentUserProvider {
            $model = $config['model'] ?? User::class;
            $provider = new EloquentUserProvider($app->make(Hasher::class), is_string($model) ? $model : User::class);

            return $provider->withQuery(static fn ($query) => $query->where('commercial_role', '!=', User::ROLE_REMOVED));
        });
    }
}
