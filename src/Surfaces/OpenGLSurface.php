<?php

namespace Jovian\Toolkits\Glfw\Surfaces;

use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\FormatSpec;
use Jovian\Toolkits\Glfw\GlfwException;
use Surface\Contracts\Engines\EngineException;
use Jovian\Toolkits\Glfw\Contracts\GlfwSurface;

/**
 * The 'opengl' kind: GLFW's own context, OpenGL 3.2 core and forward compatible on macOS, OpenGL ES 3.0 through EGL
 * elsewhere. A frame is shown with no shader: the changed rects go from the frame's address into a texture, the texture,
 * attached to a framebuffer, is copied to the window the right way up, and the buffers are swapped.
 *
 * What the context uploads is said in one place, uploads(), read once the context is current: each format a frame can
 * come in, with the texture's internal format and the format its rows are read in. The texture is made for the format
 * and size of the frame it is given, and made again when a frame comes in another.
 *
 * A hidden window, by GLFW's own visible attribute, has no image to give: its frames are uploaded into the texture and
 * nothing is copied to the window or swapped; when it is shown, the texture held is copied and swapped once.
 *
 * Its place is its context, which it lends to the opengl GPU driver: a CGLContextObj on macOS, an EGLContext
 * elsewhere, made current at every lend. GLFW sizes the context's drawable with the window.
 */
class OpenGLSurface implements GlfwSurface
{
    private ?\GLFWwindow $window = null;

    /** Whether the texture holds a frame uploaded while the window was hidden, still to be swapped to it. */
    private bool $held = false;

    /** The context as lent, once it has been. */
    private ?object $context = null;

    /** Whether the context is OpenGL ES. */
    private bool $es = false;

    /** @var list<array{FormatSpec, int, int}> each format a frame can come in, its texture's internal format and the format its rows are read in */
    private array $uploads = [];

    private ?int $texture = null;

    private ?int $framebuffer = null;

    /** @var array{int, int, int}|null the width, height and internal format the texture was made with */
    private ?array $made = null;

    public static function beforeGlfwStarts(): void {}

    public function hint(): void
    {
        $this->es = glfwGetPlatform() !== GLFW_PLATFORM_COCOA;

        if ($this->es) {
            glfwWindowHint(GLFW_CLIENT_API, GLFW_OPENGL_ES_API);
            glfwWindowHint(GLFW_CONTEXT_CREATION_API, GLFW_EGL_CONTEXT_API);
            glfwWindowHint(GLFW_CONTEXT_VERSION_MAJOR, 3);
            glfwWindowHint(GLFW_CONTEXT_VERSION_MINOR, 0);

            return;
        }

        glfwWindowHint(GLFW_CLIENT_API, GLFW_OPENGL_API);
        glfwWindowHint(GLFW_CONTEXT_VERSION_MAJOR, 3);
        glfwWindowHint(GLFW_CONTEXT_VERSION_MINOR, 2);
        glfwWindowHint(GLFW_OPENGL_PROFILE, GLFW_OPENGL_CORE_PROFILE);
        glfwWindowHint(GLFW_OPENGL_FORWARD_COMPAT, GLFW_TRUE);
    }

    public function attach(\GLFWwindow $window): void
    {
        $this->window = $window;
        glfwMakeContextCurrent($window);
        $this->uploads = $this->uploads();

        glfwGetFramebufferSize($window, $width, $height);
        [, $internal, $format] = $this->uploads[0];
        $this->makeTexture($width, $height, $internal, $format);
    }

    public function formats(): array
    {
        return array_column($this->uploads, 0);
    }

    /**
     * @throws GlfwException When the frame's rows are not a whole number of pixels apart, or a texture made for it
     *                       cannot be read through a framebuffer.
     */
    public function show(PixelMemory $memory, array $rects): void
    {
        if ($memory->stride % 4 !== 0) {
            throw GlfwException::strideNotWhole($memory);
        }

        glfwMakeContextCurrent($this->window);
        [, $internal, $format] = $this->uploadFor($memory->format);

        $fresh = $this->made !== [$memory->width, $memory->height, $internal];
        if ($fresh) {
            $this->makeTexture($memory->width, $memory->height, $internal, $format);
            $rects = [[0, 0, $memory->width, $memory->height]];
        }

        glBindTexture(GL_TEXTURE_2D, $this->texture);
        glPixelStorei(GL_UNPACK_ALIGNMENT, 4);
        glPixelStorei(GL_UNPACK_ROW_LENGTH, intdiv($memory->stride, 4));
        foreach ($rects as [$x, $y, $width, $height]) {
            $first = $memory->address + $y * $memory->stride + $memory->format->rowBytes($x);
            glTexSubImage2D(GL_TEXTURE_2D, 0, $x, $y, $width, $height, $format, GL_UNSIGNED_BYTE, $first);
        }
        glPixelStorei(GL_UNPACK_ROW_LENGTH, 0);

        if (glfwGetWindowAttrib($this->window, GLFW_VISIBLE) === GLFW_FALSE) {
            $this->held = true;

            return;
        }

        $this->swap();
    }

    /** Copies the frame held while the window was hidden to it and swaps once; nothing when none was held. */
    public function windowShown(): void
    {
        if (! $this->held) {
            return;
        }

        glfwMakeContextCurrent($this->window);
        $this->swap();
    }

    /** @return list<class-string> */
    public function lends(): array
    {
        return [$this->es ? \EGLContext::class : \CGLContextObj::class];
    }

    /** @throws GlfwException When the window's context cannot be made current. */
    public function lend(string $form): object
    {
        if (is_null($this->window) || $form !== $this->lends()[0]) {
            throw EngineException::notLent($form, is_null($this->window) ? [] : $this->lends());
        }

        glfwMakeContextCurrent($this->window);
        $current = ($this->es ? eglGetCurrentContext() : CGLGetCurrentContext()) ?? throw GlfwException::contextNotCurrent();

        return $this->context ??= $current;
    }

    public function release(): void
    {
        if (is_null($this->window)) {
            return;
        }

        glfwMakeContextCurrent($this->window);
        $this->deleteTexture();
        glfwMakeContextCurrent(null);
        $this->context = null;
        $this->window = null;
    }

    /** Copies the texture to the window, turned over, and swaps the buffers; the window's context is current. */
    private function swap(): void
    {
        [$width, $height] = $this->made;
        glBindFramebuffer(GL_READ_FRAMEBUFFER, $this->framebuffer);
        glBindFramebuffer(GL_DRAW_FRAMEBUFFER, 0);
        // The texture's first row is the frame's top; the window's is its bottom: the copy turns it over.
        glBlitFramebuffer(0, 0, $width, $height, 0, $height, $width, 0, GL_COLOR_BUFFER_BIT, GL_NEAREST);
        glBindFramebuffer(GL_READ_FRAMEBUFFER, 0);
        glfwSwapBuffers($this->window);
        $this->held = false;
    }

    /**
     * What this context uploads, the format taken best first. macOS: premultiplied BGRA, then premultiplied RGBA, both
     * into an RGBA texture. OpenGL ES: premultiplied BGRA into a BGRA texture when the context has the BGRA texture
     * extension, then premultiplied RGBA into an RGBA texture.
     *
     * @return list<array{FormatSpec, int, int}>
     */
    private function uploads(): array
    {
        if (! $this->es) {
            return [
                [FormatSpec::bgra8Premultiplied(), GL_RGBA8, GL_BGRA],
                [FormatSpec::rgba8Premultiplied(), GL_RGBA8, GL_RGBA],
            ];
        }

        $uploads = [];
        if (defined('GL_BGRA_EXT') && glfwExtensionSupported('GL_EXT_texture_format_BGRA8888') === GLFW_TRUE) {
            $uploads[] = [FormatSpec::bgra8Premultiplied(), GL_BGRA_EXT, GL_BGRA_EXT];
        }
        $uploads[] = [FormatSpec::rgba8Premultiplied(), GL_RGBA8, GL_RGBA];

        return $uploads;
    }

    /** @return array{FormatSpec, int, int} the upload for $format, one of formats() as the window has checked */
    private function uploadFor(FormatSpec $format): array
    {
        return array_find($this->uploads, static fn (array $upload): bool => $upload[0]->equals($format));
    }

    /** @throws GlfwException When the texture cannot be read through a framebuffer. */
    private function makeTexture(int $width, int $height, int $internal, int $format): void
    {
        $this->deleteTexture();

        $made = null;
        glGenTextures(1, $made);
        $this->texture = $made[0];
        glBindTexture(GL_TEXTURE_2D, $this->texture);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MIN_FILTER, GL_NEAREST);
        glTexParameteri(GL_TEXTURE_2D, GL_TEXTURE_MAG_FILTER, GL_NEAREST);
        glTexImage2D(GL_TEXTURE_2D, 0, $internal, $width, $height, 0, $format, GL_UNSIGNED_BYTE, null);

        glGenFramebuffers(1, $made);
        $this->framebuffer = $made[0];
        glBindFramebuffer(GL_FRAMEBUFFER, $this->framebuffer);
        glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $this->texture, 0);
        $status = glCheckFramebufferStatus(GL_FRAMEBUFFER);
        glBindFramebuffer(GL_FRAMEBUFFER, 0);
        if ($status !== GL_FRAMEBUFFER_COMPLETE) {
            throw GlfwException::framebufferIncomplete($status);
        }

        $this->made = [$width, $height, $internal];
    }

    private function deleteTexture(): void
    {
        if (! is_null($this->framebuffer)) {
            glDeleteFramebuffers(1, [$this->framebuffer]);
        }
        if (! is_null($this->texture)) {
            glDeleteTextures(1, [$this->texture]);
        }
        $this->framebuffer = null;
        $this->texture = null;
        $this->made = null;
        $this->held = false;
    }
}
