#!/usr/bin/env bash
# Builds this app as one file people can download and run: <command>-linux-<arch> + .sha256 in dist/release/.
# It carries its own PHP (phpxe-desktop's static build: `phpxe-desktop runtime fetch`), so nothing needs installing
# to run it.
#
#   bin/release.sh [version]     version = the tag without "v": must match phpxe-desktop.json's "version"
#
# Environment: PHPXE_DESKTOP = the phpxe-desktop program (default: the one on PATH); RUNTIME = a runtime already in
# phpxe-desktop's store to bundle instead of downloading one; PHP_MINOR = the PHP to download (default 8.3);
# PHPXE_SIGNING_KEY = your signing key (the hex in ~/.config/phpxe-desktop/signing.key): the file gets a .sig
# (required on GitHub Actions, as is build.protect "pack").
# The code is protected as phpxe-desktop.json's build.protect says.
# Used by .github/workflows/release.yml; works the same on your own computer.
set -euo pipefail
cd "$(dirname "$0")/.."

tool=${PHPXE_DESKTOP:-phpxe-desktop}
minor=${PHP_MINOR:-8.3}
arch=$(uname -m)

manifest() { php -r 'echo json_decode(file_get_contents("phpxe-desktop.json"), true)[$argv[1]] ?? "";' "$1"; }
name=$(manifest name)
version=$(manifest version)
command=$(php -r '$m = json_decode(file_get_contents("phpxe-desktop.json"), true); echo $m["install"]["command"] ?? trim(preg_replace("~[^a-z0-9]+~", "-", strtolower($m["name"])), "-");')

if [ -n "${1:-}" ] && [ "$1" != "$version" ]; then
    echo "phpxe-desktop.json says version $version, the tag says $1: change one of them." >&2
    exit 1
fi

# A release for people (GitHub Actions, or RELEASE_STRICT=1) must be signed and carry its code packed: xe-market's
# default list installs nothing else. PHPXE_ALLOW_UNSIGNED=1 / PHPXE_ALLOW_UNPACKED=1 let a test build through.
if [ -n "${GITHUB_ACTIONS:-}" ] || [ -n "${RELEASE_STRICT:-}" ]; then
    if [ -z "${PHPXE_SIGNING_KEY:-}" ] && [ -z "${PHPXE_ALLOW_UNSIGNED:-}" ]; then
        echo "No PHPXE_SIGNING_KEY: add your signing key as the repository secret PHPXE_SIGNING_KEY (xe-deploy → Keys does it), then release again." >&2
        exit 1
    fi
    protect=$(php -r 'echo json_decode(file_get_contents("phpxe-desktop.json"), true)["build"]["protect"] ?? "none";')
    if [ "$protect" != pack ] && [ -z "${PHPXE_ALLOW_UNPACKED:-}" ]; then
        echo "phpxe-desktop.json's build.protect is \"$protect\": releases carry their code packed (\"pack\")." >&2
        exit 1
    fi
fi

[ -d vendor ] || composer install --no-dev --no-progress --no-interaction

runtime=${RUNTIME:-}
if [ -z "$runtime" ]; then
    # phpxe-desktop's own static PHP (its Static PHP workflow, the "runtimes" release): one set of extensions for
    # every app. `build` refuses it if it lacks one the app asks for.
    "$tool" runtime fetch "$minor"
    runtime="php-$minor-static"
fi

out="dist/release/$command-linux-$arch"
mkdir -p dist/release
"$tool" build . --mode bundled --runtime "$runtime" -o "$out"
(cd dist/release && sha256sum "$(basename "$out")" > "$(basename "$out").sha256")
if [ -n "${PHPXE_SIGNING_KEY:-}" ]; then
    "$tool" sign "$out" --key env
else
    rm -f "$out.sig"
    echo "Not signed (no PHPXE_SIGNING_KEY)."
fi
echo "$name $version: $out"
