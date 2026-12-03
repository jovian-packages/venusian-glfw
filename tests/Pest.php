<?php

declare(strict_types=1);

use Voyager\Config\Repository;
use Surface\Engines\PixelMemory;
use Surface\Engines\FrameResponse;
use Surface\Contracts\Engines\Frame;
use Surface\Contracts\Engines\FrameOutcome;
use Voyager\Core\RenderedInstance;
use Surface\Core\Providers\TopsideServiceProvider;
use Jovian\Toolkits\Glfw\Providers\VenusianGlfwServiceProvider;

if (! extension_loaded('glfw')) {
    throw new RuntimeException('venusian-glfw tests need ext-glfw loaded.');
}

/*
| Every test gets a fresh framework core with topside and this package registered, with 'glfw' named as the stager.
| A window a test opens is hidden: nobody sees it.
*/
pest()->beforeEach(function (): void {
    $this->app = glfwApp();
})->in(__DIR__);

/**
 * A booted framework core with topside's providers and this package's, over $config.
 */
function glfwApp(array $config = []): RenderedInstance
{
    $app = new RenderedInstance(sys_get_temp_dir());
    $app->registerInstance('config', new Repository(array_replace_recursive([
        'app' => ['name' => 'venusian-glfw-tests'],
        'windows' => ['default' => 'glfw'],
    ], $config)));
    $app->register(TopsideServiceProvider::class);
    $app->register(VenusianGlfwServiceProvider::class);
    $app->boot();

    return $app;
}

/** A drawn response, whole frame changed, whose frame gives $memory. */
function drawnResponse(PixelMemory $memory): FrameResponse
{
    $frame = new class($memory) implements Frame {
        public function __construct(private readonly PixelMemory $memory) {}

        public function size(): array
        {
            return [$this->memory->width, $this->memory->height];
        }

        public function scale(): float
        {
            return 1.0;
        }

        public function gives(): array
        {
            return [PixelMemory::class];
        }

        public function give(string $form): object
        {
            return $this->memory;
        }

        public function release(): void {}
    };

    return new FrameResponse($frame, FrameOutcome::DRAWN, [[0, 0, $memory->width, $memory->height]], []);
}

/**
 * $bytes of memory a frame can be read from, at ->address: host-visible Vulkan memory of a device of its own, mapped,
 * and freed with the object. It is ext-vulkan's, the vulkan kind's own extension.
 */
function mappedMemory(int $bytes): object
{
    return new class($bytes) {
        public readonly int $address;

        private VkInstance $instance;

        private VkDevice $device;

        private VkDeviceMemory $memory;

        public function __construct(int $bytes)
        {
            $app = new VkApplicationInfo();
            $app->apiVersion = VK_API_VERSION_1_1;
            $info = new VkInstanceCreateInfo();
            $info->pApplicationInfo = $app;
            // A loader that lists portability enumeration gives a portability driver only when it is asked for.
            vkEnumerateInstanceExtensionProperties(null, $listed, null);
            vkEnumerateInstanceExtensionProperties(null, $listed, $extensions);
            if (in_array(VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME, array_map(static fn (VkExtensionProperties $extension): string => $extension->extensionName, $extensions), true)) {
                $info->ppEnabledExtensionNames = [VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME];
                $info->enabledExtensionCount = 1;
                $info->flags = VK_INSTANCE_CREATE_ENUMERATE_PORTABILITY_BIT_KHR;
            }
            vulkanDone(vkCreateInstance($info, 0, $instance));
            $this->instance = $instance;

            vkEnumeratePhysicalDevices($instance, $count, null);
            vkEnumeratePhysicalDevices($instance, $count, $devices);
            $queue = new VkDeviceQueueCreateInfo();
            $queue->queueFamilyIndex = 0;
            $queue->queueCount = 1;
            $queue->pQueuePriorities = [1.0];
            $make = new VkDeviceCreateInfo();
            $make->queueCreateInfoCount = 1;
            $make->pQueueCreateInfos = [$queue];
            vulkanDone(vkCreateDevice($devices[0], $make, 0, $device));
            $this->device = $device;

            vkGetPhysicalDeviceMemoryProperties($devices[0], $properties);
            $wanted = VK_MEMORY_PROPERTY_HOST_VISIBLE_BIT | VK_MEMORY_PROPERTY_HOST_COHERENT_BIT;
            $type = array_find_key($properties->memoryTypes, static fn (object $type): bool => ($type->propertyFlags & $wanted) === $wanted);
            $allocate = new VkMemoryAllocateInfo();
            $allocate->allocationSize = $bytes;
            $allocate->memoryTypeIndex = $type;
            vulkanDone(vkAllocateMemory($device, $allocate, 0, $memory));
            $this->memory = $memory;

            vulkanDone(vkMapMemory($device, $memory, 0, $bytes, 0, $address));
            $this->address = $address;
        }

        public function __destruct()
        {
            vkUnmapMemory($this->device, $this->memory);
            vkFreeMemory($this->device, $this->memory, 0);
            vkDestroyDevice($this->device, 0);
            vkDestroyInstance($this->instance, 0);
        }
    };
}

/**
 * The address of $bytes of memory a frame can be read from, in the OpenGL context current now: a buffer of that context,
 * mapped, which goes with it. It is ext-opengl's, the opengl kind's own extension.
 */
function glMappedMemory(int $bytes): int
{
    glGenBuffers(1, $made);
    glBindBuffer(GL_ARRAY_BUFFER, $made[0]);
    glBufferData(GL_ARRAY_BUFFER, $bytes, null, GL_STATIC_DRAW);
    $address = glMapBufferRange(GL_ARRAY_BUFFER, 0, $bytes, GL_MAP_READ_BIT | GL_MAP_WRITE_BIT);
    glBindBuffer(GL_ARRAY_BUFFER, 0);
    if ($address === 0) {
        throw new RuntimeException('OpenGL mapped no buffer while a test made memory: error '.glGetError().'.');
    }

    return $address;
}

/** Fails the test that asked for memory when a Vulkan call did not succeed. */
function vulkanDone(int $result): void
{
    if ($result !== VK_SUCCESS) {
        throw new RuntimeException("Vulkan answered {$result} while a test made memory.");
    }
}
