<?php

namespace Jovian\Toolkits\Glfw\Contracts;

use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\FormatSpec;
use Jovian\Toolkits\Glfw\GlfwException;
use Surface\Contracts\Engines\EngineException;

/**
 * A kind of surface a GLFW window is made with, fixed when the window is created. Before GLFW starts, every kind sets
 * what it needs of GLFW, whatever kind the first window has. For a window, the stager asks its kind for its window hints
 * before the window is made, hands it the window after, and the window shows each frame through it, or lends the place a
 * GPU driver takes.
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

    /** The window has been shown: a frame the kind held while it was hidden is presented, once. */
    public function windowShown(): void;

    /** @return list<class-string> the forms it lends the window's place in, most wanted first; none when it lends nothing here */
    public function lends(): array;

    /**
     * The window's place in $form: the same object each time while the window lives. GLFW sizes what the place draws to
     * with the window.
     *
     * @param class-string $form
     * @throws EngineException When it does not lend the place in that form.
     * @throws GlfwException When it cannot lend the place now.
     */
    public function lend(string $form): object;

    /** Lets go of everything it made for the window. Nothing is shown or lent after this. */
    public function release(): void;
}
