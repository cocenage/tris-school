# Academy brand

The transparent SVG at public/images/brand/tris-academy-mark.svg is a hand-traced vector from the supplied release GIF (three pairs of ribbons, four panes). No background or text is baked into the mark. The Android vector uses the same path data and gold gradients. Adaptive background is an independent light color resource; the system applies the launcher mask. Legacy Android uses a light rounded tile. Both DEV and preview builders install these resources after Capacitor sync; no old local mipmap copies. To change the logo update both the SVG and its two Android vector copies consistently. Actual Android rendering and launcher mask need device verification.

The three ribbon pairs use exactly the same two paths and gradient definitions, rotated by 0, 120 and 240 degrees about (284,333). The four center panes remain upright. The whole mark is scaled and translated to center its rotational origin in the 560-unit viewport. Do not redraw individual arms independently.

## Seasonal winter launcher

Place the approved square PNGs in `winter/light.png` and `winter/dark.png` beside this README. Commit both together. The shared branding installer copies them to `mipmap-nodpi` and `mipmap-night-nodpi` under the same resource name. Android 8+ uses an adaptive tile with a slightly oversized ice face and a theme-matched background, avoiding a second launcher plate; older Android falls back to the original PNG. Both manifest launcher icon attributes point to the adaptive tile. Android resolves the dark alternative from the device UI mode. No activity aliases, user data changes or theme preferences are required. The native splash remains the transparent vector mark.

When both files are absent, builds retain the standard icon. A single missing variant is a build error. Remove both source images for the next season; rebuild the APK. The launcher's cache and its masking of bitmap icons vary by OEM, so verify a theme switch on a real device before release.
