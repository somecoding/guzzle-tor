<?php

namespace GuzzleTor;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Illuminate\Support\ServiceProvider;

class TorServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/guzzle-tor.php', 'guzzle-tor');

        $this->app->singleton('guzzle-tor.client', function ($app) {
            $config = $app['config']->get('guzzle-tor', []);
            $stack = HandlerStack::create();
            $stack->push(Middleware::tor(
                $config['proxy'] ?? '127.0.0.1:9050',
                $config['tor_control'] ?? '127.0.0.1:9051'
            ));

            $clientOptions = $config['client'] ?? [];
            $clientOptions['handler'] = $stack;

            return new Client($clientOptions);
        });
    }

    public function boot()
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/guzzle-tor.php' => config_path('guzzle-tor.php')
            ], 'guzzle-tor-config');
        }
    }
}