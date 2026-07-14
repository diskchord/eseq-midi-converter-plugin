# Security Policy

E-SEQ MIDI Converter accepts untrusted binary uploads on a public WordPress endpoint. Parser-boundary failures, cross-origin bypasses, unintended file retention, denial-of-service weaknesses, and unsafe response handling are considered security issues.

## Supported versions

Security fixes are provided for the most recent tagged release. Upgrade to the latest release before reporting a problem that may already be fixed.

## Reporting a vulnerability

Please do not open a public issue for an undisclosed vulnerability.

Use GitHub's **Report a vulnerability** private-reporting feature when it is enabled for the repository, or email `service@alexanderpeppe.com` with the subject `E-SEQ MIDI Converter security report`.

Include:

- the plugin, WordPress, PHP, browser, and database versions;
- the affected conversion direction and file/container type;
- the smallest safe reproduction steps;
- the expected and observed behavior;
- relevant response headers, status codes, or sanitized logs; and
- your assessment of impact.

Do not email or attach copyrighted disks, commercial MIDI libraries, private customer files, credentials, or production database exports. Use a synthetic reproducer whenever possible and describe sensitive evidence before sharing it.

## Scope

Examples of in-scope reports include:

- bypassing the same-origin request requirement;
- escaping file-size, event-count, tick, SysEx, marker, track, or chunk bounds;
- causing uploaded or converted files to be retained unexpectedly;
- response-splitting or unsafe download filename handling;
- cross-user exposure of conversion data;
- practical denial of service that bypasses the plugin's admission controls; and
- malformed binary input causing an exploitable failure.

General conversion inaccuracies without a security impact can be reported through a normal issue using synthetic or redistributable data.

## Disclosure

Please allow reasonable time to investigate, prepare a fix, and publish an updated release before public disclosure. The maintainer will acknowledge a complete report and coordinate status updates when contact information is provided.
