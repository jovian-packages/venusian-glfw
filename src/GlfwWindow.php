<?php

namespace Jovian\Toolkits\Glfw;

use Surface\Engines\PixelMemory;
use Surface\Windows\StagedWindow;
use Jovian\Toolkits\Glfw\Contracts\GlfwSurface;

/**
 * A GLFW window: its pixel size is GLFW's framebuffer size, its scale GLFW's content scale, and its formats, the
 * showing of a frame and the place it lends are its kind of surface's. GLFW's framebuffer-size and content-scale callbacks say it may have
 * changed. A close the library asks for (the window's close button, or Quit on macOS) sets GLFW's close flag, and the
 * stager closes the window after glfwPollEvents() returns: GLFW forbids destroying a window from inside a callback.
 */
class GlfwWindow extends StagedWindow
{
    private ?\GLFWwindow $native;

    public function __construct(
        \GLFWwindow $native,
        private readonly GlfwSurface $surface,
        private string $title,
    ) {
        $this->native = $native;

        glfwSetFramebufferSizeCallback($native, function (): void { $this->sizeChanged(); });
        glfwSetWindowContentScaleCallback($native, function (): void { $this->sizeChanged(); });
    }

    /** The GLFW window, while it is open. */
    public function native(): ?\GLFWwindow
    {
        return $this->native;
    }

    /** Whether GLFW's close flag is set: the library, or the application through GLFW, asked for the window to close. */
    public function closeRequested(): bool
    {
        return ! is_null($this->native) && glfwWindowShouldClose($this->native) === GLFW_TRUE;
    }

    public function title(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->guardLive();

        glfwSetWindowTitle($this->native, $title);
        $this->title = $title;

        return $this;
    }

    /** @return array{int, int} */
    public function size(): array
    {
        if (is_null($this->native)) {
            return [0, 0];
        }

        glfwGetWindowSize($this->native, $width, $height);

        return [$width, $height];
    }

    public function resize(int $width, int $height): static
    {
        $this->guardLive();

        glfwSetWindowSize($this->native, $width, $height);

        return $this;
    }

    public function show(): static
    {
        $this->guardLive();

        glfwShowWindow($this->native);
        $this->surface->windowShown();

        return $this;
    }

    public function hide(): static
    {
        $this->guardLive();

        glfwHideWindow($this->native);

        return $this;
    }

    /**
     * Lets go of the surface, destroys the window in GLFW and says it is closed. Nothing happens the second time. Never
     * from inside a GLFW callback: GLFW forbids glfwDestroyWindow() there.
     */
    public function close(): void
    {
        if (is_null($this->native)) {
            return;
        }

        $native = $this->native;
        $this->native = null;
        glfwSetFramebufferSizeCallback($native, null);
        glfwSetWindowContentScaleCallback($native, null);
        $this->surface->release();
        glfwDestroyWindow($native);

        $this->closed();
    }

    protected function readPixelSize(): array
    {
        if (is_null($this->native)) {
            return [0, 0];
        }

        glfwGetFramebufferSize($this->native, $width, $height);

        return [$width, $height];
    }

    protected function readScale(): float
    {
        if (is_null($this->native)) {
            return 1.0;
        }

        glfwGetWindowContentScale($this->native, $scale, $unused);

        return $scale;
    }

    protected function readFormats(): array
    {
        return $this->surface->formats();
    }

    protected function applyMemory(PixelMemory $memory, array $rects): void
    {
        $this->surface->show($memory, $rects);
    }

    protected function readLends(): array
    {
        return $this->surface->lends();
    }

    protected function lendPlace(string $form): object
    {
        return $this->surface->lend($form);
    }
}
