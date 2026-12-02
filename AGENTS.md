# AGENTS.md

1. Bindings are ext-glfw's, 1:1, and the suggested ext-opengl's and ext-vulkan's for the kind of surface that uses them. This package holds the stager, never native calls of its own.
2. A kind of surface checks for its own extension with `extension_loaded()` and then for its library, and throws for each with its own message. `require` holds ext-glfw only; ext-opengl and ext-vulkan stay in `suggest`.
3. Tests check what GLFW's own calls read back. Nothing depends on the machine's screens, and no window suite is run.
4. No engine code here: a window shows a frame an engine made, it never draws one.
5. Publish prep is part of done: README examples run, `.okf` validated.
