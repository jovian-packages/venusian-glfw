<?php

namespace Jovian\Toolkits\Glfw\Contracts;

use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\FormatSpec;

/**
 * A kind of surface a GLFW window is made with, fixed when the window is created. Before GLFW starts, every kind sets
 * what it needs of GLFW, whatever kind the first window has. For a window, the stager asks its kind for its window hints
 * before the window is made, hands it the window after, and the window shows each frame through it.
 */
interface GlfwSurface
{
    /** Sets what this kind needs of GLFW before glfwInit(); called once, as GLFW starts, for every kind. */
    public static function beforeGlfwStarts(): void;

    /** Sets the window hints this kind needs, on top of GLFW's defaults. */
    public function hint(): void;

    /** Takes the window it was hinted for, once it is made. */
    public function attach(\GLFWwindow $window): void;

    /** @return list<FormatSpec> the formats a frame can be shown in, the one taken best first */
    public function formats(): array;

    /**
     * Shows $memory in the window: the rects of it that changed, then the whole frame on the window.
     *
     * @param list<array{int, int, int, int}> $rects x, y, width, height in pixels
     */
    public function show(PixelMemory $memory, array $rects): void;

    /** Lets go of everything it made for the window. Nothing is shown after this. */
    public function release(): void;
}
