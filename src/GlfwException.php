<?php

namespace Jovian\Toolkits\Glfw;

use Surface\Engines\PixelMemory;
use Surface\Contracts\Windows\WindowException;

/** What the GLFW stager refuses, each by name. */
class GlfwException extends WindowException
{
    public static function initFailed(string $description): self
    {
        return new self("GLFW could not start: {$description}");
    }

    public static function extensionMissing(string $kind, string $extension): self
    {
        return new self("The '{$kind}' kind of surface needs ext-{$extension}, which is not loaded.");
    }

    public static function libraryMissing(string $kind, string $description): self
    {
        return new self("The '{$kind}' kind of surface needs a library this machine does not have: {$description}");
    }

    public static function vulkanUnsupported(): self
    {
        return new self("The 'vulkan' kind of surface needs a Vulkan loader and driver GLFW can find, and glfwVulkanSupported() says there is none.");
    }

    public static function vulkanFailed(string $call, int $result): self
    {
        return new self("{$call}() answered {$result}.");
    }

    public static function noHostImageCopy(): self
    {
        return new self("No Vulkan 1.4 device that presents to the window has host image copy.");
    }

    /** @param list<int> $layouts */
    public static function noCopyLayout(array $layouts): self
    {
        return new self('The device copies host memory into an image only in layouts '.(implode(', ', $layouts) ?: 'none').', and neither TRANSFER_DST_OPTIMAL nor GENERAL is among them.');
    }

    public static function noMemoryType(int $allowed): self
    {
        return new self(sprintf('The device has none of the memory types the image allows (bits 0x%X).', $allowed));
    }

    public static function unsupported(string $kind): self
    {
        return new self("The '{$kind}' kind of surface is currently unsupported.");
    }

    public static function openFailed(string $title, string $description): self
    {
        return new self("GLFW could not open the window '{$title}': {$description}");
    }

    public static function framebufferIncomplete(int $status): self
    {
        return new self(sprintf('The texture a frame is shown from cannot be read through a framebuffer: status 0x%04X.', $status));
    }

    public static function strideNotWhole(PixelMemory $memory): self
    {
        return new self("A frame's rows are {$memory->stride} bytes apart, which is not a whole number of its 4-byte pixels.");
    }
}
