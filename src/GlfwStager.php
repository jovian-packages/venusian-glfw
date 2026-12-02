<?php

namespace Jovian\Toolkits\Glfw;

use Surface\Contracts\Windows\Stager;
use Jovian\Toolkits\Glfw\Surfaces\GlfwSurfaceManager;

/**
 * The 'glfw' stager. GLFW is started once, at the first window, after every kind of surface has set what it needs of
 * GLFW. A window is opened hidden, with the kind of surface glfw.surface names: the kind sets its hints, GLFW makes the
 * window, and the kind is handed it. pump() is glfwPollEvents(), then the closing of each open window whose close was
 * asked for: GLFW forbids destroying a window from inside the callbacks glfwPollEvents() runs.
 */
class GlfwStager implements Stager
{
    private bool $started = false;

    /** @var list<GlfwWindow> the windows it opened that are still open */
    private array $windows = [];

    public function __construct(
        private readonly GlfwSurfaceManager $surfaces,
    ) {}

    /**
     * @throws GlfwException When GLFW cannot start, the kind's extension or library is missing, the kind is
     *                       unsupported, or GLFW cannot open the window.
     */
    public function open(string $title, int $width, int $height): GlfwWindow
    {
        $kind = $this->surfaces->getDefaultDriver();
        $surface = $this->surfaces->surface($kind);
        $this->start();

        glfwDefaultWindowHints();
        glfwWindowHint(GLFW_VISIBLE, GLFW_FALSE);
        $surface->hint();

        $native = glfwCreateWindow($width, $height, $title);
        if (is_null($native)) {
            $code = glfwGetError($description);
            if (in_array($code, [GLFW_API_UNAVAILABLE, GLFW_VERSION_UNAVAILABLE], true)) {
                throw GlfwException::libraryMissing($kind, (string) $description);
            }

            throw GlfwException::openFailed($title, (string) $description);
        }

        $surface->attach($native);

        return $this->windows[] = new GlfwWindow($native, $surface, $title);
    }

    public function pump(): void
    {
        if (! $this->started) {
            return;
        }

        glfwPollEvents();

        foreach ($this->windows as $window) {
            if ($window->closeRequested()) {
                $window->close();
            }
        }
        $this->windows = array_values(array_filter($this->windows, static fn (GlfwWindow $window): bool => $window->isOpen()));
    }

    /** @throws GlfwException When GLFW cannot start. */
    private function start(): void
    {
        if ($this->started) {
            return;
        }

        $this->surfaces->prepare();
        if (glfwInit() !== GLFW_TRUE) {
            glfwGetError($description);

            throw GlfwException::initFailed((string) $description);
        }

        $this->started = true;
    }
}
