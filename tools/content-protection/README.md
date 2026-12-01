# TRIS Content Protection — 0.1 isolated pilot

No visible overlays, no external inference API. This is a local offline-processing pilot, NOT a production protection rollout. TrustMark 0.9.1 downloads model weights on first use; review the MIT upstream and prepare weights before offline execution. Use Python 3.11 or 3.12. Dependency is version pinned; transitive dependencies/models still need deployment lock and hash review.

## Windows / PowerShell

From repository root:

```powershell
py -3.11 -m venv tools/content-protection/.venv
& tools/content-protection/.venv/Scripts/python.exe -m pip install -r tools/content-protection/requirements.txt
& tools/content-protection/.venv/Scripts/python.exe tools/content-protection/protection.py issue C:\path\to\test.jpg --account qa-1 --material instruction-test
```

Use a non-sensitive test image, at least 256px on both sides. Take the code and file path from the JSON result. Issue again with the same account/material to test caching; use qa-2 to get a different copy.

```powershell
& tools/content-protection/.venv/Scripts/python.exe tools/content-protection/protection.py verify "<file from issue>"
& tools/content-protection/.venv/Scripts/python.exe tools/content-protection/protection.py evaluate "<code from issue>"
```

Registry, imported originals and PNG derivatives are stored under storage/app/private/tris-content-protection. Never publish or expose that directory (including temporary signed storage routes). No changes to the Laravel databases, public originals, active article UI or APK. Back up registry and copies together; never log personal identifiers or publish registry. The original source is not deleted. The account/material references are operator-provided QA identifiers, not authenticated user records.

61-bit random payload (Q model, BCH_5, strength 1.0); account, material and original SHA256 live only in the registry. Cached derivatives are integrity checked, freshly marked files must decode to the issued code before being accepted. PNG output strips embedded metadata. A match is a lead, not proof of wrongdoing; TrustMark is public and markings can be removed or spoofed. Failure to detect is inconclusive.

## Gate before application rollout

- Benchmark real instruction images and preview sizes, JPEG resizing/crops and actual Telegram transfers; photograph physical phone with another device, test decode and quality on multiple devices. Record false detections on unmarked images; confirm acceptable CPU/RAM/time.
- Verify deployment model availability and pin transitive packages and weight digests; use an isolated worker, not a blocking PHP request.
- Audit emergency TRIS / learning / Telegram consumers, rich-text embedded media, old public URLs and shared references. Existing files are still public until a verified move and removal of public access. Do not delete originals or change upload disks blindly.
- Build a staff-authorized route backed by private storage, account-bound issuance, short cache lifetime, rate limits and permission checks on every request. Move existing originals with checksums and verified backup; only then close public access. Audit emergency-safe access separately.
- Integrate admin-only verification UI, retention policy, operational audit events. Do not treat watermarks as infallible evidence or as access-control substitutes.

No production activation in this pilot. Native Android FLAG_SECURE remains independent.
