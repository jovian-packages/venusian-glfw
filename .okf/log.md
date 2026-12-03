# Log

## 2026-12-03

* **Fix**: a hidden `opengl` window takes a frame into its texture and neither copies it to the window nor swaps; `show()` copies and swaps the texture held once, the same rule as the `vulkan` kind. [Stager](architecture/stager.md#while-the-window-is-hidden). Run by the [runbook](runbooks/testing.md): `tests/GlfwStagerTest.php` on macOS, 15 passed, 4 Linux cases skipped; on a Raspberry Pi under Wayland, 19 passed.
* **Fix**: a hidden `vulkan` window hands nothing to its swapchain: frames are copied into the kind's image while `GLFW_VISIBLE` is false, and the window's `show()` presents the image held once (`GlfwSurface::windowShown()`). Before, a second frame on a hidden window on a Raspberry Pi, on Mesa's software driver under Wayland, waited without end in `vkQueuePresentKHR`. [Stager](architecture/stager.md#while-the-window-is-hidden). Run by the [runbook](runbooks/testing.md): `tests/GlfwStagerTest.php` on macOS, 14 passed, 4 Linux cases skipped; on a Raspberry Pi under Wayland, 18 passed.
* **Probe**: the Linux `vulkan` route, once by hand on a Raspberry Pi with `jovian/venusian-vulkan`: `Gpu::target()` of the lent create-info answers a `VulkanSwapTarget` in BGRA8 on its V3D device, the same one when asked again, under Wayland (`VkWaylandSurfaceCreateInfoKHR`) and under X11 through XWayland (`VkXlibSurfaceCreateInfoKHR`).
* **Change**: the `vulkan` kind makes nothing of Vulkan's own until the first frame shown, so a window that only lends needs no device with host image copy; `formats()` is premultiplied BGRA then RGBA without a device; a frame in a format the surface does not offer is refused (`formatNotOffered()`); a window asked to show a frame lends no more from that moment; a failed making destroys what it made. [Stager](architecture/stager.md). Run by the [runbook](runbooks/testing.md): `tests/GlfwStagerTest.php` on macOS, 13 passed, 4 Linux cases skipped.

* **Build**: the places a GLFW window lends, through topside's lending staged window: the `opengl` kind its context, made current at each lend (`CGLContextObj` on macOS, `EGLContext` on Linux); on Linux the `vulkan` kind the X11 or Wayland surface create-info of GLFW's native handles, its swapchain now made at the first frame shown, a window that lent its place showing none and one that showed a frame lending none, each refused by name. [Stager](architecture/stager.md). Run by the [runbook](runbooks/testing.md): `tests/GlfwStagerTest.php` on macOS, 11 passed, 3 Linux cases skipped. Probed once by hand with `jovian/venusian-opengl`: `Gpu::target()` of the lent context answers an `OpenGLSwapTarget` in RGBA8, on macOS and under Wayland on a Raspberry Pi.

## 2026-12-02

* **Build**: the `vulkan` kind: every kind's static `beforeGlfwStarts()` runs as GLFW starts, and the vulkan kind's hands `glfwInitVulkanLoader()` ext-vulkan's loader; its library check moves to `hint()`; a Vulkan 1.4 device with host image copy, the changed rects copied from the frame's address into an image of its own with `vkCopyMemoryToImage()`, copied whole to the swapchain image, presented FIFO; the 'currently unsupported' refusal for vulkan removed. [Stager](architecture/stager.md). Run by the [runbook](runbooks/testing.md): `tests/GlfwStagerTest.php`, 9 passed on Homebrew PHP 8.4 ZTS with ext-vulkan fc6519a.
* **Fix**: a close the library asks for no longer destroys the window from inside GLFW's close callback, which GLFW forbids: GLFW's close flag is read after `glfwPollEvents()` returns, and the stager closes each window it is set on; the stager keeps its open windows. `GlfwSurfaceManager`'s default is `glfw.surface` alone. The resize case pumps until the window system answers, as X11 does later. [Stager](architecture/stager.md). Run by the [runbook](runbooks/testing.md): `tests/GlfwStagerTest.php`, 9 passed on Homebrew PHP 8.4 ZTS.
* **Build**: the `glfw` stager on topside's staged-window contracts: the provider registers `glfw` with `Windows::extend()`; `GlfwStager`, `GlfwWindow`, `GlfwSurfaceManager`, the `GlfwSurface` contract, `GlfwException`; the `opengl` kind (OpenGL 3.2 core on macOS, OpenGL ES 3.0 through EGL elsewhere; changed rects from the frame's address into a texture, copied to the window turned over, no shader); the `vulkan` kind's two checks; `native` refused. `require` gains `venusian-surface/contracts`, `engines`, `nuts-and-bolts` and `windows`; `require-dev` loses `jovian/venusian-vulkan` and gains `venusian/topside`. [Stager](architecture/stager.md). Run by the [runbook](runbooks/testing.md) on Homebrew PHP 8.4 ZTS: `tests/GlfwStagerTest.php`, 8 passed.
* **Rebuilt from a scaffold**: the earlier stager and its tests moved to `deprecated/` and `deprecated-tests/`. `composer.json` requires ext-glfw ^0.11.1 and `venusian-voyager/nuts-and-bolts`; ext-opengl and the `venusian-surface` bridge, drawing, windows and human-input splits left `require`; `suggest` names ext-opengl (the `opengl` kind of surface) and ext-vulkan (the `vulkan` kind). `config/glfw.php` holds `'surface' => env('GLFW_SURFACE', 'opengl')`, merged by the provider. [Stager](architecture/stager.md), [testing](runbooks/testing.md).

## 2026-11-11

* **Fix**: the CPU present (a Velvet frame) threw `glGenTextures() expects exactly 2 arguments`: its four gen/delete calls still had ext-opengl's pre-1:1 shape. `composer.json` now requires `venusian-surface/human-input` (`EditKeys`). [Stager](architecture/stager.md). Suite: 40 passed, 2 skipped (9 failed before).

## 2026-10-28

* **Version**: 0.11.0 with the Venusian 0.11 ecosystem: `dev-main` → `0.11.x-dev`, its extensions, `venusian-surface/*`, `venusian-voyager/*` and the jovian siblings at `^0.11.0`, PHP `~8.4.27||^8.5.12`, homepage `0.11.x`. No API change. 17 passed, 2 skipped, 2 failed on Homebrew PHP 8.4 NTS and ZTS; 19 passed, 2 skipped on the Pi (8.4 ZTS).
* **Open — Metal layer on macOS**: `GlfwStagedWindow` (`src/Windows/GlfwStagedWindow.php:681`) builds its Metal view with `NSView::initWithFrame(new NSRect())`, and ext-appkit's `NSRect::__construct()` takes exactly four arguments, so lending a Metal layer throws `ArgumentCountError` (`StagedWindowTest` "lends a Metal layer"). Independent of the version change.

## 2026-10-08

* Staged windows phase 6: show-pass presents, vsync, frames in flight, HDR, hidden windows, see [architecture](architecture/stager.md).

## 2026-10-08

* venusian-glfw 0.10.0: the `glfw` stager. [stager](architecture/stager.md), [testing](runbooks/testing.md). Suite 15 passed on the Mac (php84, zhp; Vulkan skipped, GLFW finds no loader there), 14 on Pi Wayland, 15 on Pi X11.
