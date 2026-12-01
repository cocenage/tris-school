"""Isolated TRIS watermark pilot. No HTTP endpoint or production writes."""
import argparse
import hashlib
import json
import math
import os
from pathlib import Path
import secrets
import sqlite3
import sys
import tempfile
from datetime import datetime, timezone

ROOT = Path(__file__).resolve().parents[2] / "storage" / "app" / "private" / "tris-content-protection"
MAX_BYTES = 20 * 1024 * 1024
MAX_PIXELS = 20_000_000
PROFILE = "trustmark-Q-BCH5-0.9.1-strength1"
BITS = 61


def digest(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def storage():
    # Keep registry, originals and personalized derivatives off the public disk.
    root = ROOT.resolve()
    expected = Path(__file__).resolve().parents[2] / "storage" / "app" / "private"
    if root.parent != expected.resolve():
        raise ValueError("Unexpected private storage path")
    for folder in (root, root / "originals", root / "copies"):
        if folder.is_symlink():
            raise ValueError("Symlink in pilot storage")
        folder.mkdir(parents=True, exist_ok=True, mode=0o700)
    return root


def registry(root):
    db = sqlite3.connect(root / "registry.sqlite", timeout=30)
    db.row_factory = sqlite3.Row
    db.execute("""
        CREATE TABLE IF NOT EXISTS copies (
          code TEXT PRIMARY KEY, account TEXT NOT NULL, material TEXT NOT NULL,
          revision TEXT NOT NULL, profile TEXT NOT NULL, created_at TEXT NOT NULL,
          sha256 TEXT NOT NULL, UNIQUE(account, material, revision, profile)
        )
    """)
    return db


def engine():
    from trustmark import TrustMark
    return TrustMark(verbose=False, model_type="Q", encoding_type=TrustMark.Encoding.BCH_5, loadRemover=False)


def image(path):
    from PIL import Image, ImageOps
    if not path.is_file() or path.stat().st_size > MAX_BYTES:
        raise ValueError("File missing or exceeds 20 MiB")
    with Image.open(path) as source:
        if source.format not in ("JPEG", "PNG", "WEBP"):
            raise ValueError("Only JPEG, PNG and WebP are supported")
        if source.width * source.height > MAX_PIXELS or min(source.size) < 256:
            raise ValueError("Image must have at least 256 px on each side and at most 20 MP")
        if getattr(source, "n_frames", 1) != 1:
            raise ValueError("Animated images are not supported")
        rgba = ImageOps.exif_transpose(source).convert("RGBA")
        background = Image.new("RGBA", rgba.size, "white")
        background.alpha_composite(rgba)
        return background.convert("RGB")


def code_from(tm, photo):
    value, present, schema = tm.decode(photo, MODE="binary")
    if not present or schema != 1 or len(value) != BITS or set(value) - {"0", "1"}:
        return None
    return value


def private_copy(src, destination):
    if destination.exists():
        if digest(src) != digest(destination):
            raise ValueError("Original checksum mismatch")
        return
    with tempfile.NamedTemporaryFile(dir=destination.parent, delete=False) as out:
        temp = Path(out.name)
        try:
            with src.open("rb") as stream:
                while chunk := stream.read(1024 * 1024):
                    out.write(chunk)
            out.flush()
            os.fsync(out.fileno())
        except Exception:
            temp.unlink(missing_ok=True)
            raise
    try:
        if digest(temp) != destination.name:
            raise ValueError("Source changed during copy")
        os.replace(temp, destination)
    finally:
        temp.unlink(missing_ok=True)


def issue(args):
    source = Path(args.image).resolve()
    for label in (args.account, args.material):
        if not label or len(label) > 128:
            raise ValueError("Account and material references must contain 1–128 characters")
    image(source)  # Validate before importing into private storage.
    revision = digest(source)
    root = storage()
    original = root / "originals" / revision
    private_copy(source, original)
    with registry(root) as db:
        # Pilot CLI serializes issuing; no web requests hold this lock.
        db.execute("BEGIN IMMEDIATE")
        row = db.execute(
            "SELECT * FROM copies WHERE account=? AND material=? AND revision=? AND profile=?",
            (args.account, args.material, revision, PROFILE),
        ).fetchone()
        if row:
            destination = root / "copies" / (row["code"] + ".png")
            if not destination.is_file() or digest(destination) != row["sha256"]:
                raise ValueError("Cached derivative missing or corrupted; investigate before reissue")
            return {"status": "cached", **dict(row), "file": str(destination)}
        while True:
            code = format(secrets.randbits(BITS), "061b")
            if not db.execute("SELECT 1 FROM copies WHERE code=?", (code,)).fetchone():
                break
        tm = engine()
        cover = image(original)
        if code_from(tm, cover) is not None:
            raise ValueError("Source already contains a recognized Q/BCH5 watermark")
        marked = tm.encode(cover, code, MODE="binary", WM_STRENGTH=1.0)
        destination = root / "copies" / (code + ".png")
        with tempfile.NamedTemporaryFile(dir=destination.parent, suffix=".png", delete=False) as f:
            temp = Path(f.name)
        try:
            marked.save(temp, format="PNG")
            if code_from(tm, image(temp)) != code:
                raise ValueError("Self-verification failed; no personalized copy issued")
            sha = digest(temp)
            created = datetime.now(timezone.utc).isoformat()
            db.execute("INSERT INTO copies VALUES (?, ?, ?, ?, ?, ?, ?)",
                       (code, args.account, args.material, revision, PROFILE, created, sha))
            os.replace(temp, destination)
            db.commit()
        except Exception:
            destination.unlink(missing_ok=True)
            raise
        finally:
            temp.unlink(missing_ok=True)
        return {"status": "issued", "code": code, "account": args.account,
                "material": args.material, "revision": revision, "file": str(destination)}


def verify(args):
    tm = engine()
    path = Path(args.image).resolve()
    code = code_from(tm, image(path))
    if code is None:
        return {"status": "not_detected", "note": "Absence of a detectable watermark does not rule out a leak."}
    with registry(storage()) as db:
        row = db.execute("SELECT * FROM copies WHERE code=?", (code,)).fetchone()
        if not row:
            return {"status": "unregistered", "code": code}
        return {"status": "matched_issue", **dict(row), "exact_file": digest(path) == row["sha256"],
                "note": "Identifies a registered copy, not the person who distributed it."}


def evaluate(args):
    from PIL import Image
    from io import BytesIO
    from PIL import ImageChops, ImageStat
    tm = engine()
    root = storage()
    with registry(root) as db:
        row = db.execute("SELECT * FROM copies WHERE code=?", (args.code,)).fetchone()
    if not row:
        raise ValueError("Unknown issued code")
    marked = image(root / "copies" / (args.code + ".png"))
    original = image(root / "originals" / row["revision"])
    rms = ImageStat.Stat(ImageChops.difference(marked, original)).rms
    mse = sum(value * value for value in rms) / len(rms)
    w, h = marked.size
    cases = {"original": marked}
    for quality in (95, 80, 60):
        buffer = BytesIO()
        marked.save(buffer, format="JPEG", quality=quality)
        buffer.seek(0)
        with Image.open(buffer) as compressed:
            cases[f"jpeg_{quality}"] = compressed.convert("RGB")
    scale = min(1.0, 1280 / max(w, h))
    cases["resize_1280"] = marked.resize((max(1, round(w * scale)), max(1, round(h * scale))), Image.Resampling.LANCZOS)
    cases["crop_10_percent_each_edge"] = marked.crop((w//10, h//10, w-w//10, h-h//10))
    return {"profile": PROFILE, "psnr_db": round(10 * math.log10(255 * 255 / mse), 2) if mse else None,
            "checks": {name: code_from(tm, photo) == args.code for name, photo in cases.items()},
            "original_false_match": code_from(tm, original) == args.code,
            "note": "Synthetic transformations only; Telegram and photographing a real screen require separate tests."}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="command", required=True)
    p = sub.add_parser("issue")
    p.add_argument("image")
    p.add_argument("--account", required=True)
    p.add_argument("--material", required=True)
    p = sub.add_parser("verify")
    p.add_argument("image")
    p = sub.add_parser("evaluate")
    p.add_argument("code")
    args = parser.parse_args()
    try:
        result = {"issue": issue, "verify": verify, "evaluate": evaluate}[args.command](args)
        print(json.dumps(result, ensure_ascii=False))
    except Exception as exc:
        print(json.dumps({"status": "error", "message": str(exc)}, ensure_ascii=False), file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
