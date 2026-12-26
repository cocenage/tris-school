# Academy brand

The transparent SVG at `public/images/brand/tris-academy-mark.svg` is a hand-traced vector from the supplied release GIF. It has three pairs of ribbons and four panes, with no background or text baked into the mark. The Android vector uses the same path data and gold gradients.

The launcher icon uses separate Android adaptive layers. Light mode uses the pale frosted-glass background; dark mode uses the obsidian frost background. Both were extracted from the supplied winter icon artwork, with the center rebuilt for a separate logo layer. The foreground is the gold TRIS mark as a vector. Android applies each device's launcher mask automatically. Android 13 and later also receive a monochrome mark for themed icons. Older launchers use the same layered icon.

The three ribbon pairs use exactly the same two paths and gradient definitions, rotated by 0, 120 and 240 degrees about (284,333). The four center panes remain upright. The whole mark is scaled and translated to center its rotational origin in the 560-unit viewport. Do not redraw individual arms independently.

`Install-AcademyBrand.ps1` copies the checked-in resources into a generated Android project after Capacitor sync. The splash screen continues to use the original transparent mark. Verify the rendered launcher mask on a device because OEM launchers can differ.
