qr-scanner 1.4.2 — Nimiq
Upstream: https://github.com/nimiq/qr-scanner
Package: https://registry.npmjs.org/qr-scanner/-/qr-scanner-1.4.2.tgz
License: MIT (see LICENSE)

The published package SHA-512 integrity was verified before extraction:
sha512-kV1yQUe2FENvn59tMZW6mOVfpq9mGxGf8l6+EGaXUOd4RBOLg7tRC83OrirM5AtDvZRpdjdlXURsHreAOSPOUw==

Unmodified files copied from the package (SHA-256):
0564e4cf84b94cac80213b4f779bd215bb0876a91c19df28baf97766f4fd5484  qr-scanner.min.js
f4d8445f5a15c4e5f71a8c8c062c6443f09db370b8d3fe1fbdc7fe7889630d14  qr-scanner-worker.min.js
f9e6b44d80d0eb44442c7e66af8a756709a61e4d9adf0a54b8951a92ece734e2  LICENSE

Both JavaScript files must remain together in this folder. The main ES module
loads the local worker when native QR decoding is unavailable. Camera frames
and selected images are decoded in the browser. The application sends only the
decoded QR text to its authenticated, CSRF-protected gate-pass lookup endpoint.
No CDN, npm installation on the server, database upgrade or external API is used.
