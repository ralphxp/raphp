# Releasing Raphp

How Raphp is versioned, what a release contains, how to check a download, and the steps of a release. `tools/release/release.php` does the checks and makes the files; tagging, pushing and publishing are done by hand.

## Versions

Raphp uses [semantic versioning](https://semver.org/): `MAJOR.MINOR.PATCH`, tagged `v` plus the version (`v0.1.0`). A pre-release adds a dot-separated label after `-` (`0.2.0-rc.1`). Build metadata (`+...`) is not used.

While the major version is 0, the API is not stable:

| Release | May contain |
|---|---|
| `0.x.Y`, a patch | fixes only. Nothing that worked stops working. |
| `0.X.0`, a minor | new features, and breaking changes. Each break is listed under **Changed** or **Removed** in the changelog, with what to do instead. |
| `1.0.0` and after | the usual rules: a break needs a new major version. |

### What the version covers

- **The PHP API.** The classes, interfaces, methods and constants in `php/src`, except those in an `Internal` folder or marked `@internal`. The API reference (`docs/api`) lists exactly these.
- **The application's files.** The keys of `build.json` and `raphp.json`, the options of `build/raphp-build.sh`, and the documented `RAPHP_*` environment variables.
- **Behaviour the guide promises**: secure defaults, limits and their defaults, error codes (`E_*`).

These parts have their own version numbers. A change to them is also listed in the changelog:

- **The IPC protocol** (`Raphp\Ipc\Protocol::VERSION`). Master and worker must speak the same version. They always do, because they are the same program.
- **The shim's C ABI** (`raphp_abi_version()`, `docs/protocol/shim-abi.md`). PHP refuses a shim whose ABI it does not know. A release ships its own shim. Do not mix a shim from one release with the PHP code of another.

## What a release contains

The files are written to `dist/release/raphp-<version>/`:

| File | What |
|---|---|
| `raphp-<version>.tar.gz` | The source at the tagged commit (`git archive`), in a folder `raphp-<version>/`. |
| `libraphp-<version>-x86_64-linux-gnu.so` | The shim, built by `make shim-portable` for glibc 2.17 and later. |
| `<app>-<version>-x86_64-linux` | Optional: an example application as a single executable. It runs with no PHP installed. |
| `SHA256SUMS` | The SHA-256 of every file above, in the format `sha256sum --check` reads. |
| `SHA256SUMS.sig` | An SSH signature of `SHA256SUMS`, with the release key. |

Composer installs Raphp from the tag; Packagist reads the tags from GitHub. The files above are attached to the GitHub release.

## Checking a download

You need the files, `SHA256SUMS`, `SHA256SUMS.sig`, and the release key in a file named `allowed_signers`. The key is one line:

```
release@raphp namespaces="raphp-release" ssh-ed25519 AAAA...
```

Copy that line from `docs/release/allowed_signers` in the repository. Then, in the folder with the files:

```sh
ssh-keygen -Y verify -f allowed_signers -I release@raphp -n raphp-release -s SHA256SUMS.sig < SHA256SUMS
sha256sum --check SHA256SUMS
```

The first command must print `Good "raphp-release" signature for release@raphp`. The second must print `OK` for every file. If either one fails, do not use the files.

`ssh-keygen` is part of OpenSSH 8.1 and later. No other tool is needed.

## The release key

An ed25519 SSH key, used only for releases. Its public line is in `docs/release/allowed_signers`. Make it once, with a passphrase:

```sh
ssh-keygen -t ed25519 -C "Raphp release" -f ~/.ssh/raphp_release
```

Keep the private key off shared machines. If the key is lost or exposed:

1. Make a new key.
2. Replace the line in `docs/release/allowed_signers`.
3. Say so in the changelog and in the next release's notes.

The same key can sign the tags:

```sh
git config gpg.format ssh
git config user.signingkey ~/.ssh/raphp_release.pub
```

## The steps

1. **Green.** `make check` passes on the commit to release, and so does CI.
2. **Changelog.** Rename `## [Unreleased]` to `## [<version>] - YYYY-MM-DD`. Put a new, empty `## [Unreleased]` above it.
3. **Status.** Update the status line of `README.md` if it changed.
4. **Commit** these changes.
5. **The shim.** Run `make shim-portable`. It must print `GLIBC_2.17`.
6. **Rehearse.** This makes the files without a key:

   ```sh
   php tools/release/release.php --version=<version> --out=/tmp/rehearsal --app=examples/hello-gui --app=examples/web-app
   ```

   Single executables need the managed PHP build (`docs/build/binary.md`). An executable must be written where programs can run, so not to an NTFS disk.
7. **Containers.** Check each executable with `build/container-test.sh` (`docs/build/containers.md`).
8. **Make the files**, signed:

   ```sh
   php tools/release/release.php --version=<version> --key=~/.ssh/raphp_release --app=examples/hello-gui --app=examples/web-app
   ```

   The script refuses to run if:
   - the version is not semantic;
   - the changelog has no section for it under `[Unreleased]`;
   - the working tree has changes;
   - the tag exists already.

   It then:
   - writes the files;
   - checks the sums;
   - signs them, and checks the signature with the key's public half.

   It does not tag, push or upload. A failed run leaves nothing behind.
9. **Tag** the commit the script printed:

   ```sh
   git tag -s v<version> -m "Raphp <version>" <commit>
   git push origin v<version>
   ```

10. **GitHub release.** Use the changelog section as the notes, and attach the files:

    ```sh
    gh release create v<version> --title "Raphp <version>" --notes-file notes.md dist/release/raphp-<version>/*
    ```

    Add `--prerelease` for a pre-release.
11. **Packagist.** The first time only, submit the repository at packagist.org. After that, Packagist reads new tags through GitHub's hook.
12. **Check from outside.**
    - Download the files from the release page and check them as in [Checking a download](#checking-a-download).
    - Install the package in an empty folder: `composer require raphp/framework:<version>` (the package was `raphp/raphp` before D101).

### Rehearsing without commits

Use `--allow-dirty` to run the script with uncommitted changes, for example to try the script itself. The source archive is still made from the last commit, not from the working tree, and the script says so.
