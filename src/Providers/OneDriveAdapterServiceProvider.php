<?php

namespace Justus\FlysystemOneDrive\Providers;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Justus\FlysystemOneDrive\OneDriveAdapter;
use League\Flysystem\Filesystem;
use Microsoft\Graph\GraphServiceClient;
use Microsoft\Kiota\Authentication\Oauth\ClientCredentialContext;

class OneDriveAdapterServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {
        Storage::extend('onedrive', function ($app, $config) {

            // validate that config has tenantId, clientId and clientSecret
            if (!isset($config['tenant_id']) || !isset($config['client_id']) || !isset($config['client_secret'])) {
                throw new InvalidArgumentException('tenant_id, client_id and client_secret are required');
            }

            $options = [
                'directory_type' => $config['directory_type'],
            ];

            // 2.0
            $tokenRequestContext = new ClientCredentialContext(
                $config['tenant_id'],
                $config['client_id'],
                $config['client_secret']
            );
            // uses https://graph.microsoft.com/.default scopes
            $graphServiceClient = new GraphServiceClient($tokenRequestContext);

            $adapter = new OneDriveAdapter($graphServiceClient, $config['root'], $options);

            return new FilesystemAdapter(
                new Filesystem($adapter, $config),
                $adapter,
                $config
            );
        });
    }
}