#!/usr/bin/env bash
# Builds this app as files people can download and run, in dist/release/ (each with .sha256, and .sig when signed),
# one per kind of file (how it carries PHP; xe-market lets people choose):
#   bundled  <command>-linux-<arch>          its own PHP inside (phpxe-desktop's static build): runs anywhere
#   fetched  <command>-fetched-linux-<arch>  no PHP inside: the newest PHP on the computer that fits, else the
#                                            runtime it's built with, downloaded once and shared (phpxe-desktop 0.5.21+)
#   system   <command>-system-linux-<arch>   this computer's PHP (phpxe-desktop's runtime config)
# and, on an x86_64 computer with a phpxe-desktop that builds for other systems (`build --target`), the same app for
# Windows: <command>-windows-x86_64.exe (PHP for Windows inside: what phpxe-desktop's install.ps1 and xe-market on
# Windows download) and <command>-fetched-windows-x86_64.exe. WINDOWS=0, or xe-deploy.json's "windows": false,
# leaves them out; a phpxe-desktop or a runtimes index without Windows skips them with a note.
#
#   bin/release.sh [version]     version = the tag without "v": must match phpxe-desktop.json's "version"
#
# Which kinds: env BUILDS ("bundled fetched"), else xe-deploy.json's "builds" (a list), else all three.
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

builds=${BUILDS:-$(php -r '$c = is_file("xe-deploy.json") ? json_decode(file_get_contents("xe-deploy.json"), true) : null; echo implode(" ", is_array($c["builds"] ?? null) ? $c["builds"] : ["bundled", "fetched", "system"]);')}
# Fetched files need a phpxe-desktop that makes them (0.5.21 and later).
have=$("$tool" version | sed -n 's/^phpxe-desktop \([0-9][0-9.]*\).*/\1/p')
console=$(php -r 'echo json_decode(file_get_contents("phpxe-desktop.json"), true)["kind"] ?? "window";')
fetched_ok() { [ "$(printf '%s\n' 0.5.21 "$have" | sort -V | head -1)" = 0.5.21 ]; }

mkdir -p dist/release
for kind in $builds; do
    case "$kind" in
        bundled) out="dist/release/$command-linux-$arch" ;;
        fetched|system) out="dist/release/$command-$kind-linux-$arch" ;;
        *) echo "Unknown kind of file \"$kind\" (bundled, fetched or system)." >&2; exit 1 ;;
    esac
    if [ "$kind" = fetched ] && [ "$console" = console ]; then
        echo "Skipping the fetched file: console apps carry their PHP or use the computer's."
        continue
    fi
    if [ "$kind" = fetched ] && ! fetched_ok; then
        echo "Skipping the fetched file: phpxe-desktop $have doesn't make them (0.5.21 and later do)."
        continue
    fi
    if [ "$kind" = bundled ]; then
        runtime=${RUNTIME:-}
        if [ -z "$runtime" ]; then
            # phpxe-desktop's own static PHP (the public runtimes index): one set of extensions for every app.
            # `build` refuses it if it lacks one the app asks for.
            "$tool" runtime fetch "$minor" --name "php-$minor-static"
            runtime="php-$minor-static"
        fi
        "$tool" build . --mode bundled --runtime "$runtime" -o "$out"
    else
        # fetched: pins the newest runtime of the index that fits the app; system: the runner's own PHP protects it.
        "$tool" build . --mode "$kind" -o "$out"
    fi
    (cd dist/release && sha256sum "$(basename "$out")" > "$(basename "$out").sha256")
    if [ -n "${PHPXE_SIGNING_KEY:-}" ]; then
        "$tool" sign "$out" --key env
    else
        rm -f "$out.sig"
        echo "Not signed (no PHPXE_SIGNING_KEY)."
    fi
    echo "$name $version ($kind): $out"
done

# The Windows files: built here, for x86_64 Windows, from phpxe-desktop's Windows launcher and Windows PHP.
windows=${WINDOWS:-$(php -r '$c = is_file("xe-deploy.json") ? json_decode(file_get_contents("xe-deploy.json"), true) : null; echo ($c["windows"] ?? true) ? 1 : 0;')}
target=x86_64-windows
if [ "$windows" != 1 ] || [ "$arch" != x86_64 ]; then
    :
elif ! "$tool" --help 2>&1 | grep -q -- '--target'; then
    echo "Skipping the Windows files: phpxe-desktop $have doesn't build for other systems yet (releases after 0.5.34 do)."
else
    for kind in $builds; do
        case "$kind" in
            bundled) out="dist/release/$command-windows-x86_64.exe" ;;
            fetched) out="dist/release/$command-fetched-windows-x86_64.exe" ;;
            *) continue ;;
        esac
        if [ "$kind" = fetched ] && [ "$console" = console ]; then
            continue
        fi
        if [ "$kind" = bundled ]; then
            runtime=${WINDOWS_RUNTIME:-}
            if [ -z "$runtime" ]; then
                if ! "$tool" runtime fetch "$minor" --target "$target" --name "php-$minor-static-windows"; then
                    echo "Skipping the Windows files: the runtimes index has no PHP $minor for Windows yet."
                    break
                fi
                runtime="php-$minor-static-windows"
            fi
            ok=0; "$tool" build . --mode bundled --runtime "$runtime" --target "$target" -o "$out" && ok=1
        else
            ok=0; "$tool" build . --mode fetched --target "$target" -o "$out" && ok=1
        fi
        # A Windows build that fails (no Windows launcher in phpxe-desktop's release for this version, say) leaves
        # the Windows files out and says so loudly; the Linux files above still ship.
        if [ "$ok" != 1 ]; then
            rm -f "$out"
            echo "WARNING: the Windows file $out couldn't be built (see above): this release has no Windows files." >&2
            break
        fi
        (cd dist/release && sha256sum "$(basename "$out")" > "$(basename "$out").sha256")
        if [ -n "${PHPXE_SIGNING_KEY:-}" ]; then
            "$tool" sign "$out" --key env
        else
            rm -f "$out.sig"
        fi
        echo "$name $version ($kind, Windows): $out"
    done
fi
