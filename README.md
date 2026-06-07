![![Banner]](https://banners.beyondco.de/Flysystem%20OneDrive.png?theme=light&packageManager=composer+require&packageName=justus%2Fflysystem-onedrive&pattern=architect&style=style_1&description=A+flysystem+driver+for+OneDrive+that+uses+the+Microsoft+Graph+API&md=1&showWatermark=0&fontSize=100px&images=cloud)

# Flysystem adapter for Microsoft OneDrive
This package contains a Flysystem OneDrive adapter, which makes use of the Microsoft Graph API.
The adapter is ready for the latest Laravel 13.x version. For previous Laravel versions, please look at previous tags/releases.

You can use this package to access files stored in onedrive or sharepoint folders from your PHP or Laravel web applications.

[![CI](https://github.com/doerffler/flysystem-onedrive/actions/workflows/code_checks.yaml/badge.svg?branch=main)](https://github.com/doerffler/flysystem-onedrive/actions/workflows/code_checks.yaml) 
[![Latest Stable Version](http://poser.pugx.org/justus/flysystem-onedrive/v)](https://packagist.org/packages/justus/flysystem-onedrive)
[![Total Downloads](http://poser.pugx.org/justus/flysystem-onedrive/downloads)](https://packagist.org/packages/justus/flysystem-onedrive) 
[![Latest Unstable Version](http://poser.pugx.org/justus/flysystem-onedrive/v/unstable)](https://packagist.org/packages/justus/flysystem-onedrive)
[![License](http://poser.pugx.org/justus/flysystem-onedrive/license)](https://packagist.org/packages/justus/flysystem-onedrive) 
[![PHP Version Require](http://poser.pugx.org/justus/flysystem-onedrive/require/php)](https://packagist.org/packages/justus/flysystem-onedrive)

## 1. Installation
Simply install the package using composer:

```bash
composer require justus/flysystem-onedrive
```

## 2. Usage

### Laravel Usage
1. Add the following variables to your ``.env`` file

example for 'personal' OneDrive
```dotenv
ONEDRIVE_ROOT=me
ONEDRIVE_TENANT_ID=your-tenant-id
ONEDRIVE_CLIENT_ID=your-client-id
ONEDRIVE_CLIENT_SECRET=your-client-secret
ONEDRIVE_DIR_TYPE=drives
```
example for 'group shared' OneDrive
```dotenv
ONEDRIVE_ROOT="{group_id}/drive"
ONEDRIVE_TENANT_ID=your-tenant-id
ONEDRIVE_CLIENT_ID=your-client-id
ONEDRIVE_CLIENT_SECRET=your-client-secret
ONEDRIVE_DIR_TYPE=groups
```


2. In the file ``config/filesystems.php``, please add the following code snippet to the disks section

```php
'onedrive' => [
    'driver' => 'onedrive',
    'root' => env('ONEDRIVE_ROOT'),
    'tenantId' => env('ONEDRIVE_TENANT_ID'),
    'clientId' => env('ONEDRIVE_CLIENT_ID'),
    'clientSecret' => env('ONEDRIVE_CLIENT_SECRET'),
    'directory_type' => env('ONEDRIVE_DIR_TYPE')
],
```

3. Add the ``OneDriveAdapterServiceProvider`` in ``config/app.php``

```php
'providers' => [
    // ...
    Justus\FlysystemOneDrive\Providers\OneDriveAdapterServiceProvider::class,
    // ...
],
```

There are two established approaches of using the package
- On demand: Recommended if you want to dynamically configure the disk at runtime
```php
$disk = Storage::build([
    'driver' => config('filesystems.disks.onedrive.driver'),
    'root' => config('filesystems.disks.onedrive.root'),
    'directory_type' => config('filesystems.disks.onedrive.directory_type'),
    'tenantId' => 'your-tenant-id',
    'clientId' => 'your-client-id',
    'clientSecret' => 'your-client-secret',
]);

$disk->makeDirectory('test');
```
- Default with Storage Facade: Recommended if you use static credentials.
```php
Storage::disk('onedrive')->makeDirectory('test');
```
### PHP Usage
Usage in php without Laravel framework
```php
$options = [

];

$tokenRequestContext = new \Microsoft\Kiota\Authentication\Oauth\ClientCredentialContext(
    'tenantId',
    'clientId',
    'clientSecret'
);
$graphServiceClient = new \Microsoft\Graph\GraphServiceClient($tokenRequestContext);

$adapter = new OneDriveAdapter($graphServiceClient, 'root/path', $options);

$filesystem = new League\Flysystem\Filesystem($adapter);

$filesystem->createDirectory('test');
```

## 3. Changelog
Please see CHANGELOG for more information on recent changes.

## 4. Testing
```bash
composer test
```

## 5. Security
If you discover any security related issues, please write an email to jdonner@doerffler.com instead of using the issue tracker.

## 6. License
The MIT License (MIT). Please see License File for more information.
