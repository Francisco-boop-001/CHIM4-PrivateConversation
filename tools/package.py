"""Build and verify the CHIM 4 Private Conversation MO2 ZIP."""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import stat
import sys
import tempfile
from pathlib import Path
from zipfile import ZIP_STORED, BadZipFile, ZipFile, ZipInfo


ROOT = Path(__file__).resolve().parents[1]
PLUGIN_ROOT = ROOT / "CHIM" / "Plugins" / "private-conversation"
META_PATH = ROOT / "meta.ini"
PLUGIN_ID = "private-conversation"
VERSION = "0.2.0-beta.1"
ARCHIVE_NAME = f"{PLUGIN_ID}-{VERSION}.zip"
MEMBER_PREFIX = "CHIM/Plugins/private-conversation/"
META_BYTES = f"[General]\nversion={VERSION}\nvalidated=true\n".encode("ascii")
FIXED_TIME = (1980, 1, 1, 0, 0, 0)
LEDGER_SUFFIX = ".sources.sha256"

INGAME_SUFFIXES = {".css", ".htm", ".html", ".js"}
WEB_SUFFIXES = {".css", ".htm", ".html", ".js", ".php"}
IMAGE_SUFFIXES = {".png", ".jpg", ".jpeg", ".webp", ".gif"}
MAX_IMAGE_BYTES = 1048576
FORBIDDEN_PARTS = {"evidence", "logs", "state", "tests"}


class PackageError(ValueError):
    """The source tree or archive does not match the release package contract."""


def _inside(path: Path, parent: Path) -> bool:
    try:
        path.relative_to(parent)
        return True
    except ValueError:
        return False


def source_entries() -> dict[str, bytes]:
    """Read root metadata and regular plugin payload files."""
    root = ROOT.resolve()
    plugin_root = PLUGIN_ROOT.resolve()
    meta_path = META_PATH.resolve()
    if plugin_root == root or not _inside(plugin_root, root):
        raise PackageError("Resolved plugin source root must stay below repository root")
    if meta_path == root or not _inside(meta_path, root):
        raise PackageError("Resolved root meta.ini must stay below repository root")
    if META_PATH.is_symlink() or not META_PATH.is_file():
        raise PackageError("Missing regular meta.ini")
    metadata = META_PATH.read_bytes()
    if metadata != META_BYTES:
        raise PackageError("meta.ini must match the fixed plugin version")

    if PLUGIN_ROOT.is_symlink() or not PLUGIN_ROOT.is_dir():
        raise PackageError("Missing regular CHIM/Plugins/private-conversation directory")

    entries = {"meta.ini": metadata}
    seen = {"meta.ini"}
    for path in sorted(PLUGIN_ROOT.rglob("*"), key=lambda item: item.as_posix().casefold()):
        if path.is_symlink():
            raise PackageError(f"Symlink is not allowed in plugin source: {path}")
        relative = path.relative_to(PLUGIN_ROOT)
        parts = tuple(part.casefold() for part in relative.parts)
        if any(part in FORBIDDEN_PARTS for part in parts):
            raise PackageError(f"Tests, evidence, logs, or mutable data are not package files: {relative}")
        if path.is_dir():
            if parts[0] not in {"src", "ingame", "web", "assets"}:
                if next(path.iterdir(), None) is not None:
                    raise PackageError(f"Unexpected plugin source directory: {relative}")
            continue
        if not path.is_file() or not _inside(path.resolve(), plugin_root):
            raise PackageError(f"Not a regular file below plugin source root: {path}")
        if path.name.casefold() == "meta.ini":
            raise PackageError("MO2 metadata belongs only at ZIP root")

        suffix = path.suffix.casefold()
        is_manifest = relative.parts == ("plugin.json",)
        is_php = len(relative.parts) >= 2 and relative.parts[0] == "src" and suffix == ".php"
        is_ingame = len(relative.parts) >= 2 and relative.parts[0] == "ingame" and suffix in INGAME_SUFFIXES
        is_web = len(relative.parts) >= 2 and relative.parts[0] == "web" and suffix in WEB_SUFFIXES
        is_image = len(relative.parts) >= 2 and relative.parts[0] == "assets" and suffix in IMAGE_SUFFIXES
        if not (is_manifest or is_php or is_ingame or is_web or is_image):
            raise PackageError(f"Unexpected plugin payload path: {relative}")

        contents = path.read_bytes()
        if is_image:
            if len(contents) > MAX_IMAGE_BYTES:
                raise PackageError(f"Image exceeds 1 MiB CHIM limit: {relative}")
        else:
            if b"\r" in contents:
                raise PackageError(f"Text source is not LF-only: {relative}")
            try:
                contents.decode("utf-8")
            except UnicodeDecodeError as error:
                raise PackageError(f"Text source is not UTF-8: {relative}") from error

        member = MEMBER_PREFIX + relative.as_posix()
        if member.casefold() in seen:
            raise PackageError(f"Case-insensitive duplicate package path: {member}")
        seen.add(member.casefold())
        entries[member] = contents

    manifest_name = MEMBER_PREFIX + "plugin.json"
    if manifest_name not in entries:
        raise PackageError("Missing plugin.json")
    try:
        manifest = json.loads(entries[manifest_name].decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError) as error:
        raise PackageError("plugin.json must be valid UTF-8 JSON") from error
    if not isinstance(manifest, dict) or manifest.get("id") != PLUGIN_ID:
        raise PackageError(f"plugin.json id must be {PLUGIN_ID}")
    if manifest.get("version") != VERSION:
        raise PackageError(f"plugin.json version must be {VERSION}")
    return entries


def source_ledger(entries: dict[str, bytes]) -> bytes:
    header = f"# {PLUGIN_ID} {VERSION} source payload SHA-256\n"
    rows = "".join(
        f"{hashlib.sha256(contents).hexdigest()}  {name}\n"
        for name, contents in sorted(entries.items())
    )
    return (header + rows).encode("utf-8")


def verify_archive(archive_path: Path, entries: dict[str, bytes]) -> None:
    expected_names = sorted(entries)
    try:
        with ZipFile(archive_path) as archive:
            infos = archive.infolist()
            names = [info.filename for info in infos]
            if archive.comment or names != expected_names or len(names) != len(set(names)):
                raise PackageError("ZIP members must exactly match root meta.ini and plugin source files")
            if archive.testzip() is not None:
                raise PackageError("ZIP CRC check failed")
            for info in infos:
                mode = info.external_attr >> 16
                if (
                    info.is_dir()
                    or info.date_time != FIXED_TIME
                    or info.create_system != 3
                    or stat.S_IFMT(mode) != stat.S_IFREG
                    or stat.S_IMODE(mode) != 0o644
                    or info.compress_type != ZIP_STORED
                    or info.extra
                    or info.comment
                    or info.flag_bits & 0x1
                ):
                    raise PackageError(f"Non-deterministic or unsafe ZIP metadata: {info.filename}")
            actual = {name: archive.read(name) for name in names}
    except (OSError, BadZipFile, KeyError) as error:
        raise PackageError(f"Could not read archive: {error}") from error

    for name, expected in entries.items():
        if actual[name] != expected:
            raise PackageError(f"Archive bytes differ from current source: {name}")


def build(output_dir: Path) -> tuple[Path, Path]:
    entries = source_entries()
    root = ROOT.resolve()
    dist_root = (root / "dist").resolve()
    destination = output_dir if output_dir.is_absolute() else root / output_dir
    destination = destination.resolve()
    if destination != dist_root and not _inside(destination, dist_root):
        raise PackageError("Output directory must be repository-root/dist or a subdirectory")
    archive_path = destination / ARCHIVE_NAME
    ledger_path = destination / f"{ARCHIVE_NAME}{LEDGER_SUFFIX}"
    if archive_path.exists() or ledger_path.exists():
        raise PackageError("Refusing to replace an existing archive or ledger")

    destination.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix=".chim4-package-", dir=destination) as temporary:
        temp_archive = Path(temporary) / ARCHIVE_NAME
        temp_ledger = Path(temporary) / ledger_path.name
        with ZipFile(temp_archive, "w", compression=ZIP_STORED, allowZip64=False) as archive:
            archive.comment = b""
            for name, contents in sorted(entries.items()):
                info = ZipInfo(name, date_time=FIXED_TIME)
                info.compress_type = ZIP_STORED
                info.create_system = 3
                info.external_attr = (stat.S_IFREG | 0o644) << 16
                archive.writestr(info, contents)
        verify_archive(temp_archive, entries)
        temp_ledger.write_bytes(source_ledger(entries))
        os.replace(temp_archive, archive_path)
        os.replace(temp_ledger, ledger_path)
    return archive_path, ledger_path


def check(archive_path: Path, ledger_path: Path | None = None) -> int:
    archive_path = archive_path.resolve() if archive_path.is_absolute() else (ROOT / archive_path).resolve()
    if archive_path.name != ARCHIVE_NAME:
        raise PackageError(f"Archive must be named {ARCHIVE_NAME}")
    entries = source_entries()
    verify_archive(archive_path, entries)
    if ledger_path is None:
        ledger_path = archive_path.with_name(f"{ARCHIVE_NAME}{LEDGER_SUFFIX}")
    else:
        ledger_path = ledger_path.resolve() if ledger_path.is_absolute() else (ROOT / ledger_path).resolve()
    if ledger_path.read_bytes() != source_ledger(entries):
        raise PackageError("External source hash ledger does not match current source")
    return len(entries)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    build_parser = commands.add_parser("build", help="build the release MO2 ZIP and source SHA-256 ledger")
    build_parser.add_argument("--output-dir", default="dist", type=Path)
    check_parser = commands.add_parser("check", help="verify an archive against current source and ledger")
    check_parser.add_argument("archive", type=Path)
    check_parser.add_argument("--ledger", type=Path)
    args = parser.parse_args()

    try:
        if args.command == "build":
            archive_path, ledger_path = build(args.output_dir)
            count = check(archive_path, ledger_path)
            print(f"Built and source-verified {archive_path} ({count} members, {VERSION})")
            print(f"Source ledger: {ledger_path}")
        else:
            count = check(args.archive, args.ledger)
            print(f"Verified {args.archive} against {count} source members ({VERSION})")
    except (OSError, PackageError) as error:
        print(f"package check failed: {error}", file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
