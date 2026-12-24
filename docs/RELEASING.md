# Releasing mothtrap-php

Packagist reads this repo. A tag `vX.Y.Z` on `main` makes a new version of `mothtrap/mothtrap-php` in about one minute.

## Make a release

1. Make sure that CI and Contract are green on `main`.
2. In a pull request, change the version in `src/Version.php`.
3. In the same pull request, move the `Unreleased` entries of `CHANGELOG.md` to a new section `## [x.y.z] - YYYY-MM-DD`.
4. If the release starts a new `0.x` line, update the support table of `README.md`.
5. Run `php scripts/check-version.php x.y.z`.
6. Merge the pull request.
7. Tag the merge commit on `main` and push the tag:

   ```sh
   git tag vX.Y.Z
   git push origin vX.Y.Z
   ```

8. Make sure that `release.yml` is green. It checks the tag, the version, CI and the contract suite. It publishes nothing.
9. Make a GitHub release for the tag. Copy the section of the changelog into it.

CAUTION: Do not move a tag. Packagist has the version as soon as you push the tag, also if `release.yml` fails. If it fails, correct the problem and release a new patch version.

## Versions

- A pre-release has a suffix, for example `v0.9.0-beta.1`.
- `mothtrap-laravel` requires a range of this package. If it needs a new feature of this package, release this package first.
- The tags `v0.1.x` have the old package name `rustybar/rustybar-php`.

## The protocol tag

`.protocol-ref` has the tag of [mothtrap-protocol](https://github.com/amedina068/mothtrap-protocol) that the tests use. To use a new tag, change this file in a pull request.

## The Packagist setup

This setup is complete. Use these steps only to repair it.

1. Sign in to [packagist.org](https://packagist.org) with the GitHub account `amedina068`.
2. If the package is not there, submit `https://github.com/amedina068/mothtrap-php`.
3. If the package page shows "not auto-updated", open the Packagist profile page and click "Sync" for the GitHub hook.
4. If the sync does not work, add a webhook in the GitHub repo settings:
   - Payload URL: `https://packagist.org/api/github?username=<packagist user>`
   - Content type: `application/json`
   - Secret: the API token of the Packagist profile page
   - Events: "Just the push event"

The repo has no tag ruleset. Each person with write access can push a `v*` tag.
