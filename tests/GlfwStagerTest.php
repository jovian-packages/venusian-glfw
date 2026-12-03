<?php

declare(strict_types=1);

use Surface\Windows\Windows;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Engines\PixelMemory;
use Surface\Engines\FrameResponse;
use Surface\Contracts\Engines\Frame;
use Surface\Contracts\Engines\FrameOutcome;
use Jovian\Toolkits\Glfw\GlfwStager;
use Jovian\Toolkits\Glfw\GlfwWindow;
use Jovian\Toolkits\Glfw\GlfwException;
use Surface\Contracts\Windows\WindowException;
use Surface\Contracts\Windows\StagedWindow;

/*
| The 'glfw' stager and its windows, through topside's Windows facade. Every value a test compares is read back from
| GLFW or from the window itself; a window is opened hidden.
*/

it('registers the glfw stager with topside\'s windows', function (): void {
    expect(Windows::stager('glfw'))->toBeInstanceOf(GlfwStager::class)
        ->and(Windows::stager())->toBe(Windows::stager('glfw'));
});

it('refuses the native kind of surface as currently unsupported', function (): void {
    config(['glfw.surface' => 'native']);

    expect(fn () => Windows::open('Native', 320, 240))
        ->toThrow(GlfwException::class, "The 'native' kind of surface is currently unsupported.");
});

it('opens a vulkan window saying the formats the kind uploads, or refuses by name for its extension or its library', function (): void {
    config(['glfw.surface' => 'vulkan']);

    try {
        $window = Windows::open('Vulkan', 320, 240);
    } catch (GlfwException $refused) {
        expect($refused->getMessage())->toBeIn([
            GlfwException::extensionMissing('vulkan', 'vulkan')->getMessage(),
            GlfwException::vulkanUnsupported()->getMessage(),
        ]);

        return;
    }

    $surface = $window->surface();
    [$width, $height] = $window->size();
    $lends = match (glfwGetPlatform()) {
        GLFW_PLATFORM_X11 => [VkXlibSurfaceCreateInfoKHR::class],
        GLFW_PLATFORM_WAYLAND => [VkWaylandSurfaceCreateInfoKHR::class],
        default => [],
    };

    expect($window->isOpen())->toBeTrue()
        ->and($surface->size())->toBe([(int) round($width * $surface->scale()), (int) round($height * $surface->scale())])
        ->and($surface->formats())->toEqual([FormatSpec::bgra8Premultiplied(), FormatSpec::rgba8Premultiplied()])
        ->and($surface->lends())->toBe($lends);

    $window->close();

    expect($window->isOpen())->toBeFalse();
});

// Showing a frame makes the window's Vulkan of its own, on whatever device the machine has: with none that can show
// frames, or a surface that does not offer the frame's format, the frame is refused by name.
describe('a vulkan window showing a frame', function (): void {
    beforeEach(function (): void {
        config(['glfw.surface' => 'vulkan']);
        $this->window = Windows::open('Vulkan', 320, 240);
    });

    afterEach(function (): void {
        $this->window->close();
    });

    it('shows each of its formats, or refuses by name a format its surface does not offer, or a machine with no device to show on', function (int $which): void {
        $surface = $this->window->surface();
        [$width, $height] = $surface->size();
        $format = $surface->formats()[$which];
        $held = mappedMemory($width * $height * 4);

        $shown = function () use ($width, $height, $format, $held): ?string {
            try {
                $this->window->present(drawnResponse(new PixelMemory($held->address, $width, $height, $width * 4, $format, $held)));
            } catch (GlfwException $refused) {
                return $refused->getMessage();
            }

            return null;
        };
        $first = $shown();

        expect($first)->toBeIn([
            null,
            GlfwException::formatNotOffered($format, [FormatSpec::bgra8Premultiplied()])->getMessage(),
            GlfwException::formatNotOffered($format, [FormatSpec::rgba8Premultiplied()])->getMessage(),
            GlfwException::noHostImageCopy()->getMessage(),
        ]);
        // A refused frame left nothing half built on the window: the next is answered the same.
        expect($shown())->toBe($first)
            ->and($this->window->isOpen())->toBeTrue();
    })->with(['premultiplied BGRA' => [0], 'premultiplied RGBA' => [1]]);

    // A hidden window has no image to give: where a present would wait for the window system, as FIFO does for a
    // window never mapped on Wayland, a second frame handed to the swapchain would never return.
    it('takes frame after frame while hidden, handing none to the window until it is shown', function (): void {
        $surface = $this->window->surface();
        [$width, $height] = $surface->size();
        $format = $surface->formats()[0];
        $held = mappedMemory($width * $height * 4);

        try {
            foreach (range(1, 5) as $frame) {
                $this->window->present(drawnResponse(new PixelMemory($held->address, $width, $height, $width * 4, $format, $held)));
            }
        } catch (GlfwException $refused) {
            expect($refused->getMessage())->toBeIn([
                GlfwException::formatNotOffered($format, [FormatSpec::rgba8Premultiplied()])->getMessage(),
                GlfwException::noHostImageCopy()->getMessage(),
            ]);

            return;
        }

        expect(glfwGetWindowAttrib($this->window->native(), GLFW_VISIBLE))->toBe(GLFW_FALSE)
            ->and($this->window->isOpen())->toBeTrue();
    });
})->skip(! extension_loaded('vulkan'), 'the vulkan kind needs ext-vulkan');

// The place a Linux vulkan window lends. On macOS the kind lends nothing, which the first vulkan case reads.
describe('a vulkan window\'s place', function (): void {
    beforeEach(function (): void {
        config(['glfw.surface' => 'vulkan']);
        $this->window = Windows::open('Vulkan', 320, 240);
    });

    afterEach(function (): void {
        $this->window->close();
    });

    it('is the create-info of the window\'s native handles, the same object each time', function (): void {
        $surface = $this->window->surface();
        $form = $surface->lends()[0];
        $place = $surface->lend($form);
        $handles = glfwGetPlatform() === GLFW_PLATFORM_X11
            ? [[$place->dpy, $place->window], [glfwGetX11Display(), glfwGetX11Window($this->window->native())]]
            : [[$place->display, $place->surface], [glfwGetWaylandDisplay(), glfwGetWaylandWindow($this->window->native())]];

        expect($place)->toBeInstanceOf($form)
            ->and($handles[0])->toBe($handles[1])
            ->and($this->window->surface()->lend($form))->toBe($place);
    });

    it('shows no frame once it has lent its place, by name', function (): void {
        $surface = $this->window->surface();
        $surface->lend($surface->lends()[0]);
        [$width, $height] = $surface->size();
        // The refusal comes before any byte of the frame is read.
        $memory = new PixelMemory(4096, $width, $height, $width * 4, $surface->formats()[0], new stdClass());

        expect(fn () => $this->window->present(drawnResponse($memory)))
            ->toThrow(GlfwException::class, GlfwException::placeLent()->getMessage());
    });

    it('lends its place no more once it was asked to show a frame it refused, by name', function (): void {
        $surface = $this->window->surface();
        [$width, $height] = $surface->size();
        // The refusal comes before any byte of the frame is read.
        $memory = new PixelMemory(4096, $width, $height, $width * 4 + 1, $surface->formats()[0], new stdClass);

        expect(fn () => $this->window->present(drawnResponse($memory)))
            ->toThrow(GlfwException::class, GlfwException::strideNotWhole($memory)->getMessage())
            ->and(fn () => $this->window->surface()->lend($surface->lends()[0]))
            ->toThrow(GlfwException::class, GlfwException::framesShown()->getMessage());
    });

    it('lends its place no more once it was asked to show a frame, by name, whether or not the machine could show it', function (): void {
        $surface = $this->window->surface();
        [$width, $height] = $surface->size();
        $held = mappedMemory($width * $height * 4);
        $form = $surface->lends()[0];

        try {
            $this->window->present(drawnResponse(new PixelMemory($held->address, $width, $height, $width * 4, $surface->formats()[0], $held)));
        } catch (GlfwException $refused) {
            expect($refused->getMessage())->toBe(GlfwException::noHostImageCopy()->getMessage());
        }

        expect(fn () => $this->window->surface()->lend($form))
            ->toThrow(GlfwException::class, GlfwException::framesShown()->getMessage());
    });
})->skip(PHP_OS_FAMILY !== 'Linux' || ! extension_loaded('vulkan'), 'a vulkan window lends its place on Linux, with ext-vulkan');

describe('an opengl window', function (): void {
    beforeEach(function (): void {
        config(['glfw.surface' => 'opengl']);
        $this->window = Windows::open('Orrery', 320, 240);
    });

    afterEach(function (): void {
        $this->window->close();
    });

    it('is a staged window, open, with the title and size it was opened with', function (): void {
        expect($this->window)->toBeInstanceOf(GlfwWindow::class)
            ->and($this->window)->toBeInstanceOf(StagedWindow::class)
            ->and($this->window->isOpen())->toBeTrue()
            ->and($this->window->title())->toBe('Orrery')
            ->and($this->window->size())->toBe([320, 240]);
    });

    it('hands an engine its size in pixels, its size times its scale', function (): void {
        $surface = $this->window->surface();
        [$width, $height] = $this->window->size();

        expect($surface->size())->toBe([(int) round($width * $surface->scale()), (int) round($height * $surface->scale())])
            ->and($surface->scale())->toBeGreaterThan(0.0);
    });

    it('lends its context, a CGL context on macOS and an EGL context on Linux, made current at each lend', function (): void {
        $cocoa = glfwGetPlatform() === GLFW_PLATFORM_COCOA;
        $form = $cocoa ? CGLContextObj::class : EGLContext::class;
        $current = fn (): ?object => $cocoa ? CGLGetCurrentContext() : eglGetCurrentContext();
        $surface = $this->window->surface();

        expect($surface->lends())->toBe([$form]);

        glfwMakeContextCurrent(null);
        $context = $surface->lend($form);

        expect($context)->toBeInstanceOf($form)
            ->and($current()?->pointer())->toBe($context->pointer());

        glfwMakeContextCurrent(null);

        expect($this->window->surface()->lend($form))->toBe($context)
            ->and($current()?->pointer())->toBe($context->pointer());
    });

    // A hidden window has no image to give: where a swap would wait for the window system, as one at interval 1 does for
    // a window never mapped on Wayland, a second frame swapped to it would never return.
    it('takes frame after frame while hidden, swapping none to the window until it is shown', function (): void {
        $surface = $this->window->surface();
        [$width, $height] = $surface->size();
        glfwMakeContextCurrent($this->window->native());
        $address = glMappedMemory($width * $height * 4);

        foreach (range(1, 5) as $frame) {
            $this->window->present(drawnResponse(new PixelMemory($address, $width, $height, $width * 4, $surface->formats()[0], new stdClass)));
        }

        expect(glfwGetWindowAttrib($this->window->native(), GLFW_VISIBLE))->toBe(GLFW_FALSE)
            ->and(glGetError())->toBe(GL_NO_ERROR)
            ->and($this->window->isOpen())->toBeTrue();
    });

    it('lends nothing once closed, by name', function (): void {
        $surface = $this->window->surface();
        $this->window->close();

        expect(fn () => $surface->lend($surface->lends()[0]))
            ->toThrow(WindowException::class, "The window 'Orrery' is closed.");
    });

    it('shows the formats its context uploads, premultiplied BGRA first on macOS, premultiplied RGBA always', function (): void {
        $formats = $this->window->surface()->formats();

        expect(end($formats))->toEqual(FormatSpec::rgba8Premultiplied());
        if (glfwGetPlatform() === GLFW_PLATFORM_COCOA) {
            expect($formats)->toEqual([FormatSpec::bgra8Premultiplied(), FormatSpec::rgba8Premultiplied()]);
        }
    });

    it('takes a new title and a new size', function (): void {
        $this->window->setTitle('Sky')->resize(400, 300);
        // A window system may answer a resize later than the request (X11 does): the stager pumps until it has.
        $deadline = hrtime(true) + 1_000_000_000;
        while ($this->window->size() !== [400, 300] && hrtime(true) < $deadline) {
            Windows::stager()->pump();
        }

        expect($this->window->title())->toBe('Sky')
            ->and($this->window->size())->toBe([400, 300]);
    });

    it('is open until the stager pumps after its close was asked for, and closed after', function (): void {
        glfwSetWindowShouldClose($this->window->native(), GLFW_TRUE);

        expect($this->window->isOpen())->toBeTrue();

        Windows::stager()->pump();

        expect($this->window->isOpen())->toBeFalse()
            ->and($this->window->native())->toBeNull();
    });

    it('closes once: no longer open, no size, and nothing more asked of it', function (): void {
        $this->window->close();
        $this->window->close();

        expect($this->window->isOpen())->toBeFalse()
            ->and($this->window->surface()->size())->toBe([0, 0])
            ->and(fn () => $this->window->show())->toThrow(WindowException::class, "The window 'Orrery' is closed.");
    });
});
