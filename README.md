# Laravel-Modules

[![Latest Version](https://img.shields.io/packagist/v/absdev/laravel-modules.svg)](https://packagist.org/packages/absdev/laravel-modules)
[![Downloads](https://img.shields.io/packagist/dt/absdev/laravel-modules.svg)](https://packagist.org/packages/absdev/laravel-modules)
[![PHP](https://img.shields.io/packagist/dependency-v/absdev/laravel-modules/php.svg)](https://packagist.org/packages/absdev/laravel-modules)
[![License](https://img.shields.io/packagist/l/absdev/laravel-modules.svg)](https://packagist.org/packages/absdev/laravel-modules)

| **Laravel** | **laravel-modules** |
|-------------|---------------------|
| 13.0        | ^13.0               |

`absdev/laravel-modules` is a Laravel package which created to manage your large Laravel app using modules. Module is like a Laravel package, it has some views, controllers or models. This package is supported and tested in Laravel 8.

This package is a re-published, re-organised and maintained version of [pingpong/modules](https://github.com/pingpong-labs/modules), which isn't maintained anymore.

With one big added bonus that the original package didn't have: **tests**.

## Install

To install through Composer, by run the following command:

``` bash
composer require absdev/laravel-modules
```

The package will automatically register a service provider and alias.

Optionally, publish the package's configuration file by running:

``` bash
php artisan vendor:publish --provider="absdev\Modules\LaravelModulesServiceProvider"
```

Run the package migrations and add discovered modules to the status table:

```bash
php artisan migrate
php artisan module:sync-statuses
```

Run `php artisan module:sync-statuses --update-metadata` to also refresh the
description, version, and sort order from module manifests. Both modes preserve
the enabled state of existing modules and keep rows for modules absent from disk.

### Autoloading

By default, the module classes are not loaded automatically. You can autoload your modules using `psr-4`. For example:

``` json
{
  "autoload": {
    "psr-4": {
      "App\\": "app/",
      "Modules\\": "modules/"
    }
  }
}
```

**Tip: don't forget to run `composer dump-autoload` afterwards.**

## Documentation



## Release workflow

Push commits and release tags to [Gitea](https://git.absdev.net/mag/laravel_modules).
After the main-branch CI run passes, tag that commit on Gitea. Gitea pushes the
tag to the [GitHub mirror](https://github.com/magabsdev/laravel_modules), whose
push webhook triggers [Packagist](https://packagist.org/packages/absdev/laravel-modules).

Check the mirror and Packagist before using a new version in a consuming application.

## Credits
- [Nicolas Widart](https://github.com/nwidart)
- [gravitano](https://github.com/gravitano)
- [All Contributors](../../contributors)

## Mark Gregory
Mark Gregory is a freelance web developer specialising on the Laravel framework and Apple Application Development. visit [my website](https://absdev.net).


## License
The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
