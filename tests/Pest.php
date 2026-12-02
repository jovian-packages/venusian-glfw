<?php

declare(strict_types=1);

use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Core\Providers\TopsideServiceProvider;
use Jovian\Toolkits\Glfw\Providers\VenusianGlfwServiceProvider;

if (! extension_loaded('glfw')) {
    throw new RuntimeException('venusian-glfw tests need ext-glfw loaded.');
}

/*
| Every test gets a fresh framework core with topside and this package registered, with 'glfw' named as the stager.
| A window a test opens is hidden: nobody sees it.
*/
pest()->beforeEach(function (): void {
    $this->app = glfwApp();
})->in(__DIR__);

/**
 * A booted framework core with topside's providers and this package's, over $config.
 */
function glfwApp(array $config = []): RenderedInstance
{
    $app = new RenderedInstance(sys_get_temp_dir());
    $app->registerInstance('config', new Repository(array_replace_recursive([
        'app' => ['name' => 'venusian-glfw-tests'],
        'windows' => ['default' => 'glfw'],
    ], $config)));
    $app->register(TopsideServiceProvider::class);
    $app->register(VenusianGlfwServiceProvider::class);
    $app->boot();

    return $app;
}
