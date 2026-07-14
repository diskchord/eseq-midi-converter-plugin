# Contributing

Thank you for helping improve E-SEQ MIDI Converter.

## Ground rules

- Use synthetic, public-domain, or explicitly redistributable musical test data.
- Do not upload copyrighted PianoSoft disks, commercial MIDI libraries, proprietary firmware, private customer files, or other material you do not have the right to share.
- Test conversion changes in both directions and preserve existing bounded-parser protections.
- Treat malformed uploads as untrusted input. New parsing paths need explicit size, count, offset, and length bounds.
- Keep uploads stateless. A contribution must not add Media Library attachments or retained file storage without an explicit privacy and security review.
- Use third-party names only to identify compatibility; do not imply affiliation or endorsement.

## Local setup

The runtime has no package-manager dependencies. Install 64-bit PHP 7.4 or newer, Node.js for the JavaScript syntax check, and `zip`, `unzip`, and `rsync` for release packaging.

Clone the repository and run:

```bash
php tests/test-converter.php
php tests/test-wordpress-integration.php
node tests/test-disklav-package.js
find . -name '*.php' -not -path './dist/*' -print0 | xargs -0 -n1 php -l
node --check assets/js/converter.js
node --check assets/js/disklav-package.js
```

For browser testing, install the repository as `wp-content/plugins/eseq-midi-converter`, activate it, and render `[eseq_midi_converter]` on a non-production WordPress site.

## Conversion changes

The PHP engine is derived from APS MIDI Prep Tool. When modifying conversion behavior:

1. Compare the relevant behavior with `/aps_midi_prep_tool_app/eseq_converter.py` in the APS project.
2. Add a focused synthetic regression case.
3. Test FIL and MDA behavior when the change can affect container writing.
4. Test explicit preservation behavior for any automatic compatibility repair.
5. Note intentional differences from the APS implementation in the pull request.

Do not commit customer files as regression fixtures. If a private file reveals a bug, reduce it to a synthetic reproduction or coordinate privately with the maintainer.

## Pull requests

- Keep each pull request focused on one coherent change.
- Explain user-visible behavior, security implications, and verification performed.
- Update `README.md`, `readme.txt`, and `CHANGELOG.md` when behavior changes.
- Keep the plugin header version, `APS_EMC_VERSION`, and `readme.txt` stable tag synchronized for releases.
- Run `git diff --check` and all commands above before submission.

## Releases

Run `./scripts/build-release.sh` from a clean release commit. Do not commit `dist/`; attach the generated ZIP and `SHA256SUMS` to the corresponding GitHub Release.

## License

By contributing, you agree that your contribution is provided under the Apache License, Version 2.0.
