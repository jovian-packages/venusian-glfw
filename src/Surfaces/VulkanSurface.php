<?php

namespace Jovian\Toolkits\Glfw\Surfaces;

use VkFence;
use VkImage;
use VkQueue;
use VkDevice;
use VkInstance;
use VkSemaphore;
use VkSurfaceKHR;
use VkCommandPool;
use VkSwapchainKHR;
use VkDeviceMemory;
use VkCommandBuffer;
use Closure;
use Throwable;
use VkPhysicalDevice;
use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\FormatSpec;
use Jovian\Toolkits\Glfw\GlfwException;
use Surface\Contracts\Engines\EngineException;
use Jovian\Toolkits\Glfw\Contracts\GlfwSurface;

/**
 * The 'vulkan' kind: no client API on the window, and nothing of Vulkan's own until the first frame shown, which makes
 * an instance, a surface from glfwCreateWindowSurface(), a device and a swapchain on the surface. A frame is shown with no shader and no pipeline: the changed rects go from the frame's address into an image of
 * the kind's own with a host image copy, one command buffer copies that image to the acquired swapchain image, and the
 * swapchain image is presented.
 *
 * The device is the first Vulkan 1.4 device Vulkan lists, CPU devices after every other type, that presents to the
 * window, reports host image copy and can make the kind's image. formats() is what the kind uploads, premultiplied
 * BGRA then RGBA, said without a device; what the window's surface offers of them is read with the device, in one
 * place, uploads(), and a frame in a format it does not offer is refused. The kind's image has the swapchain's format,
 * and both are made again for a frame of another size or format, or when Vulkan says the swapchain is out of date.
 * When any of it cannot be made, what was made is destroyed, and the next frame makes it again.
 *
 * A hidden window, by GLFW's own visible attribute, has no image to give: its frames are copied into the kind's image
 * and nothing is handed to the swapchain; when it is shown, the image held is presented once.
 *
 * On Linux it also lends the window's place to the vulkan GPU driver, as the surface create-info of GLFW's native
 * handles: a VkXlibSurfaceCreateInfoKHR on X11, a VkWaylandSurfaceCreateInfoKHR on Wayland. A window takes one
 * swapchain, so a window that has lent its place shows no frame, and one asked to show a frame lends it no more, from
 * the moment it is asked, whether or not the frame could be shown. A
 * window that lends makes nothing of Vulkan's own: the driver makes the surface from the create-info.
 */
class VulkanSurface implements GlfwSurface
{
    private ?VkInstance $instance = null;

    private ?VkSurfaceKHR $surface = null;

    private ?VkPhysicalDevice $physical = null;

    private ?VkDevice $device = null;

    private ?VkQueue $queue = null;

    private int $family = 0;

    /** The layout the device copies host memory into the kind's image in. */
    private int $copyLayout = 0;

    private ?VkCommandPool $pool = null;

    private ?VkCommandBuffer $commands = null;

    private ?VkSemaphore $acquired = null;

    private ?VkFence $done = null;

    /** @var list<array{FormatSpec, int, int}> each format the surface offers a frame in, the Vulkan format and the color space it is shown in */
    private array $uploads = [];

    private ?\GLFWwindow $window = null;

    /** The surface create-info, once the place has been lent. */
    private ?object $place = null;

    /** The last frame copied into the kind's image while the window was hidden, still to be presented. */
    private ?PixelMemory $held = null;

    /** Whether the window has been asked to show a frame: it lends its place no more. */
    private bool $shows = false;

    private ?VkSwapchainKHR $swapchain = null;

    /** @var list<VkImage> */
    private array $swapchainImages = [];

    /** @var list<VkSemaphore> one for each swapchain image: its copy is finished */
    private array $copied = [];

    /** @var array{int, int} the swapchain's extent */
    private array $extent = [0, 0];

    private ?VkImage $image = null;

    private ?VkDeviceMemory $memory = null;

    /** @var array{int, int, int}|null the width, height and Vulkan format the kind's image and the swapchain were made with */
    private ?array $made = null;

    /** Whether Vulkan said the swapchain no longer matches the window: it is made again before the next frame. */
    private bool $stale = false;

    /** Hands GLFW ext-vulkan's loader, which GLFW cannot always find by name; nothing without ext-vulkan. */
    public static function beforeGlfwStarts(): void
    {
        if (! extension_loaded('vulkan')) {
            return;
        }

        $loader = vkGetInstanceProcAddr(null, 'vkGetInstanceProcAddr');
        if ($loader !== 0) {
            glfwInitVulkanLoader($loader);
        }
    }

    /**
     * @throws GlfwException When GLFW finds no Vulkan loader and driver.
     */
    public function hint(): void
    {
        if (glfwVulkanSupported() !== GLFW_TRUE) {
            throw GlfwException::vulkanUnsupported();
        }

        glfwWindowHint(GLFW_CLIENT_API, GLFW_NO_API);
    }

    public function attach(\GLFWwindow $window): void
    {
        $this->window = $window;
    }

    public function formats(): array
    {
        return array_column(self::kindFormats(), 0);
    }

    /**
     * @throws GlfwException When the window has lent its place, no device can show frames on it, its surface does not
     *                       offer the frame's format, a Vulkan call answers anything but success, or the frame's rows
     *                       are not a whole number of pixels apart.
     */
    public function show(PixelMemory $memory, array $rects): void
    {
        if (! is_null($this->place)) {
            throw GlfwException::placeLent();
        }

        $this->shows = true;

        if ($memory->stride % 4 !== 0) {
            throw GlfwException::strideNotWhole($memory);
        }

        if (is_null($this->device)) {
            $this->orNothing(fn () => $this->begin($memory));
            $rects = [[0, 0, $memory->width, $memory->height]];
        }

        [, $format, $colorSpace] = $this->uploadFor($memory->format);

        self::check('vkWaitForFences', vkWaitForFences($this->device, 1, [$this->done], true, PHP_INT_MAX));

        if ($this->stale || $this->made !== [$memory->width, $memory->height, $format]) {
            $this->orNothing(fn () => $this->make($memory->width, $memory->height, $format, $colorSpace));
            $rects = [[0, 0, $memory->width, $memory->height]];
        }

        $this->copyIn($memory, $rects);

        if (glfwGetWindowAttrib($this->window, GLFW_VISIBLE) === GLFW_FALSE) {
            $this->held = $memory;

            return;
        }

        $this->held = null;
        $this->present($memory);
    }

    /**
     * Presents the frame held while the window was hidden, from the kind's image; nothing when none was held. A
     * swapchain Vulkan said is out of date is made again, and the image filled again from the frame's memory.
     *
     * @throws GlfwException When a Vulkan call answers anything but success.
     */
    public function windowShown(): void
    {
        $memory = $this->held;
        if (is_null($memory)) {
            return;
        }

        $this->held = null;
        self::check('vkWaitForFences', vkWaitForFences($this->device, 1, [$this->done], true, PHP_INT_MAX));
        if ($this->stale) {
            [, $format, $colorSpace] = $this->uploadFor($memory->format);
            $this->orNothing(fn () => $this->make($memory->width, $memory->height, $format, $colorSpace));
            $this->copyIn($memory, [[0, 0, $memory->width, $memory->height]]);
        }

        $this->present($memory);
    }

    /**
     * Copies the kind's image to the next swapchain image and presents it. A swapchain found out of date is made again
     * and the image filled again from $memory.
     *
     * @throws GlfwException When a Vulkan call answers anything but success.
     */
    private function present(PixelMemory $memory): void
    {
        $index = $this->acquire();
        if (is_null($index)) {
            [, $format, $colorSpace] = $this->uploadFor($memory->format);
            $this->orNothing(fn () => $this->make($memory->width, $memory->height, $format, $colorSpace));
            $this->copyIn($memory, [[0, 0, $memory->width, $memory->height]]);
            $index = $this->acquire() ?? throw GlfwException::vulkanFailed('vkAcquireNextImageKHR', VK_ERROR_OUT_OF_DATE_KHR);
        }

        $this->record($index);
        self::check('vkResetFences', vkResetFences($this->device, 1, [$this->done]));
        $submit = new \VkSubmitInfo();
        $submit->waitSemaphoreCount = 1;
        $submit->pWaitSemaphores = [$this->acquired];
        $submit->pWaitDstStageMask = [VK_PIPELINE_STAGE_TRANSFER_BIT];
        $submit->commandBufferCount = 1;
        $submit->pCommandBuffers = [$this->commands];
        $submit->signalSemaphoreCount = 1;
        $submit->pSignalSemaphores = [$this->copied[$index]];
        self::check('vkQueueSubmit', vkQueueSubmit($this->queue, 1, [$submit], $this->done));

        $present = new \VkPresentInfoKHR();
        $present->waitSemaphoreCount = 1;
        $present->pWaitSemaphores = [$this->copied[$index]];
        $present->swapchainCount = 1;
        $present->pSwapchains = [$this->swapchain];
        $present->pImageIndices = [$index];
        $presented = vkQueuePresentKHR($this->queue, $present);
        if (in_array($presented, [VK_SUBOPTIMAL_KHR, VK_ERROR_OUT_OF_DATE_KHR], true)) {
            $this->stale = true;

            return;
        }
        self::check('vkQueuePresentKHR', $presented);
    }

    /** @return list<class-string> */
    public function lends(): array
    {
        return match (glfwGetPlatform()) {
            GLFW_PLATFORM_X11 => [\VkXlibSurfaceCreateInfoKHR::class],
            GLFW_PLATFORM_WAYLAND => [\VkWaylandSurfaceCreateInfoKHR::class],
            default => [],
        };
    }

    /** @throws GlfwException When the window has been asked to show a frame. */
    public function lend(string $form): object
    {
        if (is_null($this->window) || ! in_array($form, $this->lends(), true)) {
            throw EngineException::notLent($form, is_null($this->window) ? [] : $this->lends());
        }
        if ($this->shows) {
            throw GlfwException::framesShown();
        }

        return $this->place ??= $this->createInfo();
    }

    public function release(): void
    {
        $this->destroy();
        $this->window = null;
        $this->place = null;
        $this->shows = false;
    }

    /**
     * Runs $make; when it throws, destroys everything of Vulkan's the window has, so nothing is left half built on it.
     *
     * @throws Throwable What $make threw.
     */
    private function orNothing(Closure $make): void
    {
        try {
            $make();
        } catch (Throwable $failed) {
            $this->destroy();

            throw $failed;
        }
    }

    /**
     * Everything the first frame shown needs: the instance, the window's surface, the device and what it records and
     * waits with, and the swapchain for frames of $memory's size and format.
     *
     * @throws GlfwException When any of it cannot be made, or the surface does not offer the frame's format.
     */
    private function begin(PixelMemory $memory): void
    {
        $this->instance = $this->makeInstance();
        self::check('glfwCreateWindowSurface', glfwCreateWindowSurface($this->instance->pointer(), $this->window, 0, $pointer));
        $this->surface = VkSurfaceKHR::fromPointer($pointer);

        $this->pickDevice();
        [, $format, $colorSpace] = $this->uploadFor($memory->format);
        $this->makeDevice();
        $this->copyLayout = $this->copyLayout();

        $pool = new \VkCommandPoolCreateInfo();
        $pool->flags = VK_COMMAND_POOL_CREATE_RESET_COMMAND_BUFFER_BIT;
        $pool->queueFamilyIndex = $this->family;
        self::check('vkCreateCommandPool', vkCreateCommandPool($this->device, $pool, 0, $this->pool));
        $buffers = new \VkCommandBufferAllocateInfo();
        $buffers->commandPool = $this->pool;
        $buffers->level = VK_COMMAND_BUFFER_LEVEL_PRIMARY;
        $buffers->commandBufferCount = 1;
        self::check('vkAllocateCommandBuffers', vkAllocateCommandBuffers($this->device, $buffers, $allocated));
        $this->commands = $allocated[0];
        self::check('vkCreateSemaphore', vkCreateSemaphore($this->device, new \VkSemaphoreCreateInfo(), 0, $this->acquired));
        $fence = new \VkFenceCreateInfo();
        $fence->flags = VK_FENCE_CREATE_SIGNALED_BIT;
        self::check('vkCreateFence', vkCreateFence($this->device, $fence, 0, $this->done));

        $this->make($memory->width, $memory->height, $format, $colorSpace);
    }

    /** Destroys what was made of Vulkan's, in order, however much of it there is. */
    private function destroy(): void
    {
        if (! is_null($this->device)) {
            vkDeviceWaitIdle($this->device);
            $this->unmake();
            if (! is_null($this->pool)) {
                vkDestroyCommandPool($this->device, $this->pool, 0);
            }
            if (! is_null($this->acquired)) {
                vkDestroySemaphore($this->device, $this->acquired, 0);
            }
            if (! is_null($this->done)) {
                vkDestroyFence($this->device, $this->done, 0);
            }
            vkDestroyDevice($this->device, 0);
        }
        if (! is_null($this->surface)) {
            vkDestroySurfaceKHR($this->instance, $this->surface, 0);
        }
        if (! is_null($this->instance)) {
            vkDestroyInstance($this->instance, 0);
        }

        $this->pool = $this->commands = $this->acquired = $this->done = null;
        $this->queue = $this->device = $this->physical = $this->surface = $this->instance = null;
        $this->uploads = [];
        $this->held = null;
    }

    /**
     * What the kind uploads, the format taken best first: premultiplied BGRA as B8G8R8A8_UNORM, then premultiplied RGBA
     * as R8G8B8A8_UNORM, a frame's bytes shown as they are.
     *
     * @return list<array{FormatSpec, int}>
     */
    private static function kindFormats(): array
    {
        return [
            [FormatSpec::bgra8Premultiplied(), VK_FORMAT_B8G8R8A8_UNORM],
            [FormatSpec::rgba8Premultiplied(), VK_FORMAT_R8G8B8A8_UNORM],
        ];
    }

    /**
     * The upload for $format among those the window's surface offers.
     *
     * @return array{FormatSpec, int, int}
     *
     * @throws GlfwException When the surface does not offer it.
     */
    private function uploadFor(FormatSpec $format): array
    {
        return array_find($this->uploads, static fn (array $upload): bool => $upload[0]->equals($format))
            ?? throw GlfwException::formatNotOffered($format, array_column($this->uploads, 0));
    }

    /** The surface create-info of the window's native handles, on the window system GLFW runs on. */
    private function createInfo(): object
    {
        if (glfwGetPlatform() === GLFW_PLATFORM_X11) {
            $info = new \VkXlibSurfaceCreateInfoKHR();
            $info->dpy = glfwGetX11Display();
            $info->window = glfwGetX11Window($this->window);

            return $info;
        }

        $info = new \VkWaylandSurfaceCreateInfoKHR();
        $info->display = glfwGetWaylandDisplay();
        $info->surface = glfwGetWaylandWindow($this->window);

        return $info;
    }

    /**
     * What the surface offers of the kind's formats, in the surface's order: each it lists in the sRGB nonlinear color
     * space.
     *
     * @return list<array{FormatSpec, int, int}>
     */
    private function uploads(VkPhysicalDevice $physical): array
    {
        $formats = array_column(self::kindFormats(), 0, 1);

        self::check('vkGetPhysicalDeviceSurfaceFormatsKHR', vkGetPhysicalDeviceSurfaceFormatsKHR($physical, $this->surface, $count, null));
        self::check('vkGetPhysicalDeviceSurfaceFormatsKHR', vkGetPhysicalDeviceSurfaceFormatsKHR($physical, $this->surface, $count, $listed));

        $uploads = [];
        foreach ($listed as $surfaceFormat) {
            if ($surfaceFormat->colorSpace === VK_COLOR_SPACE_SRGB_NONLINEAR_KHR && isset($formats[$surfaceFormat->format])) {
                $uploads[$surfaceFormat->format] = [$formats[$surfaceFormat->format], $surfaceFormat->format, $surfaceFormat->colorSpace];
            }
        }

        return array_values($uploads);
    }

    /** @throws GlfwException When the instance cannot be made. */
    private function makeInstance(): VkInstance
    {
        $app = new \VkApplicationInfo();
        $app->pApplicationName = 'venusian-glfw';
        $app->apiVersion = VK_API_VERSION_1_4;
        $info = new \VkInstanceCreateInfo();
        $info->pApplicationInfo = $app;

        $extensions = glfwGetRequiredInstanceExtensions();
        if (in_array(VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME, self::instanceExtensions(), true)) {
            $extensions[] = VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME;
            $info->flags |= VK_INSTANCE_CREATE_ENUMERATE_PORTABILITY_BIT_KHR;
        }
        $info->ppEnabledExtensionNames = array_values(array_unique($extensions));
        $info->enabledExtensionCount = count($info->ppEnabledExtensionNames);

        self::check('vkCreateInstance', vkCreateInstance($info, 0, $instance));

        return $instance;
    }

    /**
     * The first Vulkan 1.4 device, CPU devices after every other type, with a queue family that presents to the surface
     * and copies, that reports host image copy, and can make the kind's image in the first format the surface takes.
     *
     * @throws GlfwException When no device can.
     */
    private function pickDevice(): void
    {
        self::check('vkEnumeratePhysicalDevices', vkEnumeratePhysicalDevices($this->instance, $count, null));
        self::check('vkEnumeratePhysicalDevices', vkEnumeratePhysicalDevices($this->instance, $count, $devices));
        usort($devices, static function (VkPhysicalDevice $a, VkPhysicalDevice $b): int {
            vkGetPhysicalDeviceProperties($a, $first);
            vkGetPhysicalDeviceProperties($b, $second);

            return ($first->deviceType === VK_PHYSICAL_DEVICE_TYPE_CPU) <=> ($second->deviceType === VK_PHYSICAL_DEVICE_TYPE_CPU);
        });

        foreach ($devices as $physical) {
            vkGetPhysicalDeviceProperties($physical, $about);
            if ($about->apiVersion < VK_API_VERSION_1_4) {
                continue;
            }
            $family = $this->presentingFamily($physical);
            if (is_null($family) || ! self::hostImageCopy($physical)) {
                continue;
            }
            $uploads = $this->uploads($physical);
            if ($uploads === []) {
                continue;
            }
            $usage = VK_IMAGE_USAGE_HOST_TRANSFER_BIT | VK_IMAGE_USAGE_TRANSFER_SRC_BIT;
            if (vkGetPhysicalDeviceImageFormatProperties($physical, $uploads[0][1], VK_IMAGE_TYPE_2D, VK_IMAGE_TILING_OPTIMAL, $usage, 0, $properties) !== VK_SUCCESS) {
                continue;
            }

            $this->physical = $physical;
            $this->family = $family;
            $this->uploads = $uploads;

            return;
        }

        throw GlfwException::noHostImageCopy();
    }

    /** The first queue family of $physical that presents to the surface and can copy images; null when none does. */
    private function presentingFamily(VkPhysicalDevice $physical): ?int
    {
        vkGetPhysicalDeviceQueueFamilyProperties($physical, $count, null);
        vkGetPhysicalDeviceQueueFamilyProperties($physical, $count, $families);
        foreach ($families as $index => $family) {
            if (($family->queueFlags & (VK_QUEUE_GRAPHICS_BIT | VK_QUEUE_TRANSFER_BIT)) === 0) {
                continue;
            }
            self::check('vkGetPhysicalDeviceSurfaceSupportKHR', vkGetPhysicalDeviceSurfaceSupportKHR($physical, $index, $this->surface, $supported));
            if ($supported) {
                return $index;
            }
        }

        return null;
    }

    /** @throws GlfwException When the device cannot be made. */
    private function makeDevice(): void
    {
        $queue = new \VkDeviceQueueCreateInfo();
        $queue->queueFamilyIndex = $this->family;
        $queue->queueCount = 1;
        $queue->pQueuePriorities = [1.0];

        $hostCopy = new \VkPhysicalDeviceHostImageCopyFeatures();
        $hostCopy->hostImageCopy = true;

        $extensions = [VK_KHR_SWAPCHAIN_EXTENSION_NAME];
        if (in_array(VK_KHR_PORTABILITY_SUBSET_EXTENSION_NAME, self::deviceExtensions($this->physical), true)) {
            $extensions[] = VK_KHR_PORTABILITY_SUBSET_EXTENSION_NAME;
        }

        $info = new \VkDeviceCreateInfo();
        $info->pNext = $hostCopy;
        $info->queueCreateInfoCount = 1;
        $info->pQueueCreateInfos = [$queue];
        $info->ppEnabledExtensionNames = $extensions;
        $info->enabledExtensionCount = count($extensions);

        self::check('vkCreateDevice', vkCreateDevice($this->physical, $info, 0, $this->device));
        vkGetDeviceQueue($this->device, $this->family, 0, $this->queue);
    }

    /**
     * The layout the device copies host memory into an image in: the first of TRANSFER_DST_OPTIMAL and GENERAL it lists.
     *
     * @throws GlfwException When it lists neither.
     */
    private function copyLayout(): int
    {
        $copies = new \VkPhysicalDeviceHostImageCopyProperties();
        $properties = new \VkPhysicalDeviceProperties2();
        $properties->pNext = $copies;
        // The first call writes each list's count, the second the lists themselves.
        vkGetPhysicalDeviceProperties2($this->physical, $properties);
        vkGetPhysicalDeviceProperties2($this->physical, $properties);

        foreach ($copies->pCopyDstLayouts as $layout) {
            if (in_array($layout, [VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, VK_IMAGE_LAYOUT_GENERAL], true)) {
                return $layout;
            }
        }

        throw GlfwException::noCopyLayout($copies->pCopyDstLayouts);
    }

    /**
     * The swapchain and the kind's image for frames of $width by $height in $format, made again over what was there.
     *
     * @throws GlfwException When either cannot be made.
     */
    private function make(int $width, int $height, int $format, int $colorSpace): void
    {
        self::check('vkDeviceWaitIdle', vkDeviceWaitIdle($this->device));
        $old = $this->swapchain;
        $this->unmakeImage();
        foreach ($this->copied as $semaphore) {
            vkDestroySemaphore($this->device, $semaphore, 0);
        }
        $this->copied = [];

        self::check('vkGetPhysicalDeviceSurfaceCapabilitiesKHR', vkGetPhysicalDeviceSurfaceCapabilitiesKHR($this->physical, $this->surface, $capabilities));
        $extent = $capabilities->currentExtent->width === 0xFFFFFFFF
            ? [$width, $height]
            : [$capabilities->currentExtent->width, $capabilities->currentExtent->height];

        $count = $capabilities->minImageCount + 1;
        if ($capabilities->maxImageCount > 0) {
            $count = min($count, $capabilities->maxImageCount);
        }

        $info = new \VkSwapchainCreateInfoKHR();
        $info->surface = $this->surface;
        $info->minImageCount = $count;
        $info->imageFormat = $format;
        $info->imageColorSpace = $colorSpace;
        $info->imageExtent = new \VkExtent2D();
        $info->imageExtent->width = $extent[0];
        $info->imageExtent->height = $extent[1];
        $info->imageArrayLayers = 1;
        $info->imageUsage = VK_IMAGE_USAGE_TRANSFER_DST_BIT;
        $info->imageSharingMode = VK_SHARING_MODE_EXCLUSIVE;
        $info->preTransform = $capabilities->currentTransform;
        $info->compositeAlpha = ($capabilities->supportedCompositeAlpha & VK_COMPOSITE_ALPHA_OPAQUE_BIT_KHR) !== 0
            ? VK_COMPOSITE_ALPHA_OPAQUE_BIT_KHR
            : $capabilities->supportedCompositeAlpha & -$capabilities->supportedCompositeAlpha;
        $info->presentMode = VK_PRESENT_MODE_FIFO_KHR;
        $info->clipped = true;
        $info->oldSwapchain = $old;
        self::check('vkCreateSwapchainKHR', vkCreateSwapchainKHR($this->device, $info, 0, $swapchain));
        if (! is_null($old)) {
            vkDestroySwapchainKHR($this->device, $old, 0);
        }
        $this->swapchain = $swapchain;
        $this->extent = $extent;

        self::check('vkGetSwapchainImagesKHR', vkGetSwapchainImagesKHR($this->device, $swapchain, $images, null));
        self::check('vkGetSwapchainImagesKHR', vkGetSwapchainImagesKHR($this->device, $swapchain, $images, $this->swapchainImages));
        foreach ($this->swapchainImages as $unused) {
            self::check('vkCreateSemaphore', vkCreateSemaphore($this->device, new \VkSemaphoreCreateInfo(), 0, $semaphore));
            $this->copied[] = $semaphore;
        }

        $this->makeImage($width, $height, $format);
        $this->made = [$width, $height, $format];
        $this->stale = false;
    }

    /** @throws GlfwException When the image or its memory cannot be made. */
    private function makeImage(int $width, int $height, int $format): void
    {
        $info = new \VkImageCreateInfo();
        $info->imageType = VK_IMAGE_TYPE_2D;
        $info->format = $format;
        $info->extent = new \VkExtent3D();
        $info->extent->width = $width;
        $info->extent->height = $height;
        $info->extent->depth = 1;
        $info->mipLevels = 1;
        $info->arrayLayers = 1;
        $info->samples = VK_SAMPLE_COUNT_1_BIT;
        $info->tiling = VK_IMAGE_TILING_OPTIMAL;
        $info->usage = VK_IMAGE_USAGE_HOST_TRANSFER_BIT | VK_IMAGE_USAGE_TRANSFER_SRC_BIT;
        $info->sharingMode = VK_SHARING_MODE_EXCLUSIVE;
        $info->initialLayout = VK_IMAGE_LAYOUT_UNDEFINED;
        self::check('vkCreateImage', vkCreateImage($this->device, $info, 0, $this->image));

        vkGetImageMemoryRequirements($this->device, $this->image, $requirements);
        $allocate = new \VkMemoryAllocateInfo();
        $allocate->allocationSize = $requirements->size;
        $allocate->memoryTypeIndex = $this->memoryType($requirements->memoryTypeBits);
        self::check('vkAllocateMemory', vkAllocateMemory($this->device, $allocate, 0, $this->memory));
        self::check('vkBindImageMemory', vkBindImageMemory($this->device, $this->image, $this->memory, 0));

        $transition = new \VkHostImageLayoutTransitionInfo();
        $transition->image = $this->image;
        $transition->oldLayout = VK_IMAGE_LAYOUT_UNDEFINED;
        $transition->newLayout = $this->copyLayout;
        $transition->subresourceRange = self::range();
        self::check('vkTransitionImageLayout', vkTransitionImageLayout($this->device, 1, [$transition]));
    }

    /**
     * The first memory type the image may live in, device-local first.
     *
     * @throws GlfwException When the device has none of the types the image allows.
     */
    private function memoryType(int $allowed): int
    {
        vkGetPhysicalDeviceMemoryProperties($this->physical, $properties);
        $fallback = null;
        foreach ($properties->memoryTypes as $index => $type) {
            if (($allowed & (1 << $index)) === 0) {
                continue;
            }
            if (($type->propertyFlags & VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT) !== 0) {
                return $index;
            }
            $fallback ??= $index;
        }

        return $fallback ?? throw GlfwException::noMemoryType($allowed);
    }

    /**
     * Each rect of $memory into the kind's image, from the frame's address: one region a rect, read rows the stride apart.
     *
     * @param list<array{int, int, int, int}> $rects
     *
     * @throws GlfwException When the copy fails.
     */
    private function copyIn(PixelMemory $memory, array $rects): void
    {
        $regions = [];
        foreach ($rects as [$x, $y, $width, $height]) {
            $region = new \VkMemoryToImageCopy();
            $region->pHostPointer = $memory->address + $y * $memory->stride + $memory->format->rowBytes($x);
            $region->memoryRowLength = intdiv($memory->stride, 4);
            $region->imageSubresource = self::layers();
            $region->imageOffset = new \VkOffset3D();
            $region->imageOffset->x = $x;
            $region->imageOffset->y = $y;
            $region->imageExtent = new \VkExtent3D();
            $region->imageExtent->width = $width;
            $region->imageExtent->height = $height;
            $region->imageExtent->depth = 1;
            $regions[] = $region;
        }

        $info = new \VkCopyMemoryToImageInfo();
        $info->dstImage = $this->image;
        $info->dstImageLayout = $this->copyLayout;
        $info->regionCount = count($regions);
        $info->pRegions = $regions;
        self::check('vkCopyMemoryToImage', vkCopyMemoryToImage($this->device, $info));
    }

    /**
     * The index of the next swapchain image; null when Vulkan says the swapchain is out of date.
     *
     * @throws GlfwException When acquiring answers anything else but success.
     */
    private function acquire(): ?int
    {
        $result = vkAcquireNextImageKHR($this->device, $this->swapchain, PHP_INT_MAX, $this->acquired, null, $index);
        if ($result === VK_ERROR_OUT_OF_DATE_KHR) {
            return null;
        }
        if ($result === VK_SUBOPTIMAL_KHR) {
            $this->stale = true;

            return $index;
        }
        self::check('vkAcquireNextImageKHR', $result);

        return $index;
    }

    /**
     * The command buffer that copies the kind's image to swapchain image $index and leaves it ready to present.
     *
     * @throws GlfwException When recording fails.
     */
    private function record(int $index): void
    {
        $target = $this->swapchainImages[$index];
        $source = $this->copyLayout === VK_IMAGE_LAYOUT_GENERAL ? VK_IMAGE_LAYOUT_GENERAL : VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL;

        self::check('vkResetCommandBuffer', vkResetCommandBuffer($this->commands, 0));
        $begin = new \VkCommandBufferBeginInfo();
        $begin->flags = VK_COMMAND_BUFFER_USAGE_ONE_TIME_SUBMIT_BIT;
        self::check('vkBeginCommandBuffer', vkBeginCommandBuffer($this->commands, $begin));

        $before = [self::barrier($target, VK_IMAGE_LAYOUT_UNDEFINED, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 0, VK_ACCESS_TRANSFER_WRITE_BIT)];
        if ($source !== $this->copyLayout) {
            $before[] = self::barrier($this->image, $this->copyLayout, $source, 0, VK_ACCESS_TRANSFER_READ_BIT);
        }
        vkCmdPipelineBarrier($this->commands, VK_PIPELINE_STAGE_TOP_OF_PIPE_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT, 0, 0, [], 0, [], count($before), $before);

        $copy = new \VkImageCopy();
        $copy->srcSubresource = self::layers();
        $copy->srcOffset = new \VkOffset3D();
        $copy->dstSubresource = self::layers();
        $copy->dstOffset = new \VkOffset3D();
        $copy->extent = new \VkExtent3D();
        $copy->extent->width = min($this->made[0], $this->extent[0]);
        $copy->extent->height = min($this->made[1], $this->extent[1]);
        $copy->extent->depth = 1;
        vkCmdCopyImage($this->commands, $this->image, $source, $target, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 1, [$copy]);

        $after = [self::barrier($target, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, VK_IMAGE_LAYOUT_PRESENT_SRC_KHR, VK_ACCESS_TRANSFER_WRITE_BIT, 0)];
        if ($source !== $this->copyLayout) {
            $after[] = self::barrier($this->image, $source, $this->copyLayout, VK_ACCESS_TRANSFER_READ_BIT, 0);
        }
        vkCmdPipelineBarrier($this->commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_BOTTOM_OF_PIPE_BIT, 0, 0, [], 0, [], count($after), $after);

        self::check('vkEndCommandBuffer', vkEndCommandBuffer($this->commands));
    }

    /** Destroys the swapchain, its semaphores and the kind's image. */
    private function unmake(): void
    {
        $this->unmakeImage();
        foreach ($this->copied as $semaphore) {
            vkDestroySemaphore($this->device, $semaphore, 0);
        }
        if (! is_null($this->swapchain)) {
            vkDestroySwapchainKHR($this->device, $this->swapchain, 0);
        }
        $this->copied = [];
        $this->swapchainImages = [];
        $this->swapchain = null;
        $this->made = null;
    }

    private function unmakeImage(): void
    {
        if (! is_null($this->image)) {
            vkDestroyImage($this->device, $this->image, 0);
        }
        if (! is_null($this->memory)) {
            vkFreeMemory($this->device, $this->memory, 0);
        }
        $this->image = null;
        $this->memory = null;
    }

    private static function barrier(VkImage $image, int $from, int $to, int $srcAccess, int $dstAccess): \VkImageMemoryBarrier
    {
        $barrier = new \VkImageMemoryBarrier();
        $barrier->srcAccessMask = $srcAccess;
        $barrier->dstAccessMask = $dstAccess;
        $barrier->oldLayout = $from;
        $barrier->newLayout = $to;
        $barrier->srcQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->dstQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->image = $image;
        $barrier->subresourceRange = self::range();

        return $barrier;
    }

    private static function layers(): \VkImageSubresourceLayers
    {
        $layers = new \VkImageSubresourceLayers();
        $layers->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $layers->layerCount = 1;

        return $layers;
    }

    private static function range(): \VkImageSubresourceRange
    {
        $range = new \VkImageSubresourceRange();
        $range->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $range->levelCount = 1;
        $range->layerCount = 1;

        return $range;
    }

    private static function hostImageCopy(VkPhysicalDevice $physical): bool
    {
        $offered = new \VkPhysicalDeviceHostImageCopyFeatures();
        $features = new \VkPhysicalDeviceFeatures2();
        $features->pNext = $offered;
        vkGetPhysicalDeviceFeatures2($physical, $features);

        return $offered->hostImageCopy;
    }

    /** @return list<string> */
    private static function instanceExtensions(): array
    {
        vkEnumerateInstanceExtensionProperties(null, $count, null);
        vkEnumerateInstanceExtensionProperties(null, $count, $listed);

        return array_map(static fn (\VkExtensionProperties $extension): string => $extension->extensionName, $listed);
    }

    /** @return list<string> */
    private static function deviceExtensions(VkPhysicalDevice $physical): array
    {
        vkEnumerateDeviceExtensionProperties($physical, null, $count, null);
        vkEnumerateDeviceExtensionProperties($physical, null, $count, $listed);

        return array_map(static fn (\VkExtensionProperties $extension): string => $extension->extensionName, $listed);
    }

    /** @throws GlfwException When $result is not success. */
    private static function check(string $call, int $result): void
    {
        if ($result !== VK_SUCCESS) {
            throw GlfwException::vulkanFailed($call, $result);
        }
    }
}
