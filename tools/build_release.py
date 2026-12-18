"""Build the installable Pixelzwerg ZIP using Python 3."""

import os
from pathlib import Path
import re
import tempfile
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo


ROOT = Path(__file__).resolve().parents[1]
FILES = (
    "pixelzwerg.php", "admin.php", "background.php", "css-images.php",
    "delivery.php", "images.php", "admin.js", "admin.css", "assets/pixelzwerg.png",
    "languages/pixelzwerg.pot", "languages/pixelzwerg-de_DE.po",
    "languages/pixelzwerg-de_DE.mo", "languages/pixelzwerg-de_DE-pixelzwerg.json",
    "readme.txt", "LICENSE",
)


def build():
    header = (ROOT / "pixelzwerg.php").read_text(encoding="utf-8")
    readme = (ROOT / "readme.txt").read_text(encoding="utf-8")
    version = re.search(r"^ \* Version: (\d+\.\d+\.\d+)$", header, re.MULTILINE)
    if not version or f"Stable tag: {version[1]}" not in readme.splitlines():
        raise ValueError("Check the plugin version and the readme stable tag.")

    dist = ROOT / "dist"
    dist.mkdir(exist_ok=True)
    target = dist / f"pixelzwerg-{version[1]}.zip"
    with tempfile.NamedTemporaryFile(dir=dist, delete=False) as temp:
        temporary = Path(temp.name)
    try:
        with ZipFile(temporary, "w") as archive:
            for name in sorted(FILES):
                data = (ROOT / name).read_bytes()
                if Path(name).suffix not in {".mo", ".png"}:
                    data = data.replace(b"\r\n", b"\n")
                # Fixed ZIP metadata keeps identical releases reproducible.
                entry = ZipInfo(f"pixelzwerg/{name}")
                entry.create_system = 3
                entry.external_attr = 0o100644 << 16
                archive.writestr(entry, data, compress_type=ZIP_DEFLATED, compresslevel=9)
        with ZipFile(temporary) as archive:
            if archive.testzip() is not None:
                raise ValueError("Release ZIP failed its integrity check.")
        os.replace(temporary, target)
    finally:
        temporary.unlink(missing_ok=True)
    print(target)


if __name__ == "__main__":
    build()
