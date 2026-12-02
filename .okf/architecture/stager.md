---
type: Module
title: Stager
description: The 'glfw' stager on topside's staged-window contracts - GlfwStager, GlfwWindow, the package's surface manager and GlfwSurface contract, the opengl and vulkan kinds and how each shows a frame, native's refusal, the provider and config/glfw.php.
resource: src/GlfwStager.php
tags: [glfw, staged-windows]
status: draft
generated: { by: claude-sonnet/5.5, at: 2026-12-02T21:31:33Z }
sources:
  - id: provider
    resource: src/Providers/VenusianGlfwServiceProvider.php
    title: VenusianGlfwServiceProvider
  - id: config
    resource: config/glfw.php
    title: config/glfw.php
  - id: stager
    resource: src/GlfwStager.php
    title: GlfwStager
  - id: window
    resource: src/GlfwWindow.php
    title: GlfwWindow
  - id: surfaces
    resource: src/Surfaces/
    title: GlfwSurfaceManager and OpenGLSurface
  - id: contract
    resource: src/Contracts/GlfwSurface.php
    title: GlfwSurface
  - id: exception
    resource: src/GlfwException.php
    title: GlfwException
---

# What is there

The package is the `glfw` stager for topside's staged windows (`Surface\Contracts\Windows`).

| Piece | What it is |
|---|---|
| `VenusianGlfwServiceProvider` | registers `GlfwSurfaceManager` as `glfw.surfaces`; merges `config/glfw.php` as `glfw` and publishes it under `glfw-config`; registers `glfw` with `Windows::extend()`[^provider] |
| `GlfwStager` | starts GLFW once, at the first window, after every kind's `beforeGlfwStarts()`; `open()` asks the surface manager for the kind `glfw.surface` names, sets GLFW's default hints and a hidden window, lets the kind set its own hints, calls `glfwCreateWindow()` and hands the window to the kind; `pump()` is `glfwPollEvents()`, then the closing of each open window whose GLFW close flag is set[^stager] |
| `GlfwWindow` | extends topside's `StagedWindow`: pixel size from `glfwGetFramebufferSize()`, scale from `glfwGetWindowContentScale()`, its formats and the showing of a frame its kind's; the framebuffer-size and content-scale callbacks call `sizeChanged()`; `native()` is its GLFW window while it is open[^window] |
| `GlfwSurfaceManager` | the package's own manager, a new surface for each window: `opengl`, `vulkan` and `native`; its default is `glfw.surface`, whose own default, `opengl`, is in `config/glfw.php` only[^surfaces] |
| `GlfwSurface` | the contract of a kind: the static `beforeGlfwStarts()`, what the kind needs of GLFW before `glfwInit()`, called on every kind as GLFW starts, whatever kind the first window has; `hint()` before the window, `attach()` after, `formats()`, `show(PixelMemory, array $rects)`, `release()`[^contract] |

A window opens hidden; the application shows it with `show()`, the same on every stager. `close()` lets go of the kind, destroys the window and calls `closed()`, which posts topside's `WindowClosed`; a second `close()` does nothing. A close the library asks for (the close button, Quit on macOS) sets GLFW's close flag before GLFW's close callback would run, and `glfwSetWindowShouldClose()` sets the same flag; the window is closed in the stager's next `pump()`, after `glfwPollEvents()` returns, because GLFW says `glfwDestroyWindow()` must not be called from a callback.

# The kinds

| Kind | Checks, each with its own message | What it does |
|---|---|---|
| `opengl` | `extension_loaded('opengl')`; then window creation, where `glfwGetError()` answering `GLFW_API_UNAVAILABLE` or `GLFW_VERSION_UNAVAILABLE` means the library is missing | shows a frame, below |
| `vulkan` | `extension_loaded('vulkan')`; then, at `hint()`, `glfwVulkanSupported()` | shows a frame, below |
| `native` | none | always refused as currently unsupported |

# The opengl kind

The context is GLFW's own: OpenGL 3.2 core and forward compatible on macOS, OpenGL ES 3.0 through EGL elsewhere.[^surfaces] What the context uploads is said in one place, `uploads()`, read once the context is current at `attach()`:

| Context | Formats, best first | Texture |
|---|---|---|
| macOS | premultiplied BGRA (`GL_BGRA`), then premultiplied RGBA | `GL_RGBA8` for both |
| OpenGL ES | premultiplied BGRA when `GL_BGRA_EXT` is defined and `glfwExtensionSupported('GL_EXT_texture_format_BGRA8888')`, then premultiplied RGBA always | `GL_BGRA_EXT` for BGRA, `GL_RGBA8` for RGBA |

Showing a frame, with no shader: the context is made current; the texture is made for the frame's size and format, and made again for another size or format, when the whole frame is uploaded; each changed rect goes from the frame's address into the texture with one `glTexSubImage2D()`, the row length set with `glPixelStorei(GL_UNPACK_ROW_LENGTH)`; the texture, attached to a framebuffer, is copied to the window with `glBlitFramebuffer()`, turned over so the frame's top row is the window's; then `glfwSwapBuffers()`. A framebuffer that is not complete when the texture is attached throws with its status. No pixel becomes a PHP value.

# The vulkan kind

Before GLFW starts, the kind hands `glfwInitVulkanLoader()` ext-vulkan's own `vkGetInstanceProcAddr`, when ext-vulkan is loaded: GLFW finds a loader only by its standard name, and on macOS the loader ext-vulkan links is not on that path.[^surfaces] A machine with no Vulkan loader gets the library refusal.

The window has no client API. The kind makes a Vulkan 1.4 instance with GLFW's required extensions (and portability enumeration where the loader lists it), the surface from `glfwCreateWindowSurface()`, and a device: the first Vulkan 1.4 device Vulkan lists, CPU devices after every other type, with a queue family that presents to the surface and copies, that reports host image copy, and can make the kind's image. What the surface takes is said in one place, `uploads()`: each 8-bit UNORM format it lists in the sRGB nonlinear color space, in its order; `B8G8R8A8_UNORM` is premultiplied BGRA and `R8G8B8A8_UNORM` premultiplied RGBA, the frame's bytes shown as they are.

Showing a frame, with no shader and no pipeline: the changed rects go from the frame's address into an image of the kind's own (`HOST_TRANSFER | TRANSFER_SRC`, the swapchain's format) with one `vkCopyMemoryToImage()`, a region for each rect, its row length from the stride, in the first of `TRANSFER_DST_OPTIMAL` and `GENERAL` the device lists in `VkPhysicalDeviceHostImageCopyProperties`; one command buffer copies the whole image to the acquired swapchain image with `vkCmdCopyImage()`; the swapchain image is presented, FIFO, with the surface's minimum image count plus one, held to its maximum. Vulkan's first row is the top, as the frame's is. The swapchain and the image are made again for a frame of another size or format, and after Vulkan answers `VK_ERROR_OUT_OF_DATE_KHR` or `VK_SUBOPTIMAL_KHR`. `release()` waits for the device and destroys the image and its memory, the swapchain, the command pool and the sync objects, the device, the surface and the instance.

# Refusals

| Refusal | When |
|---|---|
| `GlfwException::initFailed()` | `glfwInit()` fails |
| `GlfwException::extensionMissing()` | the kind's extension is not loaded |
| `GlfwException::libraryMissing()` | GLFW says the client API or its version is unavailable |
| `GlfwException::vulkanUnsupported()` | `glfwVulkanSupported()` is false |
| `GlfwException::noHostImageCopy()` | no Vulkan 1.4 device that presents to the window has host image copy |
| `GlfwException::noCopyLayout()` | the device copies host memory into an image in neither `TRANSFER_DST_OPTIMAL` nor `GENERAL` |
| `GlfwException::noMemoryType()` | the device has none of the memory types the image allows |
| `GlfwException::vulkanFailed()` | any other Vulkan call answers something other than success, with the call and its result |
| `GlfwException::unsupported()` | `native` |
| `GlfwException::openFailed()` | `glfwCreateWindow()` fails for another reason |
| `GlfwException::framebufferIncomplete()` | the texture cannot be read through a framebuffer |
| `GlfwException::strideNotWhole()` | a frame's rows are not a whole number of 4-byte pixels apart |

`GlfwException` extends topside's `WindowException`, so an application catches both alike.[^exception]

# Earlier code

`deprecated/` and `deprecated-tests/` hold the earlier stager and its tests. Neither is autoloaded or run.

[^provider]: src/Providers/VenusianGlfwServiceProvider.php
[^stager]: src/GlfwStager.php
[^window]: src/GlfwWindow.php
[^surfaces]: src/Surfaces/
[^contract]: src/Contracts/GlfwSurface.php
[^exception]: src/GlfwException.php
