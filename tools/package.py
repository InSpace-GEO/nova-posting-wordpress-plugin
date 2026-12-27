"""Build a deterministic installable ZIP from the runtime files in this checkout."""
import argparse
import hashlib
import json
from pathlib import Path
import re
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo


def build(root, output):
    slug = "nova-wordpress-plugin"
    entry = (root / (slug + ".php")).read_text(encoding="utf-8")
    version = re.search(r"^ \* Version: (\d+\.\d+\.\d+)$", entry, re.MULTILINE).group(1)
    runtime = [root / name for name in (slug + ".php", "uninstall.php", "readme.txt", "LICENSE.txt", "wpml-config.xml")]
    for directory in ("includes", "modules"):
        runtime.extend(p for p in (root / directory).rglob("*") if p.is_file() and "tests" not in p.relative_to(root).parts)
    output.mkdir(parents=True, exist_ok=True)
    archive = output / f"{slug}-{version}.zip"
    with ZipFile(archive, "w") as writer:
        for path in sorted(runtime, key=lambda p: p.relative_to(root).as_posix()):
            relative = path.relative_to(root)
            if path.is_symlink() or any(part.startswith(".") for part in relative.parts) or path.suffix.lower() in {".zip", ".phar", ".pem", ".key", ".sql", ".tar"}:
                raise ValueError(f"Unexpected runtime file: {relative}")
            info = ZipInfo(f"{slug}/{relative.as_posix()}", (2026, 11, 2, 0, 0, 0))
            info.external_attr = 0o100644 << 16
            info.compress_type = ZIP_DEFLATED
            data = path.read_bytes()
            writer.writestr(info, data)
            if relative.as_posix() == "modules/api-mapping-context/assets/layout-recipes.js":
                digest = hashlib.sha256(data).hexdigest()[:12]
                asset = ZipInfo(f"{slug}/{relative.with_name(f'layout-recipes.{digest}.js').as_posix()}", info.date_time)
                asset.external_attr = info.external_attr
                asset.compress_type = info.compress_type
                writer.writestr(asset, data)
    with ZipFile(archive) as check:
        if check.testzip() is not None:
            raise ValueError("Damaged release archive")
    manifest = {
        "version": version,
        "requires": re.search(r"^ \* Requires at least: ([\d.]+)$", entry, re.MULTILINE).group(1),
        "requires_php": re.search(r"^ \* Requires PHP: ([\d.]+)$", entry, re.MULTILINE).group(1),
        "sha256": hashlib.sha256(archive.read_bytes()).hexdigest(),
    }
    (output / "wordpress-update.json").write_text(json.dumps(manifest) + "\n", encoding="utf-8")
    return archive


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output_directory", type=Path)
    archive = build(Path(__file__).resolve().parents[1], parser.parse_args().output_directory)
    print(f"{hashlib.sha256(archive.read_bytes()).hexdigest()}  {archive}")
