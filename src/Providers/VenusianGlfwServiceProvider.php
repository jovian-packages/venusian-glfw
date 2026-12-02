<?php

namespace Jovian\Toolkits\Glfw\Providers;

use Surface\Windows\Windows;
use Jovian\Toolkits\Glfw\GlfwStager;
use Voyager\Contracts\Core\FrameworkCore;
use Voyager\NutsAndBolts\ServiceProvider;
use Jovian\Toolkits\Glfw\Surfaces\GlfwSurfaceManager;

/**
 * Merges the package's config, the kind of surface a GLFW window is made with; registers the package's surface manager
 * as glfw.surfaces; and registers the 'glfw' stager with topside's windows.
 */
class VenusianGlfwServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->registerSingleton('glfw.surfaces', fn (FrameworkCore $app) => new GlfwSurfaceManager($app));
        $this->app->alias('glfw.surfaces', GlfwSurfaceManager::class);
    }

    public function boot(): void
    {
        $source = realpath($raw = __DIR__.'/../../config/glfw.php') ?: $raw;
        $this->publishes([$source => $this->app->configPath('glfw.php')], 'glfw-config');
        $this->mergeConfigFrom($source, 'glfw');

        Windows::extend('glfw', fn (FrameworkCore $app) => new GlfwStager($app->make('glfw.surfaces')));
    }
}
