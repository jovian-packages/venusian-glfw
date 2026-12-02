<?php

namespace Jovian\Toolkits\Glfw\Surfaces;

use Voyager\NutsAndBolts\Manager;
use Jovian\Toolkits\Glfw\GlfwException;
use Jovian\Toolkits\Glfw\Contracts\GlfwSurface;

/**
 * The kinds of surface a GLFW window is made with: 'opengl', 'vulkan' and 'native'; the default is the one glfw.surface
 * names. Each window gets a surface of its own, so surface() makes a new one each time and keeps none. A kind checks for
 * its extension, then for its library, as it is made.
 */
class GlfwSurfaceManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return config('glfw.surface');
    }

    /**
     * A new surface of the kind named $kind; null is the one glfw.surface names.
     *
     * @throws GlfwException When the kind's extension is missing, or the kind is unsupported.
     */
    public function surface(?string $kind = null): GlfwSurface
    {
        return $this->createDriver($kind ?? $this->getDefaultDriver());
    }

    /** Lets every kind set what it needs of GLFW before glfwInit(): called once, as the stager starts GLFW. */
    public function prepare(): void
    {
        foreach ($this->kinds() as $kind) {
            $kind::beforeGlfwStarts();
        }
    }

    /** @return list<class-string<GlfwSurface>> every kind of surface the package has a class for */
    private function kinds(): array
    {
        return [OpenGLSurface::class, VulkanSurface::class];
    }

    protected function createOpenglDriver(): GlfwSurface
    {
        if (! extension_loaded('opengl')) {
            throw GlfwException::extensionMissing('opengl', 'opengl');
        }

        return new OpenGLSurface();
    }

    protected function createVulkanDriver(): GlfwSurface
    {
        if (! extension_loaded('vulkan')) {
            throw GlfwException::extensionMissing('vulkan', 'vulkan');
        }

        return new VulkanSurface();
    }

    protected function createNativeDriver(): GlfwSurface
    {
        throw GlfwException::unsupported('native');
    }
}
