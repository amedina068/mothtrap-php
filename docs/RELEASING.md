# Releasing mothtrap-php

Packagist reads this repo. A tag `vX.Y.Z` on `main` makes a new version. The package is on Packagist. The one-time setup is done, and this page keeps its steps.

## One-time setup (the owner)

1. Sign in to [packagist.org](https://packagist.org) with the GitHub account `amedina068`.
2. Submit the repo URL `https://github.com/amedina068/mothtrap-php`. The package name is `mothtrap/mothtrap-php`.
3. On the package page, make sure that the GitHub hook is active. If Packagist shows "not auto-updated", open the profile page of Packagist and click "Sync" for the GitHub hook. As an alternative, add a webhook in the GitHub repo settings:
   - Payload URL: `https://packagist.org/api/github?username=<packagist user>`
   - Content type: `application/json`
   - Secret: the API token of the Packagist profile page
   - Events: "Just the push event"
4. Optional: add a tag ruleset in the GitHub repo settings. Let only the owner create, change or delete tags that match `v*`.

After step 3, each new tag updates Packagist in about one minute.

## Versions and tags

- The tags are `vX.Y.Z`, for example `v0.1.0`. A pre-release has a suffix, for example `v0.2.0-beta.1`.
- The tags `v0.1.x` have the old package name `rustybar/rustybar-php`. From `v0.2.0`, the package name is `mothtrap/mothtrap-php`.
- The tags are git tags only. They let `mothtrap-laravel` require `mothtrap/mothtrap-php: ^0.2` through a `vcs` repository before Packagist has the package.
- `1.0.0` comes after two owner apps ran the SDKs in production for two weeks (`PLAN.md`, section 4).
- Each version of `mothtrap-laravel` requires a range of this package. Make a release here first when `mothtrap-laravel` needs a new feature of this package.

## Make a release

1. Make sure that `main` is green: CI and Contract.
2. In a pull request, change the version in `src/Version.php`.
3. In the same pull request, move the `Unreleased` entries of `CHANGELOG.md` to a new section `## [x.y.z] - YYYY-MM-DD`.
4. Run `php scripts/check-version.php x.y.z`.
5. Merge the pull request.
6. Tag the merge commit on `main` and push the tag:

   ```sh
   git tag v0.2.0
   git push origin v0.2.0
   ```

7. `release.yml` runs. It validates the tag name, makes sure that the tag is on `main` and that the version matches, then runs CI and the contract suite.
8. Packagist reads the tag through the webhook.
9. Make a GitHub release for the tag. Copy the CHANGELOG section into it.

If `release.yml` fails, the tag is on Packagist already. Fix the problem and release a new patch version. Do not move a tag.

## The protocol tag

`.protocol-ref` pins a tag of [mothtrap-protocol](https://github.com/amedina068/mothtrap-protocol). To use a new protocol tag, change `.protocol-ref` in a pull request. CI then runs the tests and the contract suite against the new tag.
