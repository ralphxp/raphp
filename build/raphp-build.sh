#!/usr/bin/env bash
# The build command of Raphp (plan P6.6, docs/build/build.md): an application, end to end, into one of three layouts.
#
#   bash build/raphp-build.sh --app=examples/hello-gui [--layout=single|bundle|phar] [--out=DIR]
#
# --app      the application's folder (relative to the repository); it holds build.json:
#            {"name": "...", "entry": "main.php", "autoload": {"Vendor\\App\\": "src/"}, "exclude": ["vendor/package"],
#             "require": ["vendor/package"], "include": ["docs/guide"]}
#            ("require": development packages of the repository the application needs at run time, D97)
#            and its entry serves both roles (WorkerArguments::isWorker, P6.4). An application in the skeleton's shape
#            (bootstrap/app.php, D99) names no entry: the raphp launcher is its entry, and running the package with no
#            command serves it. Its .env is left out unless build.json says "env": true (it holds this machine's values).
# --layout   single  one executable: PHP, the application and the shim (default)
#            bundle  a folder <name>/ with the executable and libraphp.so beside it (the shim not inside)
#            phar    <name>.phar with the shim inside, for an installed PHP
# --out      where to write (default: dist/). An executable must end up where programs can run (not an NTFS disk).
#
# Environment: RAPHP_PHP_BUILD_DIR (single and bundle: build/php/build.sh's work directory, for spc and micro.sfx),
# RAPHP_MICRO (another micro.sfx), RAPHP_EMBED_SHIM (the shim to put inside: default the portable build of
# `make shim-portable`; another library; or "none").
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
app=""
layout="single"
out="$root/dist"
for argument in "$@"; do
    case "$argument" in
        --app=*) app="${argument#--app=}" ;;
        --layout=*) layout="${argument#--layout=}" ;;
        --out=*) out="${argument#--out=}" ;;
        *) echo "usage: raphp-build.sh --app=DIR [--layout=single|bundle|phar] [--out=DIR]" >&2; exit 2 ;;
    esac
done
case "$layout" in single|bundle|phar) ;; *) echo "--layout is single, bundle or phar" >&2; exit 2 ;; esac
[ -n "$app" ] || { echo "--app is required" >&2; exit 2; }
app="${app%/}"
[ -f "$root/$app/build.json" ] || { echo "no $app/build.json (name, entry, autoload)" >&2; exit 2; }

# The application's description.
description="$(php -r '
    $j = json_decode(file_get_contents($argv[1]), true, 16, JSON_THROW_ON_ERROR);
    $skeleton = is_file(dirname($argv[1]) . "/bootstrap/app.php");
    if ($skeleton && !array_key_exists("entry", $j)) { $j["entry"] = "-"; }
    foreach (["name", "entry"] as $k) {
        if ($k === "entry" && $j[$k] === "-" && $skeleton) { continue; }
        if (!is_string($j[$k] ?? null) || preg_match("/\A[A-Za-z0-9._-]+\z/", $j[$k]) !== 1 || trim($j[$k], ".") === "") { fwrite(STDERR, "build.json: \"$k\" must be a plain file name\n"); exit(2); }
    }
    if (array_key_exists("env", $j) && !is_bool($j["env"])) { fwrite(STDERR, "build.json: \"env\" is true or false\n"); exit(2); }
    echo $j["name"], " ", $j["entry"], " ", ($j["env"] ?? false) ? "yes" : "no", "\n";
' "$root/$app/build.json")" # a failure here stops the script with its own code (set -e)
read -r name entry keep_env <<< "$description"
# "-": the raphp launcher is the entry (the application has bootstrap/app.php and names no entry of its own).
[ "$entry" = "-" ] || [ -f "$root/$app/$entry" ] || { echo "the entry $app/$entry does not exist" >&2; exit 2; }

# Tools: Box always; spc and micro.sfx for an executable.
box="$root/build/cache/box.phar"
[ -f "$box" ] && [ "$(sha256sum "$box" | cut -d' ' -f1)" = "$(cut -d' ' -f1 "$root/build/box/box.sha256")" ] \
    || { echo "Box is missing or not the pinned one (docs/build/phar.md)" >&2; exit 2; }
if [ "$layout" != "phar" ]; then
    work="${RAPHP_PHP_BUILD_DIR:?set RAPHP_PHP_BUILD_DIR to the PHP build directory (docs/build/php.md)}"
    micro="${RAPHP_MICRO:-$work/buildroot/bin/micro.sfx}"
    spc="${RAPHP_SPC:-$work/spc}"
    [ -f "$micro" ] || { echo "no micro.sfx at $micro" >&2; exit 2; }
    [ "$(sha256sum "$spc" | cut -d' ' -f1)" = "$(cut -d' ' -f1 "$root/build/php/spc.sha256")" ] || { echo "spc at $spc is not the pinned one" >&2; exit 2; }
    chmod +x "$spc"
fi
shim="${RAPHP_EMBED_SHIM:-$root/shim/target/x86_64-unknown-linux-gnu/release/libraphp.so}"
# A package without its shim would load whatever libraphp.so lies next to it, unchecked (P8.4): only on purpose.
if [ "$shim" != "none" ] && [ ! -f "$shim" ]; then
    echo "no shim at $shim: build it (make shim-portable), name one with RAPHP_EMBED_SHIM, or set RAPHP_EMBED_SHIM=none to pack none" >&2
    exit 2
fi

# Files of the repository the application reads at run time (build.json "include"), packed at the same path, so that
# the application finds them as it does in the repository (docs-site packs the docs). Plain relative paths only, never
# the package's own parts, and no symbolic links: nothing from outside the repository goes in.
include="$(php -r '
    [, $file, $root] = $argv;
    $j = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
    foreach ($j["include"] ?? [] as $path) {
        $plain = is_string($path) && preg_match("#\\A[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*\\z#", $path) === 1;
        foreach ($plain ? explode("/", $path) : [] as $part) { $plain = $plain && trim($part, ".") !== ""; }
        if (!$plain) { fwrite(STDERR, "build.json: \"include\" holds plain relative paths in the repository\n"); exit(2); }
        if (preg_match("#\\A(vendor|php|shim|composer\\.(json|lock)|box\\.json)(/|\\z)#", $path) === 1) { fwrite(STDERR, "build.json: \"include\" cannot hold $path: the package makes it\n"); exit(2); }
        if (!file_exists("$root/$path") || is_link("$root/$path")) { fwrite(STDERR, "build.json: \"include\": $path is not a file or folder of the repository\n"); exit(2); }
        echo $path, " ";
    }
' "$root/$app/build.json" "$root")"
for path in $include; do
    if [ -n "$(find "$root/$path" -type l -print -quit)" ]; then
        echo "build.json: \"include\": $path holds a symbolic link" >&2
        exit 2
    fi
done

stage="$root/build/cache/stage-$name"
echo "== stage $app ($layout)"
rm -rf "$stage"
mkdir -p "$stage/php" "$stage/shim/include" "$stage/$(dirname "$app")"
cp -r "$root/php/src" "$stage/php/src"
cp -r "$root/$app" "$stage/$app"
# An application's .env holds this machine's values, often secrets: never packed unless build.json asks (D99). Box
# leaves out files whose name starts with a dot, so an .env that is asked for is named to it below.
if [ "$keep_env" != "yes" ]; then rm -f "$stage/$app/.env"; fi
if [ "$entry" = "-" ]; then
    cat > "$stage/raphp-main.php" <<'MAIN'
<?php

// The entry of a packed application (D99): the raphp launcher, pointed at the application inside the package.
// With no command it serves; the supervisor starts workers as this same package with --role=worker.

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

$arguments = $argv ?? ['app'];
if (count($arguments) === 1) {
    $arguments[] = 'serve';
}
$arguments[] = '--app=' . __DIR__ . '/' . RAPHP_APP;

exit((new Raphp\Core\App\Launcher())->run($arguments, (string) getcwd()));
MAIN
    sed -i "s|RAPHP_APP|'$app'|" "$stage/raphp-main.php"
fi
cp "$root/shim/include/raphp.h" "$stage/shim/include/raphp.h"
cp "$root/composer.json" "$root/composer.lock" "$stage/"
for path in $include; do
    mkdir -p "$stage/$(dirname "$path")"
    cp -r "$root/$path" "$stage/$path"
done
# The application's own namespace is a real autoload in the package; the repository's development ones are not.
php -r '
    [, $composer, $build, $app] = $argv;
    $json = json_decode(file_get_contents($composer), true, 512, JSON_THROW_ON_ERROR);
    $description = json_decode(file_get_contents($build), true, 16, JSON_THROW_ON_ERROR);
    foreach ($description["autoload"] ?? [] as $namespace => $path) {
        $json["autoload"]["psr-4"][$namespace] = $app . "/" . ltrim($path, "/");
    }
    unset($json["autoload-dev"]);
    file_put_contents($composer, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$stage/composer.json" "$root/$app/build.json" "$app"

# The shim inside, except in a bundle, which keeps it beside the executable and carries only its checksum, so that
# the shim found beside it is checked too (P8.4).
embedded=""
if [ "$shim" != "none" ]; then
    mkdir -p "$stage/shim/lib"
    sha256sum "$shim" | cut -d' ' -f1 > "$stage/shim/lib/libraphp.so.sha256"
    if [ "$layout" != "bundle" ]; then
        cp "$shim" "$stage/shim/lib/libraphp.so"
        embedded="yes"
        echo "   the shim inside: $shim"
    else
        embedded="yes"   # shim/lib holds the checksum only
        echo "   the checksum of the shim beside it: $shim"
    fi
fi

# Packages the application does not use are left out (build.json "exclude"): removed from the staging copy only, the
# other locked versions kept, so that an application does not carry what it never loads (P7.0).
exclude="$(php -r '
    $j = json_decode(file_get_contents($argv[1]), true, 16, JSON_THROW_ON_ERROR);
    foreach ($j["exclude"] ?? [] as $package) {
        if (!is_string($package) || preg_match("#\\A[a-z0-9_.-]+/[a-z0-9_.-]+\\z#", $package) !== 1) { fwrite(STDERR, "build.json: \"exclude\" holds Composer package names\n"); exit(2); }
        echo $package, " ";
    }
' "$root/$app/build.json")"
if [ -n "$exclude" ]; then
    echo "== leaving out: $exclude"
    # shellcheck disable=SC2086
    (cd "$stage" && COMPOSER_ROOT_VERSION=0.0.0 composer remove $exclude --no-update --no-interaction --quiet \
        && COMPOSER_ROOT_VERSION=0.0.0 composer update $exclude --no-dev --no-interaction --no-progress --quiet)
fi

# Development packages the application needs at run time (build.json "require", D97: Raphp itself requires none of
# them): made requirements of the staging copy only, at their locked versions.
required="$(php -r '
    $j = json_decode(file_get_contents($argv[1]), true, 16, JSON_THROW_ON_ERROR);
    $root = json_decode(file_get_contents($argv[2]), true, 16, JSON_THROW_ON_ERROR);
    $required = $j["require"] ?? [];
    if (!is_array($required) || !array_is_list($required)) { fwrite(STDERR, "build.json: \"require\" holds development packages of composer.json\n"); exit(2); }
    foreach ($required as $package) {
        if (!is_string($package) || !isset($root["require-dev"][$package])) { fwrite(STDERR, "build.json: \"require\" holds development packages of composer.json\n"); exit(2); }
        echo $package, ":", $root["require-dev"][$package], " ";
    }
' "$root/$app/build.json" "$root/composer.json")"
if [ -n "$required" ]; then
    echo "== bringing in: $required"
    # shellcheck disable=SC2086
    (cd "$stage" && COMPOSER_ROOT_VERSION=0.0.0 composer require $required --no-update --no-interaction --quiet \
        && COMPOSER_ROOT_VERSION=0.0.0 composer update $(printf '%s\n' $required | cut -d: -f1) --with-dependencies --minimal-changes --no-dev --no-interaction --no-progress --quiet)
fi

echo "== composer install --no-dev"
(cd "$stage" && COMPOSER_ROOT_VERSION=0.0.0 composer install --no-dev --classmap-authoritative --no-interaction --no-progress --quiet)

# Every PHP extension the packed packages require must be in the PHP that runs them (F84: the HTTP client needed
# ext-filter and ext-ctype, which the standalone PHP did not have, and nothing said so until a request failed). The
# PHP CLI built by the same recipe as micro.sfx tells which extensions it has (RAPHP_PHP_CLI to name another).
if [ "$layout" != "phar" ]; then
    cli="${RAPHP_PHP_CLI:-$(dirname "$micro")/php}"
    if [ -x "$cli" ]; then
        echo "== extensions: the packages' needs against $cli"
        "$cli" -n -m | php -r '
            [, $installed, $composer] = $argv;
            $have = [];
            foreach (explode("\n", stream_get_contents(STDIN)) as $line) {
                $line = strtolower(trim($line));
                if ($line !== "" && $line[0] !== "[") { $have["ext-" . str_replace(" ", "-", $line)] = true; }
            }
            $data = json_decode(file_get_contents($installed), true, 512, JSON_THROW_ON_ERROR);
            $root = json_decode(file_get_contents($composer), true, 512, JSON_THROW_ON_ERROR);
            $packages = $data["packages"] ?? $data;
            $packages[] = ["name" => "(the application)", "require" => $root["require"] ?? []];
            $missing = [];
            foreach ($packages as $package) {
                foreach (array_keys($package["require"] ?? []) as $requirement) {
                    $requirement = strtolower($requirement);
                    if (str_starts_with($requirement, "ext-") && !isset($have[$requirement])) { $missing[$requirement][] = $package["name"]; }
                }
            }
            foreach ($missing as $extension => $by) { fwrite(STDERR, "   $extension is not in this PHP; needed by " . implode(", ", $by) . "\n"); }
            exit($missing === [] ? 0 : 1);
        ' "$stage/vendor/composer/installed.json" "$stage/composer.json" \
            || { echo "the PHP build lacks extensions the application needs: add them to build/php/build.sh and build PHP again, or leave the packages out (build.json \"exclude\")" >&2; exit 2; }
    else
        echo "   no PHP CLI at $cli to check the extensions against (RAPHP_PHP_CLI): not checked" >&2
    fi
fi

echo "== box compile"
php -r '
    [, $file, $name, $entry, $app, $embedded, $include, $keepEnv] = $argv;
    $included = array_values(array_filter(explode(" ", $include)));
    $config = [
        "main" => $entry === "-" ? "raphp-main.php" : "$app/$entry",
        "output" => "$name.phar",
        "directories" => array_values(array_filter(["php/src", $app, "vendor", $embedded === "yes" ? "shim/lib" : null, ...array_filter($included, static fn ($p) => is_dir(dirname($file) . "/$p"))])),
        "files" => ["shim/include/raphp.h", ...($entry === "-" ? ["raphp-main.php"] : []), ...($keepEnv === "yes" && is_file(dirname($file) . "/$app/.env") ? ["$app/.env"] : []), ...array_values(array_filter($included, static fn ($p) => is_file(dirname($file) . "/$p")))],
        "check-requirements" => false,
        "dump-autoload" => false,
        "exclude-composer-files" => false,
        "compression" => "NONE",
        "banner" => "$name, built with Raphp.",
    ];
    file_put_contents($file, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$stage/box.json" "$name" "$entry" "$app" "$embedded" "$include" "$keep_env"
(cd "$stage" && php "$box" compile --no-interaction --quiet)

mkdir -p "$out"
case "$layout" in
    phar)
        cp "$stage/$name.phar" "$out/$name.phar"
        result="$out/$name.phar"
        ;;
    single)
        "$spc" micro:combine "$stage/$name.phar" --with-micro="$micro" --with-ini-file="$root/build/binary/raphp.ini" --output="$out/$name" --no-interaction --no-motd --quiet
        chmod +x "$out/$name" 2>/dev/null || true
        result="$out/$name"
        ;;
    bundle)
        rm -rf "${out:?}/$name"
        mkdir -p "$out/$name"
        "$spc" micro:combine "$stage/$name.phar" --with-micro="$micro" --with-ini-file="$root/build/binary/raphp.ini" --output="$out/$name/$name" --no-interaction --no-motd --quiet
        chmod +x "$out/$name/$name" 2>/dev/null || true
        if [ "$shim" != "none" ] && [ -f "$shim" ]; then cp "$shim" "$out/$name/libraphp.so"; fi
        result="$out/$name/"
        ;;
esac

echo "== done: $result"
if [ "$layout" = "bundle" ]; then ls -l "$out/$name"; else ls -l "$result"; fi
