<?php

declare(strict_types=1);

use Surface\Windows\Windows;
use Surface\NutsAndBolts\FormatSpec;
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

it('opens a vulkan window, or refuses by name for its extension, its library or a device without host image copy', function (): void {
    config(['glfw.surface' => 'vulkan']);

    try {
        $window = Windows::open('Vulkan', 320, 240);
    } catch (GlfwException $refused) {
        expect($refused->getMessage())->toBeIn([
            GlfwException::extensionMissing('vulkan', 'vulkan')->getMessage(),
            GlfwException::vulkanUnsupported()->getMessage(),
            GlfwException::noHostImageCopy()->getMessage(),
        ]);

        return;
    }

    $surface = $window->surface();
    [$width, $height] = $window->size();

    expect($window->isOpen())->toBeTrue()
        ->and($surface->size())->toBe([(int) round($width * $surface->scale()), (int) round($height * $surface->scale())])
        ->and($surface->formats())->not->toBe([])
        ->and(array_filter($surface->formats(), static fn (FormatSpec $format): bool => ! $format->equals(FormatSpec::bgra8Premultiplied()) && ! $format->equals(FormatSpec::rgba8Premultiplied())))->toBe([]);

    $window->close();

    expect($window->isOpen())->toBeFalse();
});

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

    it('hands an engine its size in pixels, its size times its scale, and lends nothing', function (): void {
        $surface = $this->window->surface();
        [$width, $height] = $this->window->size();

        expect($surface->size())->toBe([(int) round($width * $surface->scale()), (int) round($height * $surface->scale())])
            ->and($surface->scale())->toBeGreaterThan(0.0)
            ->and($surface->lends())->toBe([]);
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
